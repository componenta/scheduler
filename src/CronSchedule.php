<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Exception\InvalidScheduleException;
use Componenta\Scheduler\Exception\SearchLimitException;
use Componenta\Scheduler\Internal\CronField;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use DateTimeZone;

/** Five-field calendar cron with explicit offset-transition policies. */
final readonly class CronSchedule implements ScheduleInterface
{
    private const WINDOW = 32 * 86400;
    // With named-zone offsets in [-86400, 86400], every alternative UTC
    // representation of a local time lies within two days of the candidate.
    private const OFFSET_BOUND = 86400;
    private const CONTEXT = 2 * self::OFFSET_BOUND + 1;
    public const DEFAULT_SEARCH_DAYS = 146097; // one Gregorian 400-year cycle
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

    public function __construct(
        string $expression,
        DateTimeZone $timezone = new DateTimeZone('UTC'),
        public CronGapPolicy $gapPolicy = CronGapPolicy::Skip,
        public CronFoldPolicy $foldPolicy = CronFoldPolicy::Both,
        public ?int $maxSearchDays = self::DEFAULT_SEARCH_DAYS,
    ) {
        if ($maxSearchDays !== null && $maxSearchDays < 1) {
            throw new InvalidScheduleException('Cron search horizon must be positive or null.');
        }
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
            // Year 2000 is Gregorian leap: a month/day valid in any year
            // is valid then, and every weekday occurs over a 400-year cycle.
            $possible = false;
            foreach ($this->months->values as $month) {
                if (checkdate($month, $this->daysOfMonth->values[0], 2000)) {
                    $possible = true;
                    break;
                }
            }
            if (!$possible) {
                throw new InvalidScheduleException('Cron expression has no possible calendar date.');
            }
        }
    }

    public static function daily(
        int $hour,
        int $minute,
        DateTimeZone $timezone = new DateTimeZone('UTC'),
        CronGapPolicy $gapPolicy = CronGapPolicy::Skip,
        CronFoldPolicy $foldPolicy = CronFoldPolicy::Both,
        ?int $maxSearchDays = self::DEFAULT_SEARCH_DAYS,
    ): self {
        return new self("$minute $hour * * *", $timezone, $gapPolicy, $foldPolicy, $maxSearchDays);
    }

    public static function weekly(
        int $dayOfWeek,
        int $hour,
        int $minute,
        DateTimeZone $timezone = new DateTimeZone('UTC'),
        CronGapPolicy $gapPolicy = CronGapPolicy::Skip,
        CronFoldPolicy $foldPolicy = CronFoldPolicy::Both,
        ?int $maxSearchDays = self::DEFAULT_SEARCH_DAYS,
    ): self {
        return new self("$minute $hour * * $dayOfWeek", $timezone, $gapPolicy, $foldPolicy, $maxSearchDays);
    }

    public static function monthly(
        int $dayOfMonth,
        int $hour,
        int $minute,
        DateTimeZone $timezone = new DateTimeZone('UTC'),
        CronGapPolicy $gapPolicy = CronGapPolicy::Skip,
        CronFoldPolicy $foldPolicy = CronFoldPolicy::Both,
        ?int $maxSearchDays = self::DEFAULT_SEARCH_DAYS,
    ): self {
        return new self("$minute $hour $dayOfMonth * *", $timezone, $gapPolicy, $foldPolicy, $maxSearchDays);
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
        $remaining = $forward ? Time::MAX - $start : $start - Time::MIN;
        // Clamp before multiplication; an explicit huge horizon is equivalent
        // to searching through the remaining supported time domain.
        $distance = $this->maxSearchDays === null || $this->maxSearchDays > intdiv($remaining, 86400)
            ? $remaining
            : $this->maxSearchDays * 86400;
        $boundary = $forward ? $start + $distance : $start - $distance;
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
        throw new SearchLimitException('No cron occurrence found within the configured search horizon.');
    }

    /** Search chronological constant-offset segments, not ambiguous local DateTime parsing. */
    private function window(int $low, int $high, bool $forward): ?int
    {
        if ($this->gapPolicy !== CronGapPolicy::Skip || $this->foldPolicy !== CronFoldPolicy::Both) {
            return $this->policyWindow($low, $high, $forward);
        }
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

    /** Search with enough offset context to resolve folds across query/window boundaries. */
    private function policyWindow(int $low, int $high, bool $forward): ?int
    {
        $end = $high + self::CONTEXT;
        $transitions = $this->timezone->getTransitions($low - self::CONTEXT, $end + 1);
        if ($transitions === false) {
            $offset = $this->timezone->getOffset(Time::at($low));
            $wall = $this->local($low + $offset, $high + $offset, $forward);
            return $wall === null ? null : $wall - $offset;
        }

        $segments = [];
        foreach ($transitions as $i => $transition) {
            $offset = $transition['offset'];
            if ($offset < -self::OFFSET_BOUND || $offset > self::OFFSET_BOUND) {
                throw new SearchLimitException('Named timezone offset exceeds policy search domain.');
            }
            $left = $transition['ts'];
            $right = ($transitions[$i + 1]['ts'] ?? ($end + 1)) - 1;
            if ($left <= $right) {
                $segments[] = [$left, $right, $offset];
            }
        }
        $indexes = array_keys($segments);
        if (!$forward) {
            $indexes = array_reverse($indexes);
        }
        foreach ($indexes as $i) {
            [$start, $end, $offset] = $segments[$i];
            $left = max($low, $start);
            $right = min($high, $end);
            if ($left > $right) {
                continue;
            }
            $ranges = [[$left + $offset, $right + $offset]];
            if ($this->foldPolicy !== CronFoldPolicy::Both) {
                foreach ($segments as $j => [$otherLeft, $otherRight, $otherOffset]) {
                    if ($j === $i ||
                        ($this->foldPolicy === CronFoldPolicy::Earlier && $j > $i) ||
                        ($this->foldPolicy === CronFoldPolicy::Later && $j < $i)) {
                        continue;
                    }
                    $ranges = self::subtract($ranges, $otherLeft + $otherOffset, $otherRight + $otherOffset);
                }
            }
            $wall = $this->localInRanges($ranges, $forward);
            $candidate = $wall === null ? null : $wall - $offset;
            // All matching absent wall times in a forward jump map to its first
            // valid instant. The result remains a set of UTC instants, so a
            // coinciding normal run or multiple missing times contribute only one.
            if ($this->gapPolicy === CronGapPolicy::AtTransition && $i > 0 && $start === $left) {
                $priorOffset = $segments[$i - 1][2];
                if ($offset > $priorOffset && ($forward || $candidate === null)) {
                    $missing = [[$start + $priorOffset, $start + $offset - 1]];
                    foreach ($segments as [$otherLeft, $otherRight, $otherOffset]) {
                        $missing = self::subtract($missing, $otherLeft + $otherOffset, $otherRight + $otherOffset);
                    }
                    if ($this->localInRanges($missing, true) !== null) {
                        $candidate = $start;
                    }
                }
            }
            if ($candidate !== null) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Remove an inclusive interval from sorted disjoint inclusive intervals.
     * @param list<array{int, int}> $ranges
     * @return list<array{int, int}>
     */
    private static function subtract(array $ranges, int $low, int $high): array
    {
        $result = [];
        foreach ($ranges as [$left, $right]) {
            if ($right < $low || $left > $high) {
                $result[] = [$left, $right];
                continue;
            }
            if ($left < $low) {
                $result[] = [$left, $low - 1];
            }
            if ($right > $high) {
                $result[] = [$high + 1, $right];
            }
        }
        return $result;
    }

    /** @param list<array{int, int}> $ranges */
    private function localInRanges(array $ranges, bool $forward): ?int
    {
        if (!$forward) {
            $ranges = array_reverse($ranges);
        }
        foreach ($ranges as [$low, $high]) {
            $candidate = $this->local($low, $high, $forward);
            if ($candidate !== null) {
                return $candidate;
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
