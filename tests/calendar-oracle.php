<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CronSchedule, CronFoldPolicy, CronGapPolicy};
use DateTimeZone;

/**
 * Enumerate local minute labels and independently round-trip each candidate UTC
 * instant through PHP's timezone conversion. No production segment clipping,
 * subtraction, day stepping, field parsing, or nearest-occurrence algorithm.
 *
 * @return array<string, \Closure(): void>
 */
function calendarOracleCases(): array
{
    return [
        'calendar oracle samples diverse actual timezone transitions in both directions' => static function (): void {
            $events = [];
            $byDelta = [];
            $zones = DateTimeZone::listIdentifiers();
            // Include one event from each timezone with a real offset change,
            // and representatives of every distinct signed offset change.
            foreach ($zones as $name) {
                $zone = new DateTimeZone($name);
                $transitions = $zone->getTransitions(0, 2524608000); // 1970..2050
                if ($transitions === false) { continue; }
                $previous = null;
                $first = null;
                foreach ($transitions as $tr) {
                    $offset = $tr['offset'];
                    if ($previous !== null && $offset !== $previous) {
                        $event = [$name, $tr['ts']];
                        $first ??= $event;
                        $byDelta[$offset - $previous] ??= $event;
                        if ($offset % 60 !== 0 || $previous % 60 !== 0) {
                            $byDelta['seconds:' . $offset . ':' . $previous] ??= $event;
                        }
                    }
                    $previous = $offset;
                }
                if ($first !== null) { $events[$first[0] . ':' . $first[1]] = $first; }
            }
            foreach ($byDelta as $event) { $events[$event[0] . ':' . $event[1]] = $event; }
            // Do not hard-code an exact count that depends on the installed tzdb.
            if (count($events) < 100) { throw new \RuntimeException('Calendar oracle requires representative timezone data.'); }
            $pairs = 0;
            foreach ($events as [$name, $center]) {
                $zone = new DateTimeZone($name);
                // UTC candidates are validated by an actual zone round trip,
                // including historical offsets not divisible by one minute.
                $near = $zone->getTransitions($center - 4 * 86400, $center + 4 * 86400);
                if ($near === false) { throw new \RuntimeException('Missing timezone transition data.'); }
                $offsets = [];
                $gaps = [];
                $previous = null;
                foreach ($near as $tr) {
                    $offsets[$tr['offset']] = true;
                    if ($previous !== null && $tr['offset'] > $previous) {
                        $gaps[] = [$tr['ts'] + $previous, $tr['ts'] + $tr['offset'], $tr['ts']];
                    }
                    $previous = $tr['offset'];
                }
                $wallStart = intdiv($center - 3 * 86400, 60) * 60;
                // Enumerate a fixed independent minute predicate: 0,17,34,51.
                $natural = [];
                $mapped = [];
                for ($wall = $wallStart; $wall <= $center + 3 * 86400; $wall += 60) {
                    if ((int) gmdate('i', $wall) % 17 !== 0) { continue; }
                    $representations = [];
                    foreach (array_keys($offsets) as $offset) {
                        $utc = $wall - $offset;
                        $actual = at($utc)->setTimezone($zone);
                        if ($utc + $actual->getOffset() === $wall) { $representations[] = $utc; }
                    }
                    if ($representations !== []) {
                        sort($representations, SORT_NUMERIC);
                        $natural[] = $representations;
                    } else {
                        foreach ($gaps as [$from, $until, $instant]) {
                            if ($wall >= $from && $wall < $until) { $mapped[$instant] = true; }
                        }
                    }
                }
                foreach (CronGapPolicy::cases() as $gap) {
                    foreach (CronFoldPolicy::cases() as $fold) {
                        $expected = $gap === CronGapPolicy::AtTransition ? $mapped : [];
                        foreach ($natural as $representations) {
                            $selected = count($representations) === 1 ? $representations : match ($fold) {
                                CronFoldPolicy::Both => $representations,
                                CronFoldPolicy::Earlier => [$representations[0]],
                                CronFoldPolicy::Later => [$representations[count($representations) - 1]],
                                CronFoldPolicy::Skip => [],
                            };
                            foreach ($selected as $instant) { $expected[$instant] = true; }
                        }
                        ksort($expected, SORT_NUMERIC);
                        $instants = array_keys($expected);
                        $schedule = new CronSchedule('*/17 * * * *', $zone, $gap, $fold);
                        foreach ([-86400, -3601, -60, -1, 0, 1, 60, 3601, 86400] as $delta) {
                            $query = $center + $delta;
                            if ($query < 0) { continue; }
                            $next = $prev = null;
                            foreach ($instants as $instant) {
                                if ($instant < 0) { continue; }
                                if ($instant <= $query) { $prev = $instant; }
                                else { $next = $instant; break; }
                            }
                            if ($next === null || ($prev === null && $query > 3 * 86400)) {
                                throw new \RuntimeException("Oracle window exhausted: $name at $query");
                            }
                            $actualNext = ts($schedule->nextRunAfter(at($query)));
                            $actualPrev = ts($schedule->previousRunAtOrBefore(at($query)));
                            if ($actualNext !== $next || $actualPrev !== $prev) {
                                throw new \RuntimeException(sprintf('%s %s/%s query %d: expected %s/%s, got %s/%s', $name, $gap->value, $fold->value, $query, var_export($next, true), var_export($prev, true), var_export($actualNext, true), var_export($actualPrev, true)));
                            }
                            ++$pairs;
                        }
                    }
                }
            }
            if ($pairs < 7200) { throw new \RuntimeException('Insufficient timezone query pairs.'); }
        },
    ];
}
