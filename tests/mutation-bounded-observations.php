<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, FailedOccurrence};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function boundedObservationCases(): array
{
    $recovery = 'store: exhausted attempts and fenced recovery';
    $pages = 'store: failure pages are bounded and strictly ordered';
    $final = 'store: final allowed acquisition retains settlement authority';
    return [
        'bounded profile detects corrupt final acquisition metadata and stale settlement responses' => static function () use ($final, $recovery): void {
            $attempt = static fn (Delivery $d): Delivery => new Delivery($d->occurrence, $d->token, $d->leaseUntil, $d->attempt + 1);
            $payload = static fn (Delivery $d): Delivery => new Delivery(wrongOccurrence($d->occurrence, $d->occurrence->taskId, payload: 'corrupted'), $d->token, $d->leaseUntil, $d->attempt);
            $deadline = static fn (Delivery $d): Delivery => new Delivery($d->occurrence, $d->token, $d->leaseUntil->modify('+1 second'), $d->attempt);
            foreach ([
                [$final, 'claim', 1, $attempt, 'Incorrect first acquisition.'],
                [$final, 'claim', 1, $payload, 'Incorrect first acquisition.'],
                [$final, 'claim', 2, $attempt, 'Final acquisition changed identity or deadline.'],
                [$final, 'claim', 2, $payload, 'Final acquisition changed identity or deadline.'],
                [$final, 'claim', 2, $deadline, 'Final acquisition changed identity or deadline.'],
                [$final, 'renew', 1, $attempt, 'Final acquisition could not renew.'],
                [$final, 'renew', 1, $payload, 'Final acquisition could not renew.'],
                [$final, 'renew', 1, $deadline, 'Final acquisition could not renew.'],
                [$final, 'renew', 1, static fn (Delivery $d): Delivery => new Delivery($d->occurrence, 'wrong-token', $d->leaseUntil, $d->attempt), 'Final acquisition could not renew.'],
                [$final, 'renew', 2, static fn (mixed $result, array $args): Delivery => $args[0], 'Earlier acquisition could renew.'],
                [$final, 'renew', 3, static fn (mixed $result, array $args): Delivery => $args[0], 'Earlier acquisition could renew.'],
                [$final, 'claim', 2, static fn (Delivery $d, array $args, Delivery $first): Delivery => new Delivery($d->occurrence, $first->token, $d->leaseUntil, $d->attempt), 'Final acquisition changed identity or deadline.'],
                [$final, 'release', 2, static fn () => true, 'Earlier acquisition could release.'],
                [$final, 'acknowledge', 2, static fn () => true, 'Earlier acquisition could acknowledge.'],
                [$final, 'release', 3, static fn () => true, 'Earlier acquisition could release.'],
                [$final, 'acknowledge', 3, static fn () => true, 'Earlier acquisition could acknowledge.'],
                [$recovery, 'discard', 3, static fn () => true, 'Discarded failure retained authority.'],
                [$recovery, 'redrive', 4, static fn () => true, 'Discarded failure retained authority.'],
            ] as [$scenario, $method, $ordinal, $corrupt, $diagnostic]) {
                $applied = false;
                $first = null;
                $fixture = faultFixture('bounded', static function (string $name, int $call, mixed $result, array $args) use ($method, $ordinal, $corrupt, &$applied, &$first): mixed {
                    if ($name === 'claim' && $call === 1 && $result instanceof Delivery) { $first = $result; }
                    if ($name !== $method || $call !== $ordinal) { return $result; }
                    $applied = true;
                    return $corrupt($result, $args, $first);
                });
                $case = StoreConformance::boundedCases(static fn (): StoreFixture => $fixture)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        },
        'bounded profile observes both availability and quarantine at the former lease deadline' => static function () use ($final, $recovery, $pages): void {
            foreach ([
                [$recovery, 10, '000000', 'claim', 'Discarded occurrence reappeared at its former lease deadline.'],
                [$recovery, 10, '000000', 'failure', 'Discarded occurrence reappeared at its former lease deadline.'],
                [$pages, 10, '000000', 'claim', 'Discarded page records reappeared at their former lease deadline.'],
                [$pages, 10, '000000', 'failures', 'Discarded page records reappeared at their former lease deadline.'],
                [$final, 5, '000000', 'claim', 'Renewed final acquisition was prematurely quarantined.'],
                [$final, 5, '000000', 'failure', 'Renewed final acquisition was prematurely quarantined.'],
                [$final, 11, '500000', 'claim', 'Acknowledged final acquisition reappeared.'],
                [$final, 11, '500000', 'failure', 'Acknowledged final acquisition reappeared.'],
            ] as [$scenario, $seconds, $micros, $target, $diagnostic]) {
                $boundary = (1767225600 + $seconds) . '.' . $micros;
                $observed = null;
                $last = null;
                $applied = false;
                $fixture = faultFixture('bounded', static function (string $method, int $ordinal, mixed $result) use (&$observed, &$last, $boundary, $target, &$applied): mixed {
                    if ($method === 'claim' && $result instanceof Delivery) { $last = $result; }
                    if ($method !== $target || $observed?->format('U.u') !== $boundary) { return $result; }
                    $delivery = $last ?? throw new RuntimeException('Negative control had no acquisition.');
                    $applied = true;
                    if ($target === 'claim') { return $delivery; }
                    $failure = new FailedOccurrence($delivery->occurrence, 'stale-failure', 2, $observed);
                    return $target === 'failures' ? [$failure] : $failure;
                });
                $wrapped = new StoreFixture($fixture->schedules, $fixture->outbox, static function (DateTimeImmutable $time) use ($fixture, &$observed): void {
                    $observed = $time;
                    $fixture->setTime($time);
                }, $fixture->failures);
                $case = StoreConformance::boundedCases(static fn (): StoreFixture => $wrapped)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        },
    ];
}
