<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, DateListSchedule, OnceSchedule, ScheduleInterface};
use DateTimeImmutable;

/** @return array<string, \Closure(): void> */
function compositeGraphCases(): array
{
    return [
        'shared composite graph evaluates each distinct leaf once per query' => static function (): void {
            $leaf = new class implements ScheduleInterface {
                public int $nextCalls = 0;
                public int $previousCalls = 0;
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
                {
                    ++$this->nextCalls;
                    if ($this->nextCalls > 1) { throw new \RuntimeException('Repeated identical next query.'); }
                    return $after < at(100) ? at(100) : null;
                }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
                {
                    ++$this->previousCalls;
                    if ($this->previousCalls > 1) { throw new \RuntimeException('Repeated identical previous query.'); }
                    return $at >= \Componenta\Scheduler\Tests\at(100) ? \Componenta\Scheduler\Tests\at(100) : null;
                }
            };
            $shared = new CompositeSchedule($leaf, $leaf);
            for ($i = 0; $i < 25; ++$i) {
                $shared = new CompositeSchedule($shared, $shared);
            }
            same(ts($shared->nextRunAfter(at(99))), 100);
            same(ts($shared->previousRunAtOrBefore(at(100))), 100);
            same($leaf->nextCalls, 1);
            same($leaf->previousCalls, 1);
            // No persistent memoization: a new lookup has its own traversal.
            $leaf->nextCalls = $leaf->previousCalls = 0;
            same($shared->nextRunAfter(at(100)), null);
            same($shared->previousRunAtOrBefore(at(99)), null);
            same($leaf->nextCalls, 1);
            same($leaf->previousCalls, 1);
        },
        'shared subgraphs preserve the union, original members and query-specific wrappers' => static function (): void {
            $a = new DateListSchedule(at(10), at(20), at(30));
            $b = new DateListSchedule(at(5), at(20), at(35));
            $shared = new CompositeSchedule($a, $b);
            $bounded = new BoundedSchedule($shared, at(20), at(30));
            $nested = new CompositeSchedule($bounded, $shared, $shared, new OnceSchedule(at(40)));
            same($nested->schedules[0], $bounded);
            same($nested->schedules[1], $shared);
            same($nested->schedules[2], $shared);
            $expected = [5, 10, 20, 30, 35, 40];
            for ($query = 0; $query <= 45; ++$query) {
                $next = $prev = null;
                foreach ($expected as $second) {
                    if ($second <= $query) { $prev = $second; }
                    else { $next = $second; break; }
                }
                same(ts($nested->nextRunAfter(at($query))), $next);
                same(ts($nested->previousRunAtOrBefore(at($query))), $prev);
            }
        },
        'composite visits distinct leaves in first encounter order and propagates errors' => static function (): void {
            $trace = new \ArrayObject();
            $error = new \RuntimeException('second leaf failed');
            $factory = static function (string $name, ?\Throwable $failure = null) use ($trace): ScheduleInterface {
                return new class($name, $trace, $failure) implements ScheduleInterface {
                    public function __construct(private string $name, private \ArrayObject $trace, private ?\Throwable $failure) {}
                    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return $this->visit(); }
                    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $this->visit(); }
                    private function visit(): ?DateTimeImmutable {
                        $this->trace[] = $this->name;
                        if ($this->failure !== null) { throw $this->failure; }
                        return null;
                    }
                };
            };
            $a = $factory('a'); $b = $factory('b', $error); $c = $factory('c');
            $graph = new CompositeSchedule(new CompositeSchedule($a, $a), new CompositeSchedule($a, $b), $c);
            same(throws(\RuntimeException::class, static fn () => $graph->nextRunAfter(at(0))), $error);
            same($trace->getArrayCopy(), ['a','b']);
            $trace->exchangeArray([]);
            same(throws(\RuntimeException::class, static fn () => $graph->previousRunAtOrBefore(at(0))), $error);
            same($trace->getArrayCopy(), ['a','b']);
        },
    ];
}
