<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

use Componenta\Scheduler\Exception\InvalidScheduleException;

/** @internal */
final readonly class CronField
{
    /** @var non-empty-list<int> */
    public array $values;
    /** @var array<int, true> */
    private array $members;
    public bool $wildcard;

    /** @param array<string, int> $names */
    public function __construct(string $text, int $min, int $max, array $names = [], bool $sundayAlias = false)
    {
        $members = [];
        $text = strtoupper($text);
        $this->wildcard = str_contains($text, '*');
        foreach (explode(',', $text) as $part) {
            if (preg_match('/\A(\*|[A-Z]{3}|[0-9]{1,2})(?:-([A-Z]{3}|[0-9]{1,2}))?(?:\/([0-9]{1,2}))?\z/', $part, $match) !== 1) {
                throw new InvalidScheduleException('Invalid cron field.');
            }
            $start = $match[1];
            $end = $match[2] ?? '';
            $step = isset($match[3]) ? (int) $match[3] : 1;
            if ($step < 1 || ($start === '*' && $end !== '') || ($start !== '*' && $end === '' && isset($match[3]))) {
                throw new InvalidScheduleException('Cron steps require * or an ascending range.');
            }
            $low = $start === '*' ? $min : self::number($start, $names, $min, $max);
            $high = $start === '*' ? $max : ($end === '' ? $low : self::number($end, $names, $min, $max));
            if ($high < $low) {
                throw new InvalidScheduleException('Cron ranges must be ascending.');
            }
            for ($n = $low; $n <= $high; $n += $step) {
                $members[$sundayAlias && $n === 7 ? 0 : $n] = true;
            }
        }
        if ($members === []) {
            throw new InvalidScheduleException('Empty cron field.');
        }
        ksort($members, SORT_NUMERIC);
        $this->members = $members;
        $this->values = array_keys($members);
    }

    public function contains(int $value): bool

    {

        return isset($this->members[$value]);

    }

    /** @param array<string, int> $names */
    private static function number(string $value, array $names, int $min, int $max): int
    {
        $number = $names[$value] ?? (preg_match('/\A[0-9]+\z/', $value) === 1 ? (int) $value : -1);
        if ($number < $min || $number > $max) {
            throw new InvalidScheduleException('Cron field value out of range.');
        }
        return $number;
    }
}
