<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, DateListSchedule, ExcludedSchedule, ExclusionWindow, ScheduleInterface};
use DateTimeImmutable;
use Fiber;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function mixedGraphCases(): array
{
    return [
        'mixed shared graph computes each identical lookup once including exhaustion' => static function (): void {
            $leaf = new class implements ScheduleInterface {
                /** @var list<string> */
                public array $queries = [];
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
                {
                    if (count($this->queries) >= 5) { throw new RuntimeException('Unexpected repeated lookup.'); }
                    $this->queries[] = 'next:' . $after->getTimestamp();
                    return $after < at(100) ? at(100) : null;
                }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
                {
                    if (count($this->queries) >= 5) { throw new RuntimeException('Unexpected repeated lookup.'); }
                    $this->queries[] = 'prev:' . $at->getTimestamp();
                    return $at >= \Componenta\Scheduler\Tests\at(100) ? \Componenta\Scheduler\Tests\at(100) : null;
                }
            };
            $node = $leaf;
            for ($i = 0; $i < 12; ++$i) {
                $node = new CompositeSchedule(new BoundedSchedule($node), new ExcludedSchedule($node));
            }
            same(ts($node->nextRunAfter(at(99))), 100);
            same($node->previousRunAtOrBefore(at(99)), null);
            same(ts($node->previousRunAtOrBefore(at(100))), 100);
            same($node->nextRunAfter(at(100)), null);
            // No persistent memoization, including for exhausted lookups.
            same($node->nextRunAfter(at(100)), null);
            same(count($leaf->queries), 5);
            same($leaf->queries, ['next:99', 'prev:99', 'prev:100', 'next:100', 'next:100']);
        },
        'shared leaf is queried separately for different effective cursors' => static function (): void {
            $leaf = new class implements ScheduleInterface {
                /** @var list<string> */
                public array $queries = [];
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
                {
                    $this->queries[] = 'next:' . $after->getTimestamp();
                    return $after->modify('+1 second');
                }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
                {
                    $this->queries[] = 'prev:' . $at->getTimestamp();
                    return $at;
                }
            };
            $sparse = new DateListSchedule(at(25), at(35));
            $cachedCursor = new CompositeSchedule(
                new BoundedSchedule($sparse, at(20), at(20)),
                new BoundedSchedule($sparse, at(30), at(30)),
                new BoundedSchedule($sparse, at(30), at(35)),
            );
            same(ts($cachedCursor->nextRunAfter(at(10))), 35);
            // Exercise distinct effective cursors without exclusions first. A
            // wrong memoization key must fail even without a skip loop.
            $boundedOnly = new CompositeSchedule(
                new BoundedSchedule($leaf, at(20)),
                new BoundedSchedule($leaf, at(30)),
                new BoundedSchedule($leaf, until: at(15)),
            );
            same(ts($boundedOnly->nextRunAfter(at(10))), 11);
            same($leaf->queries, ['next:19', 'next:29', 'next:10']);
            $leaf->queries = [];
            $union = new CompositeSchedule(
                new ExcludedSchedule($leaf, new ExclusionWindow(at(10), at(19))),
                new BoundedSchedule($leaf, at(20)),
                new BoundedSchedule($leaf, until: at(9)),
                $leaf,
            );
            same(ts($union->nextRunAfter(at(10))), 11);
            same($leaf->queries, ['next:19', 'next:10']);
            $leaf->queries = [];
            same(ts($union->previousRunAtOrBefore(at(15))), 15);
            same($leaf->queries, ['prev:9', 'prev:15']);
        },
        'mixed graphs match an independent finite-set model' => static function (): void {
            $seed = 0x7d123;
            $random = static function (int $bound) use (&$seed): int {
                $seed = ($seed * 1664525 + 1013904223) & 0x7fffffff;
                return $seed % $bound;
            };
            for ($case = 0; $case < 80; ++$case) {
                $nodes = [];
                $sets = [];
                for ($i = 0; $i < 3; ++$i) {
                    $values = [];
                    for ($j = 0; $j < 12; ++$j) { $values[] = $random(40); }
                    $nodes[] = new DateListSchedule(...array_map(at(...), $values));
                    $sets[] = array_values(array_unique($values));
                }
                for ($i = 0; $i < 22; ++$i) {
                    $a = $random(count($nodes));
                    $b = $random(count($nodes));
                    $low = $random(40);
                    $high = $low + $random(41 - $low);
                    switch ($random(3)) {
                        case 0:
                            $nodes[] = new CompositeSchedule($nodes[$a], $nodes[$b], $nodes[$a]);
                            $sets[] = array_values(array_unique(array_merge($sets[$a], $sets[$b])));
                            break;
                        case 1:
                            $nodes[] = new BoundedSchedule($nodes[$a], at($low), at($high));
                            $sets[] = array_values(array_filter($sets[$a], static fn (int $n): bool => $n >= $low && $n <= $high));
                            break;
                        default:
                            $nodes[] = new ExcludedSchedule($nodes[$a], new ExclusionWindow(at($low), at($high)));
                            $sets[] = array_values(array_filter($sets[$a], static fn (int $n): bool => $n < $low || $n > $high));
                            break;
                    }
                }
                $root = new CompositeSchedule(...array_slice($nodes, -5));
                $expected = array_values(array_unique(array_merge(...array_slice($sets, -5))));
                sort($expected, SORT_NUMERIC);
                for ($q = 0; $q <= 41; ++$q) {
                    $next = $prev = null;
                    foreach ($expected as $second) {
                        if ($second <= $q) { $prev = $second; } else { $next = $second; break; }
                    }
                    same(ts($root->nextRunAfter(at($q))), $next);
                    same(ts($root->previousRunAtOrBefore(at($q))), $prev);
                }
            }
        },
        'mixed search is isolated across interleaved Fibers and thrown lookups' => static function (): void {
            $leaf = new class implements ScheduleInterface {
                public int $calls = 0;
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
                {
                    ++$this->calls;
                    Fiber::suspend($after->getTimestamp());
                    return $after->modify('+1 second');
                }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $at; }
            };
            $graph = new CompositeSchedule(new BoundedSchedule($leaf), new ExcludedSchedule($leaf));
            $a = new Fiber(static fn (): ?int => ts($graph->nextRunAfter(at(10))));
            $b = new Fiber(static fn (): ?int => ts($graph->nextRunAfter(at(10))));
            same($a->start(), 10);
            same($b->start(), 10);
            $b->resume();
            $a->resume();
            same($a->getReturn(), 11);
            same($b->getReturn(), 11);
            same($leaf->calls, 2);

            $failure = new RuntimeException('original collaborator failure');
            $throwing = new class($failure) implements ScheduleInterface {
                public function __construct(private RuntimeException $failure) {}
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { throw $this->failure; }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { throw $this->failure; }
            };
            $root = new CompositeSchedule(new BoundedSchedule($throwing), new ExcludedSchedule($throwing));
            same(throws(RuntimeException::class, static fn () => $root->nextRunAfter(at(10))), $failure);
            same(throws(RuntimeException::class, static fn () => $root->previousRunAtOrBefore(at(10))), $failure);
        },
        'deep mixed chains do not rely on the PHP call stack' => static function (): void {
            $root = new DateListSchedule(at(0), at(100));
            // Retain every node so disposal can be done iteratively as well.
            // This scenario tests lookup, not the PHP engine's object destruction.
            $nodes = [$root];
            for ($i = 0; $i < 5000; ++$i) {
                $root = $i % 2 === 0 ? new BoundedSchedule($root) : new ExcludedSchedule($root);
                $nodes[] = $root;
            }
            same(ts($root->nextRunAfter(at(0))), 100);
            same(ts($root->previousRunAtOrBefore(at(0))), 0);
            unset($root);
            while ($nodes !== []) { array_pop($nodes); }
        },
    ];
}
