<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, MemoryStore, OnceSchedule, Scheduler};
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function promotionEquivalenceCases(): array
{
    return [
        'bounded and eager readiness preserve public acquisition semantics through mixed fractional-clock traces' => static function (): void {
            // No quarantine profile: a promotion budget alone must never
            // change an acquisition or settlement outcome. Token values are
            // authority-local; compare the returned transport values instead.
            $clock = new TestClock(at(0));
            $stores = array_map(static fn (?int $budget): MemoryStore => new MemoryStore(
                $clock,
                outboxCapacity: null,
                scheduleCapacity: null,
                maxPromotionsPerClaim: $budget,
            ), [null, 1, 7]);
            $schedulers = array_map(static fn (MemoryStore $store): Scheduler => new Scheduler($store, $clock), $stores);
            $view = static fn (?Delivery $delivery): ?array => $delivery === null ? null : [
                $delivery->occurrence->id,
                $delivery->occurrence->taskId,
                $delivery->occurrence->handler,
                $delivery->occurrence->payload,
                $delivery->occurrence->scheduledAt->format('U.u e'),
                $delivery->attempt,
                $delivery->leaseUntil->format('U.u e'),
            ];
            $sequence = 0;
            $stage = static function () use ($schedulers, &$sequence): void {
                $id = 'equivalence:' . ++$sequence;
                $definition = task($id, new OnceSchedule(at(0)));
                foreach ($schedulers as $scheduler) {
                    same($scheduler->register($definition, at(0)), true);
                    same($scheduler->tick(1, 1)->staged, 1);
                }
            };
            /** @var list<list<Delivery>> $handles */
            $handles = [];
            $claim = static function (int $duration) use ($stores, $view, &$handles): bool {
                $deliveries = array_map(static fn (MemoryStore $store): ?Delivery => $store->claim($duration), $stores);
                foreach ($deliveries as $delivery) { same($view($delivery), $view($deliveries[0])); }
                if ($deliveries[0] === null) { return false; }
                $handles[] = $deliveries;
                return true;
            };
            for ($i = 0; $i < 80; ++$i) { $stage(); }
            for ($i = 0; $i < 80; ++$i) { same($claim(1 + $i % 5), true); }
            $clock->time = at(5);
            $now = $highWater = 5_000_000;
            $claims = $settled = $rejected = $renewed = $released = 0;
            mt_srand(183708);
            for ($i = 0; $i < 6000; ++$i) {
                $handle = $handles[mt_rand(max(0, count($handles) - 100), count($handles) - 1)];
                if ($i % 17 === 0) {
                    // Exercise strictly-before, equal and strictly-after the
                    // exact lease boundary, including clock rollbacks.
                    $deadline = $handle[0]->leaseUntil;
                    $now = $deadline->getTimestamp() * 1_000_000 + (int) $deadline->format('u') + mt_rand(-1, 1);
                } else {
                    $now = max(0, $now + mt_rand(-750_000, 1_250_000));
                }
                $highWater = max($highWater, $now);
                $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($now, 1_000_000), $now % 1_000_000));
                if ($date === false) { throw new RuntimeException('Invalid trace instant.'); }
                $clock->time = $date->setTimezone(new DateTimeZone('UTC'));
                $duration = mt_rand(1, 20);
                switch (mt_rand(0, 7)) {
                    case 0:
                    case 1:
                        $stage();
                        break;
                    case 2:
                    case 3:
                    case 4:
                        if ($claim($duration)) { ++$claims; }
                        break;
                    case 5:
                        $results = [];
                        foreach ($stores as $j => $store) { $results[] = $store->acknowledge($handle[$j]); }
                        same($results, array_fill(0, count($stores), $results[0]));
                        if ($results[0]) { ++$settled; } else { ++$rejected; }
                        break;
                    case 6:
                        $delay = mt_rand(0, 25);
                        $results = [];
                        foreach ($stores as $j => $store) { $results[] = $store->release($handle[$j], $delay); }
                        same($results, array_fill(0, count($stores), $results[0]));
                        if ($results[0]) { ++$released; } else { ++$rejected; }
                        break;
                    default:
                        $results = [];
                        foreach ($stores as $j => $store) {
                            $renewal = $store->renew($handle[$j], $duration);
                            if ($renewal !== null) { same($renewal->token, $handle[$j]->token); }
                            $results[] = $view($renewal);
                        }
                        same($results, array_fill(0, count($stores), $results[0]));
                        if ($results[0] !== null) { ++$renewed; } else { ++$rejected; }
                        break;
                }
                foreach ($stores as $store) {
                    same($store->pendingCount, $sequence - $settled);
                    same($store->failedCount, 0);
                }
            }
            if (min($claims, $settled, $rejected, $renewed, $released) < 10) {
                throw new RuntimeException('Insufficient successful and rejected delivery operations: ' . json_encode([$claims, $settled, $rejected, $renewed, $released]));
            }
            // All possible leases and release delays have now elapsed. Drain
            // in lockstep to prove that no index entry was lost or stranded.
            $clock->time = at(intdiv($highWater, 1_000_000) + 100);
            $remaining = $sequence - $settled;
            for ($i = 0; $i < $remaining; ++$i) {
                same($claim(20), true);
                $latest = $handles[count($handles) - 1];
                foreach ($stores as $j => $store) { same($store->acknowledge($latest[$j]), true); }
            }
            same($claim(20), false);
            foreach ($stores as $store) { same($store->pendingCount, 0); }
        },
    ];
}
