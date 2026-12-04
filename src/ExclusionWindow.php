<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** A closed interval of exact absolute seconds, not a local calendar interval. */
final readonly class ExclusionWindow
{
    public DateTimeImmutable $from;
    public DateTimeImmutable $until;

    public function __construct(DateTimeImmutable $from, DateTimeImmutable $until)
    {
        $first = Time::exact($from);
        $last = Time::exact($until);
        if ($first > $last) {
            throw new InvalidArgumentException('Exclusion start must not follow its end.');
        }
        $this->from = Time::at($first);
        $this->until = Time::at($last);
    }

    public static function instant(DateTimeImmutable $at): self
    {
        return new self($at, $at);
    }
}
