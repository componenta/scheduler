<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Exception\InvalidScheduleException;
use Componenta\Scheduler\Exception\SearchLimitException;
use Componenta\Scheduler\Internal\CronField;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use DateTimeZone;

/** Five-field calendar cron. Nonexistent wall times skip; repeated wall times both fire. */
final readonly class CronSchedule implements ScheduleInterface
{
    private const WINDOW = 32 * 86400;
    private const HORIZON = 146097 * 86400; // one Gregorian 400-year cycle
    private const MONTHS = ['JAN'=>1,'FEB'=>2,'MAR'=>3,'APR'=>4,'MAY'=>5,'JUN'=>6,'JUL'=>7,'AUG'=>8,'SEP'=>9,'OCT'=>10,'NOV'=>11,'DEC'=>12];
    private const DAYS = ['SUN'=>0,'MON'=>1,'TUE'=>2,'WED'=>3,'THU'=>4,'FRI'=>5,'SAT'=>6];
    private const MACROS = ['@yearly'=>'0 0 1 1 *','@annually'=>'0 0 1 1 *','@monthly'=>'0 0 1 * *','@weekly'=>'0 0 * * 0','@daily'=>'0 0 * * *','@midnight'=>'0 0 * * *','@hourly'=>'0 * * * *'];

    public string $expression;
    public DateTimeZone $timezone;
    private CronField $daysOfMonth;
    private CronField $months;
    private CronField $daysOfWeek;
    /** @var non-empty-list<int> sorted wall seconds within a day */
    private array $times;

    public function __construct(string $expression, DateTimeZone $timezone = new DateTimeZone('UTC'))
    {
        if (strlen($expression) > 1024) {
            throw new InvalidScheduleException('Cron expression exceeds 1024 bytes.');
        }
        $expression = trim($expression, " \t");
        $expression = self::MACROS[strtolower($expression)] ?? $expression;
        $fields = preg_split('/[ \t]+/', $expression);
        if ($fields === false || count($fields) !== 5) {
            throw new InvalidScheduleException('Expected exactly five cron fields.');
        }
        [$minutes, $hours, $dom, $months, $dow] = $fields;
        $minuteField = new CronField($minutes, 0, 59);
        $hourField = new CronField($hours, 0, 23);
        $this->daysOfMonth = new CronField($dom, 1, 31);
        $this->months = new CronField($months, 1, 12, self::MONTHS);
        $this->daysOfWeek = new CronField($dow, 0, 7, self::DAYS, true);
        $this->timezone = new DateTimeZone($timezone->getName());
        $this->expression = implode(' ', $fields);
        $times = [];
        foreach ($hourField->values as $hour) {
            foreach ($minuteField->values as $minute) {
                $times[] = $hour * 3600 + $minute * 60;
            }
        }
        /** @var non-empty-list<int> $times */
        $this->times = $times;
        if ($this->daysOfMonth->wildcard || $this->daysOfWeek->wildcard) {
            // Every allowed weekday occurs for a given valid month/day over a Gregorian cycle.
            $possible = false;
            foreach ($this->months->values as $month) {
                $last = [1=>31,2=>29,3=>31,4=>30,5=>31,6=>30,7=>31,8=>31,9=>30,10=>31,11=>30,12=>31][$month];
                if ($this->daysOfMonth->values[0] <= $last) { $possible = true; break; }
            }
            if (!$possible) {
                throw new InvalidScheduleException('Cron expression has no possible calendar date.');
            }
        }
    }

    public static function daily(int $hour, int $minute, DateTimeZone $timezone = new DateTimeZone('UTC')): self
    {
        return new self("$minute $hour * * *", $timezone);
    }

    public static function weekly(int $dayOfWeek, int $hour, int $minute, DateTimeZone $timezone = new DateTimeZone('UTC')): self
    {
        return new self("$minute $hour * * $dayOfWeek", $timezone);
    }

    public static function monthly(int $dayOfMonth, int $hour, int $minute, DateTimeZone $timezone = new DateTimeZone('UTC')): self
    {
        return new self("$minute $hour $dayOfMonth * *", $timezone);
    }

    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        $start = Time::second($after) + 1;
        return $start > Time::MAX ? null : $this->search($start, true);
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        return $this->search(Time::second($at), false);
    }

    private function search(int $start, bool $forward): ?DateTimeImmutable
    {
        $boundary = $forward ? min(Time::MAX, $start + self::HORIZON) : max(Time::MIN, $start - self::HORIZON);
        $cursor = $start;
        $window = self::WINDOW;
        while ($forward ? $cursor <= $boundary : $cursor >= $boundary) {
            $low = $forward ? $cursor : max($boundary, $cursor - $window + 1);
            $high = $forward ? min($boundary, $cursor + $window - 1) : $cursor;
            $result = $this->window($low, $high, $forward);
            if ($result !== null) {
                return Time::at($result);
            }
            $cursor = $forward ? $high + 1 : $low - 1;
            $window = min(366 * 86400, $window * 2);
        }
        if ($boundary === ($forward ? Time::MAX : Time::MIN)) {
            return null;
        }
        throw new SearchLimitException('No cron occurrence found within one 400-year calendar cycle.');
    }

    /** Search chronological constant-offset segments, not ambiguous local DateTime parsing. */
    private function window(int $low, int $high, bool $forward): ?int
    {
        $transitions = $this->timezone->getTransitions($low, $high + 1);
        if ($transitions === false) {
            $offset = $this->timezone->getOffset(Time::at($low));
            $wall = $this->local($low + $offset, $high + $offset, $forward);
            return $wall === null ? null : $wall - $offset;
        }
        $segments = [];
        $count = count($transitions);
        for ($i = 0; $i < $count; ++$i) {
            $left = $transitions[$i]['ts'];
            $right = min($high, ($transitions[$i + 1]['ts'] ?? ($high + 1)) - 1);
            if ($left <= $right) { $segments[] = [$left, $right, $transitions[$i]['offset']]; }
        }
        if (!$forward) { $segments = array_reverse($segments); }
        foreach ($segments as [$left, $right, $offset]) {
            $wall = $this->local($left + $offset, $right + $offset, $forward);
            if ($wall !== null) {
                return $wall - $offset;
            }
        }
        return null;
    }

    private function local(int $low, int $high, bool $forward): ?int
    {
        $first = self::dayStart($low);
        $last = self::dayStart($high);
        $day = $forward ? $first : $last;
        while ($forward ? $day <= $last : $day >= $first) {
            $month = (int) gmdate('n', $day);
            if ($this->months->contains($month)) {
                $dom = $this->daysOfMonth->contains((int) gmdate('j', $day));
                $dow = $this->daysOfWeek->contains((int) gmdate('w', $day));
                $matches = $this->daysOfMonth->wildcard || $this->daysOfWeek->wildcard ? $dom && $dow : $dom || $dow;
                if ($matches) {
                    $min = max(0, $low - $day);
                    $max = min(86399, $high - $day);
                    $index = $forward ? $this->lowerBound($min) : $this->lowerBound($max + 1) - 1;
                    $value = $this->times[$index] ?? null;
                    if ($value !== null && $value >= $min && $value <= $max) {
                        return $day + $value;
                    }
                }
            }
            $day += $forward ? 86400 : -86400;
        }
        return null;
    }

    private static function dayStart(int $second): int
    {
        return (intdiv($second, 86400) - ($second % 86400 < 0 ? 1 : 0)) * 86400;
    }

    private function lowerBound(int $value): int
    {
        $lo = 0; $hi = count($this->times);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($this->times[$mid] < $value) { $lo = $mid + 1; } else { $hi = $mid; }
        }
        return $lo;
    }
}
