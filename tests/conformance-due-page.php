<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use Componenta\Scheduler\ScheduleState;
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use RuntimeException;

/** @return array<string, Closure(): void> */
function duePageConformanceCases(): array
{
    return [
        'due profile detects missing resume, wrong cursor order and exact future-page faults' => static function (): void {
            foreach ([
                'resume' => 'Resumed work did not return to the due page.',
                'early' => 'Future work became due before its exact cursor.',
                'late' => 'Wrong chronological due order at the future cursor.',
                'order' => 'Wrong chronological due order at the future cursor.',
                'snapshot' => 'Future due snapshot changed definition.',
                'limit' => 'Future work exceeded the due page limit.',
            ] as $fault => $diagnostic) {
                $resumed = false;
                $future = null;
                $applied = false;
                $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result, array $args) use ($fault, &$resumed, &$future, &$applied): mixed {
                    if ($method === 'register' && $result === true && $args[0]->nextRun?->getTimestamp() === 1767225605) {
                        $future = $args[0];
                    }
                    if ($method === 'setPaused' && $args === ['01', false] && $result === true) {
                        $resumed = true;
                    }
                    if ($method !== 'due') { return $result; }
                    $query = $args[0]->format('U.u');
                    $limit = $args[1];
                    if ($fault === 'resume' && $resumed && $query === '1767225600.000000') {
                        $applied = true;
                        return array_values(array_filter($result, static fn (ScheduleState $state): bool => $state->task->id !== '01'));
                    }
                    if ($fault === 'early' && $query === '1767225604.999999') {
                        $applied = true;
                        return [...$result, $future ?? throw new RuntimeException('Negative control had no future snapshot.')];
                    }
                    if ($query !== '1767225605.000000') { return $result; }
                    if ($fault === 'limit' && $limit === 2) {
                        $applied = true;
                        return [...$result, $future ?? throw new RuntimeException('Negative control had no future snapshot.')];
                    }
                    if ($limit !== 3) { return $result; }
                    if ($fault === 'late') {
                        $applied = true;
                        return array_values(array_filter($result, static fn (ScheduleState $state): bool => $state->nextRun?->getTimestamp() !== 1767225605));
                    }
                    if ($fault === 'order') {
                        $applied = true;
                        usort($result, static fn (ScheduleState $a, ScheduleState $b): int => strcmp($a->task->id, $b->task->id));
                        return $result;
                    }
                    if ($fault === 'snapshot') {
                        $applied = true;
                        return array_map(static fn (ScheduleState $state): ScheduleState => $state->nextRun?->getTimestamp() === 1767225605
                            ? new ScheduleState($state->task, $state->revision + 1, $state->nextRun, $state->paused)
                            : $state, $result);
                    }
                    return $result;
                });
                $case = StoreConformance::coreCases(static fn (): StoreFixture => $fixture)['store: due ordering and pause'];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        },
    ];
}
