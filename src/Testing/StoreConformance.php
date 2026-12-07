<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Testing;

use Closure;
use Componenta\Scheduler\BoundedSchedule;
use Componenta\Scheduler\CommitResult;
use Componenta\Scheduler\CompositeSchedule;
use Componenta\Scheduler\CronFoldPolicy;
use Componenta\Scheduler\CronGapPolicy;
use Componenta\Scheduler\CronSchedule;
use Componenta\Scheduler\DateListSchedule;
use Componenta\Scheduler\ExcludedSchedule;
use Componenta\Scheduler\ExclusionWindow;
use Componenta\Scheduler\ConditionalPauseStoreInterface;
use Componenta\Scheduler\Delivery;
use Componenta\Scheduler\FailedOccurrence;
use Componenta\Scheduler\IntervalSchedule;
use Componenta\Scheduler\MissedRunPolicy;
use Componenta\Scheduler\Occurrence;
use Componenta\Scheduler\OnceSchedule;
use Componenta\Scheduler\OutboxPollStatus;
use Componenta\Scheduler\PollingOutboxStoreInterface;
use Componenta\Scheduler\Planner;
use Componenta\Scheduler\RegistrationStatus;
use Componenta\Scheduler\ReplacementResult;
use Componenta\Scheduler\RetirementResult;
use Componenta\Scheduler\ScheduledTask;
use Componenta\Scheduler\ScheduleState;
use Componenta\Scheduler\ScheduleInterface;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Portable, runner-independent acceptance cases for store adapters. */
final class StoreConformance
{
    private const BASE = 1767225600;

    /**
     * Fresh isolated authority per case, no concurrent writers, room for at least
     * four registrations, three occurrences and two tombstones, >= 3 attempts.
     * In this quiescent test profile, due pages and eligible claims make progress.
     * @param callable(): StoreFixture $fresh
     * @return array<string, Closure(): void>
     */
    public static function coreCases(callable $fresh): array
    {
        return self::bind($fresh, [
            'store: due ordering and pause' => static function (StoreFixture $f): void {
                $s = $f->schedules;
                foreach (['2', '01', '10'] as $id) {
                    self::check($s->register(self::initial($id)), 'Registration failed.');
                }
                // Its ID sorts before all three earlier cursors. This distinguishes
                // chronological due ordering from sorting by ID alone.
                $future = self::initial('00-future', 5);
                self::check($s->register($future), 'Future registration failed.');
                self::check(!$s->register(self::initial('2', 9)), 'Duplicate registration changed identity.');
                self::check($s->state('2')?->nextRun?->getTimestamp() === self::BASE, 'Duplicate changed cursor.');
                self::check($s->due(self::at(-1), 3) === [], 'Future work is not due.');
                $ids = array_map(static fn (ScheduleState $state): string => $state->task->id, $s->due(self::at(), 2));
                self::check($ids === ['01', '10'], 'Wrong bounded binary order.');
                self::check($s->setPaused('01', true), 'Pause failed.');
                $revision = $s->state('01')?->revision;
                self::check($revision === 1 && $s->setPaused('01', true), 'Pause must advance revision once.');
                self::check($s->state('01')?->revision === $revision, 'Repeated pause changed revision.');
                $ids = array_map(static fn (ScheduleState $state): string => $state->task->id, $s->due(self::at(), 3));
                self::check($ids === ['10', '2'], 'Paused work appeared in due page.');
                self::check($s->setPaused('01', false), 'Resume failed.');
                self::check($s->state('01')?->revision === 2, 'Resume did not advance revision.');
                $ids = array_map(static fn (ScheduleState $state): string => $state->task->id, $s->due(self::at(), 3));
                self::check($ids === ['01', '10', '2'], 'Resumed work did not return to the due page.');
                // Leave two older due records so the profile needs no larger
                // page than the original three-record fixture permits.
                self::check($s->setPaused('01', true), 'Second pause failed.');
                $ids = array_map(static fn (ScheduleState $state): string => $state->task->id, $s->due(self::at(4, 999999), 3));
                self::check($ids === ['10', '2'], 'Future work became due before its exact cursor.');
                $due = $s->due(self::at(5), 3);
                $ids = array_map(static fn (ScheduleState $state): string => $state->task->id, $due);
                self::check($ids === ['10', '2', '00-future'], 'Wrong chronological due order at the future cursor.');
                self::check(self::sameState($due[2], $future), 'Future due snapshot changed definition.');
                $ids = array_map(static fn (ScheduleState $state): string => $state->task->id, $s->due(self::at(5), 2));
                self::check($ids === ['10', '2'], 'Future work exceeded the due page limit.');
            },
            'store: registration definition survives lifecycle transitions' => static function (StoreFixture $f): void {
                $s = $f->schedules;
                $task = new ScheduledTask('definition:v1', 'report.run', "\0\xfforiginal", new IntervalSchedule(self::at(3), 7), MissedRunPolicy::Skip, 3);
                $initial = new ScheduleState($task, 0, self::at(10));
                self::check($s->register($initial), 'Registration failed.');
                self::check(self::sameState(self::state($f, $task->id), $initial), 'Registration snapshot changed.');
                $duplicate = new ScheduledTask($task->id, 'other.run', 'replacement', new OnceSchedule(self::at()), MissedRunPolicy::Latest);
                self::check(!$s->register(new ScheduleState($duplicate, 0, self::at())), 'Duplicate registration changed identity.');
                $state = self::state($f, $task->id);
                self::check(self::sameState($state, $initial), 'Duplicate changed task definition.');
                self::check($s->due(self::at(9), 1) === [], 'Definition became due too early.');
                $due = $s->due(self::at(10), 1);
                self::check(count($due) === 1 && self::sameState($due[0], $initial), 'Due snapshot changed.');
                $planner = new Planner();
                $f->setTime(self::at(19));
                $beforePause = $planner->plan($state, self::at(19), 3);
                self::check($s->setPaused($task->id, true), 'Pause failed.');
                self::check(self::sameState(self::state($f, $task->id), new ScheduleState($task, 1, self::at(10), true)), 'Paused snapshot changed.');
                self::check($s->due(self::at(19), 1) === [], 'Paused definition is due.');
                self::check($s->commit($beforePause) === CommitResult::Conflict, 'Paused plan was accepted.');
                self::check($s->setPaused($task->id, false), 'Resume failed.');
                $resumed = self::state($f, $task->id);
                self::check(self::sameState($resumed, new ScheduleState($task, 2, self::at(10))), 'Resumed snapshot changed.');
                self::check($s->commit($beforePause) === CommitResult::Conflict, 'Pre-pause plan was accepted after resume.');
                self::check($s->commit($planner->plan($resumed, self::at(19), 3)) === CommitResult::Committed, 'Resumed plan was not committed.');
                self::check(self::sameState(self::state($f, $task->id), new ScheduleState($task, 3, self::at(24))), 'Committed snapshot changed.');
                $replacement = new ScheduledTask('definition:v2', 'report.v2', "\0\xfereplacement", new IntervalSchedule(self::at(2), 11), MissedRunPolicy::Latest);
                $new = new ScheduleState($replacement, 0, self::at(13));
                self::check($s->replace($task->id, $new) === ReplacementResult::Replaced, 'Replacement failed.');
                self::check($s->status($task->id) === RegistrationStatus::Retired, 'Old definition remained registered.');
                $snapshot = self::state($f, $replacement->id);
                self::check(self::sameState($snapshot, $new), 'Replacement snapshot changed.');
                self::check($s->commit($planner->plan($snapshot, self::at(19), 3)) === CommitResult::Committed, 'Replacement plan was not committed.');
                $expected = [new Occurrence($task, self::at(17)), new Occurrence($replacement, self::at(13))];
                $remaining = [];
                foreach ($expected as $run) { $remaining[$run->id] = $run; }
                for ($i = 0; $i < 2; ++$i) {
                    $delivery = self::claim($f);
                    $run = $remaining[$delivery->occurrence->id] ?? null;
                    self::check($run !== null && self::sameOccurrence($delivery->occurrence, $run), 'Lifecycle changed staged occurrence.');
                    unset($remaining[$delivery->occurrence->id]);
                    self::check($f->outbox->acknowledge($delivery), 'Acknowledgement failed.');
                }
                self::check($remaining === [] && $f->outbox->claim(10) === null, 'Lifecycle lost or invented staged work.');
            },
            'store: atomic batch and stale commit' => static function (StoreFixture $f): void {
                $task = new ScheduledTask('batch', 'report.run', "\0\xffpayload", new IntervalSchedule(self::at(), 1), MissedRunPolicy::CatchUp);
                self::check($f->schedules->register(new ScheduleState($task, 0, self::at())), 'Registration failed.');
                $planner = new Planner();
                $a = $planner->plan(self::state($f, 'batch'), self::at(2), 3);
                $b = $planner->plan(self::state($f, 'batch'), self::at(2), 3);
                self::check($f->schedules->commit($a) === CommitResult::Committed, 'Batch commit failed.');
                self::check($f->schedules->commit($b) === CommitResult::Conflict, 'Stale commit was accepted.');
                $state = self::state($f, 'batch');
                self::check($state->revision === 1 && $state->nextRun?->getTimestamp() === self::BASE + 3, 'Wrong advanced cursor or revision.');
                $f->setTime(self::at(2));
                $seen = [];
                for ($i = 0; $i < 3; ++$i) {
                    $delivery = self::claim($f);
                    $run = $delivery->occurrence;
                    $expected = new Occurrence($task, $run->scheduledAt);
                    self::check(self::sameOccurrence($run, $expected), 'Occurrence identity/content changed.');
                    self::check(!isset($seen[$run->id]), 'Duplicate staged occurrence.');
                    $seen[$run->id] = $run->scheduledAt->getTimestamp();
                    self::check($f->outbox->acknowledge($delivery), 'Acknowledgement failed.');
                }
                sort($seen, SORT_NUMERIC);
                self::check($seen === [self::BASE, self::BASE + 1, self::BASE + 2], 'Batch lost or invented an occurrence.');
                self::check($f->outbox->claim(10) === null, 'Unexpected extra staged occurrence.');
            },
            'store: lifecycle invalidates plans but retains staged work' => static function (StoreFixture $f): void {
                $s = $f->schedules;
                $expected = self::stage($f, 'old');
                self::check(self::state($f, 'old')->nextRun === null, 'One-shot is not exhausted.');
                self::check($s->status('missing') === RegistrationStatus::Unknown, 'Unknown status is wrong.');
                self::check($s->replace('old', self::initial('new')) === ReplacementResult::Replaced, 'Replacement failed.');
                self::check($s->status('old') === RegistrationStatus::Retired && $s->state('old') === null, 'Old generation still registered.');
                self::check(!$s->register(self::initial('old')), 'Retired ID was reused.');
                $plan = (new Planner())->plan(self::state($f, 'new'), self::at(), 1);
                self::check($s->retire('new') === RetirementResult::Retired, 'Retirement failed.');
                self::check($s->commit($plan) === CommitResult::Conflict, 'Retired plan was accepted.');
                self::check($s->retire('new') === RetirementResult::AlreadyRetired, 'Repeated retirement is not idempotent.');
                self::check($s->replace('old', self::initial('new')) === ReplacementResult::AlreadyReplaced, 'Replacement history was lost.');
                $delivery = self::claim($f);
                self::check(self::sameOccurrence($delivery->occurrence, $expected), 'Previously staged work was lost.');
                self::check($f->outbox->acknowledge($delivery) && $f->outbox->claim(10) === null, 'Retired work was restaged.');
            },
            'store: lease expiry and fencing' => static function (StoreFixture $f): void {
                $expected = self::stage($f, 'lease');
                $f->setTime(self::at(0, 900000));
                $a = self::claim($f, 5);
                self::check($a->attempt === 1 && $a->leaseUntil == self::at(5, 900000) && self::sameOccurrence($a->occurrence, $expected), 'Incorrect initial lease or attempt.');
                $f->setTime(self::at(5, 899999));
                self::check($f->outbox->claim(5) === null, 'Lease was shortened.');
                $f->setTime(self::at(5, 900000));
                self::check(!$f->outbox->acknowledge($a), 'Expired acknowledgement must fail.');
                $b = self::claim($f, 5);
                self::check($b->attempt === 2 && $b->token !== $a->token && $b->leaseUntil == self::at(10, 900000) && self::sameOccurrence($b->occurrence, $expected), 'Redelivery identity/attempt is wrong.');
                self::check($f->outbox->renew($a, 5) === null && !$f->outbox->release($a) && !$f->outbox->acknowledge($a), 'Stale token retained authority.');
                self::check($f->outbox->acknowledge($b) && $f->outbox->claim(5) === null, 'Current acknowledgement did not settle.');
                // A still-leased record is invisible to an immediate claim.
                // Check ownership before expiry and then verify terminal
                // settlement at the original deadline.
                self::check($f->outbox->renew($b, 5) === null, 'Acknowledged acquisition could renew.');
                self::check(!$f->outbox->release($b), 'Acknowledged acquisition could release.');
                self::check(!$f->outbox->acknowledge($b), 'Acknowledged acquisition could acknowledge again.');
                $f->setTime(self::at(10, 900000));
                self::check($f->outbox->claim(5) === null, 'Acknowledged occurrence was redelivered.');
            },
            'store: renewal and delayed release' => static function (StoreFixture $f): void {
                $expected = self::stage($f, 'renew');
                $a = self::claim($f, 10);
                self::check($a->attempt === 1 && $a->leaseUntil == self::at(10) && self::sameOccurrence($a->occurrence, $expected), 'Incorrect initial renewal acquisition.');
                $f->setTime(self::at(2));
                $short = $f->outbox->renew($a, 1);
                self::check($short !== null && $short->leaseUntil == $a->leaseUntil && $short->token === $a->token && $short->attempt === $a->attempt && self::sameOccurrence($short->occurrence, $expected), 'Renewal shortened lease.');
                $long = $f->outbox->renew($a, 15);
                self::check($long !== null && $long->token === $a->token && $long->attempt === $a->attempt && $long->leaseUntil == self::at(17) && self::sameOccurrence($long->occurrence, $expected), 'Renewal changed acquisition identity or deadline.');
                $f->setTime(self::at(10, 500000));
                self::check($f->outbox->release($a, 2), 'Earlier snapshot of renewed acquisition lost authority.');
                self::check(!$f->outbox->acknowledge($a), 'Released token remained live.');
                $f->setTime(self::at(12, 499999));
                self::check($f->outbox->claim(10) === null, 'Delayed release became ready too early.');
                $f->setTime(self::at(12, 500000));
                $b = self::claim($f);
                self::check($b->attempt === 2 && self::sameOccurrence($b->occurrence, $expected) && $b->token !== $a->token && $b->leaseUntil == self::at(22, 500000), 'Released occurrence was not recovered.');
                self::check($f->outbox->acknowledge($b), 'Recovery acknowledgement failed.');
            },
            'store: lease ownership is scoped to the occurrence and actual deadline' => static function (StoreFixture $f): void {
                $left = self::stage($f, 'lease-a');
                $right = self::stage($f, 'lease-b');
                $a = self::claim($f, 10);
                $b = self::claim($f, 10);
                $expected = [$left->id => $left, $right->id => $right];
                foreach ([$a, $b] as $delivery) {
                    $run = $expected[$delivery->occurrence->id] ?? null;
                    self::check($run !== null && self::sameOccurrence($delivery->occurrence, $run), 'Wrong acquired occurrence.');
                    unset($expected[$delivery->occurrence->id]);
                    self::check($delivery->attempt === 1 && $delivery->leaseUntil == self::at(10), 'Wrong acquisition deadline or attempt.');
                }
                self::check($expected === [] && $a->token !== $b->token, 'Acquisitions must have distinct identities.');
                $cross = new Delivery($a->occurrence, $b->token, $b->leaseUntil, $b->attempt);
                self::check($f->outbox->renew($cross, 20) === null, 'Foreign token renewed a different occurrence.');
                self::check(!$f->outbox->release($cross), 'Foreign token released a different occurrence.');
                self::check(!$f->outbox->acknowledge($cross), 'Foreign token acknowledged a different occurrence.');
                self::check($f->outbox->claim(10) === null, 'Rejected cross-occurrence settlement changed availability.');
                // The caller's snapshot is evidence of acquisition, not the authority
                // for its current deadline, attempt count, or stored occurrence.
                $altered = new Occurrence(new ScheduledTask($a->occurrence->taskId, 'altered.run', 'altered', new OnceSchedule($a->occurrence->scheduledAt)), $a->occurrence->scheduledAt);
                $view = new Delivery($altered, $a->token, self::at(), 99);
                $renewed = $f->outbox->renew($view, 20);
                self::check($renewed !== null && $renewed->token === $a->token && $renewed->attempt === 1
                    && $renewed->leaseUntil == self::at(20) && self::sameOccurrence($renewed->occurrence, $a->occurrence), 'Renewal trusted caller snapshot metadata.');
                $f->setTime(self::at(10));
                $future = new Delivery($b->occurrence, $b->token, self::at(100), $b->attempt);
                self::check($f->outbox->renew($future, 20) === null && !$f->outbox->release($future) && !$f->outbox->acknowledge($future), 'Caller deadline extended an expired claim.');
                $again = self::claim($f, 10);
                self::check(self::sameOccurrence($again->occurrence, $b->occurrence) && $again->attempt === 2
                    && $again->token !== $b->token && $again->leaseUntil == self::at(20), 'Rejected settlement changed redelivery.');
                self::check($f->outbox->acknowledge($again) && $f->outbox->acknowledge($a), 'Legitimate acquisition lost ownership.');
                self::check($f->outbox->claim(10) === null, 'Settled occurrences remained available.');
            },
            'store: third acquisition fences every previous token' => static function (StoreFixture $f): void {
                $expected = self::stage($f, 'token-reuse');
                $a = self::claim($f, 5);
                self::check($a->attempt === 1 && $a->leaseUntil == self::at(5) && self::sameOccurrence($a->occurrence, $expected), 'Incorrect initial acquisition.');
                self::check($f->outbox->release($a), 'Initial release failed.');
                $b = self::claim($f, 5);
                self::check($b->attempt === 2 && $b->token !== $a->token && $b->leaseUntil == self::at(5) && self::sameOccurrence($b->occurrence, $expected), 'Incorrect second acquisition.');
                $f->setTime(self::at(5));
                $c = self::claim($f, 5);
                self::check($c->attempt === 3 && $c->leaseUntil == self::at(10) && self::sameOccurrence($c->occurrence, $expected), 'Incorrect third acquisition.');
                self::check($c->token !== $a->token && $c->token !== $b->token, 'Acquisition reused a previous token.');
                self::rejectAcquisitions($f, [$a, $b]);
                self::check($f->outbox->claim(5) === null && $f->outbox->acknowledge($c), 'Current acquisition lost ownership.');
                self::check($f->outbox->claim(5) === null, 'Settled occurrence remained available.');
            },
            'store: invalid lease arguments do not settle an occurrence' => static function (StoreFixture $f): void {
                self::stage($f, 'invalid');
                self::reject(static fn () => $f->outbox->claim(0));
                self::reject(static fn () => $f->outbox->claim(604801));
                $delivery = self::claim($f);
                self::check($delivery->attempt === 1, 'Invalid claim consumed an attempt.');
                self::reject(static fn () => $f->outbox->renew($delivery, 0));
                self::reject(static fn () => $f->outbox->renew($delivery, 604801));
                self::reject(static fn () => $f->outbox->release($delivery, -1));
                self::reject(static fn () => $f->outbox->release($delivery, 604801));
                self::check($f->outbox->claim(10) === null && $f->outbox->acknowledge($delivery), 'Rejected settlement altered live ownership.');
            },
        ]);
    }

    /**
     * Fresh authority with exactly two attempts per delivery cycle, room for
     * at least two occurrences and the administrative capability.
     * @param callable(): StoreFixture $fresh
     * @return array<string, Closure(): void>
     */
    public static function boundedCases(callable $fresh): array
    {
        return self::bind($fresh, [
            'store: exhausted attempts and fenced recovery' => static function (StoreFixture $f): void {
                $admin = $f->failures ?? throw new RuntimeException('Missing failure capability.');
                $expected = self::stage($f, 'bounded');
                $a = self::claim($f, 5);
                self::check($a->attempt === 1 && $a->leaseUntil == self::at(5) && self::sameOccurrence($a->occurrence, $expected), 'Incorrect initial bounded acquisition.');
                $f->setTime(self::at(5));
                $b = self::claim($f, 5);
                self::check($b->attempt === 2 && $admin->failure($expected->id) === null && $b->token !== $a->token && $b->leaseUntil == self::at(10) && self::sameOccurrence($b->occurrence, $expected), 'Final acquisition was not allowed.');
                self::check($f->outbox->release($b), 'Final release failed.');
                self::check($f->outbox->claim(5) === null, 'Exceeded attempt budget.');
                $old = $admin->failure($a->occurrence->id) ?? throw new RuntimeException('Exhausted occurrence was lost.');
                self::check($old->attempts === 2 && self::sameOccurrence($old->occurrence, $expected) && $old->failedAt == self::at(5), 'Failure snapshot changed identity, time or attempts.');
                $altered = new Occurrence(new ScheduledTask($old->occurrence->taskId, 'altered.run', 'altered', new OnceSchedule($old->occurrence->scheduledAt)), $old->occurrence->scheduledAt);
                $view = new FailedOccurrence($altered, $old->failureId, 99, self::at());
                self::check($admin->redrive($view) && !$admin->redrive($old), 'Redrive did not fence the failure generation.');
                $c = self::claim($f, 5);
                self::check($c->attempt === 1 && self::sameOccurrence($c->occurrence, $expected) && $c->token !== $b->token && $c->leaseUntil == self::at(10), 'Redrive did not reset the acquisition cycle.');
                self::check($c->token !== $a->token, 'Redrive reused a prior acquisition token.');
                self::rejectAcquisitions($f, [$a, $b]);
                self::check($f->outbox->release($c), 'Release failed.');
                $d = self::claim($f, 5);
                self::check($d->attempt === 2 && $d->token !== $c->token && $d->leaseUntil == self::at(10) && self::sameOccurrence($d->occurrence, $expected), 'Second failure acquisition changed.');
                self::check($d->token !== $a->token && $d->token !== $b->token, 'Redrive reused a prior acquisition token.');
                self::rejectAcquisitions($f, [$a, $b, $c]);
                self::check($f->outbox->release($d) && $f->outbox->claim(5) === null, 'Second failure was not quarantined.');
                $new = $admin->failure($a->occurrence->id) ?? throw new RuntimeException('Missing second failure.');
                self::check($new->attempts === 2 && $new->failedAt == self::at(5) && self::sameOccurrence($new->occurrence, $expected), 'Second failure snapshot changed.');
                self::check($new->failureId !== $old->failureId && !$admin->discard($old) && !$admin->redrive($old), 'Old failure can settle a new generation.');
                self::check($admin->discard($new) && $admin->failure($a->occurrence->id) === null, 'Discard failed.');
                self::check(!$admin->discard($new) && !$admin->redrive($new), 'Discarded failure retained authority.');
                self::check($f->outbox->claim(5) === null, 'Discarded occurrence was redelivered.');
                $f->setTime(self::at(10));
                self::check($f->outbox->claim(5) === null && $admin->failure($expected->id) === null, 'Discarded occurrence reappeared at its former lease deadline.');
            },
            'store: failure pages are bounded and strictly ordered' => static function (StoreFixture $f): void {
                $admin = $f->failures ?? throw new RuntimeException('Missing failure capability.');
                $left = self::stage($f, 'page-a');
                $right = self::stage($f, 'page-b');
                [$firstRun, $secondRun] = strcmp($left->id, $right->id) < 0
                    ? [$left, $right] : [$right, $left];
                for ($i = 0; $i < 4; ++$i) {
                    self::check($f->outbox->release(self::claim($f)), 'Release failed.');
                }
                self::check($f->outbox->claim(10) === null, 'Exceeded attempt budget.');
                $first = $admin->failures(limit: 1);
                $a = $first[0] ?? throw new RuntimeException('Missing first-page record.');
                self::check(count($first) === 1, 'First page exceeded its limit.');
                self::check(self::sameOccurrence($a->occurrence, $firstRun) && $a->attempts === 2 && $a->failedAt == self::at(), 'First failure snapshot changed.');
                $next = $admin->failures($a->occurrence->id, 1);
                $b = $next[0] ?? throw new RuntimeException('Missing next-page record.');
                self::check(count($next) === 1 && strcmp($a->occurrence->id, $b->occurrence->id) < 0, 'Failure page order/cursor is wrong.');
                self::check(self::sameOccurrence($b->occurrence, $secondRun) && $b->attempts === 2 && $b->failedAt == self::at(), 'Next failure snapshot changed.');
                self::check($admin->failures($b->occurrence->id, 1) === [], 'Unexpected trailing failure.');
                self::check($a->failureId !== $b->failureId, 'Distinct failures share an identity.');
                $cross = new FailedOccurrence($a->occurrence, $b->failureId, $b->attempts, $b->failedAt);
                self::check(!$admin->redrive($cross), 'Foreign failure identity redrove a different occurrence.');
                self::check(!$admin->discard($cross), 'Foreign failure identity discarded a different occurrence.');
                self::check($admin->failure($a->occurrence->id)?->failureId === $a->failureId
                    && $admin->failure($b->occurrence->id)?->failureId === $b->failureId, 'Cross-occurrence recovery changed stored failures.');
                self::check($f->outbox->claim(10) === null, 'Cross-occurrence recovery staged work.');
                foreach ([$a, $b] as $failure) {
                    self::check($admin->discard($failure), 'Discard failed.');
                }
                self::check($admin->failures() === [], 'Discarded records remained visible.');
                self::check($f->outbox->claim(10) === null, 'Discarded page records were redelivered.');
                $f->setTime(self::at(10));
                self::check($f->outbox->claim(10) === null && $admin->failures() === [], 'Discarded page records reappeared at their former lease deadline.');
            },
            'store: final allowed acquisition retains settlement authority' => static function (StoreFixture $f): void {
                $admin = $f->failures ?? throw new RuntimeException('Missing failure capability.');
                $expected = self::stage($f, 'final-attempt');
                $first = self::claim($f, 5);
                self::check($first->attempt === 1 && self::sameOccurrence($first->occurrence, $expected), 'Incorrect first acquisition.');
                self::check($f->outbox->release($first), 'First release failed.');
                $last = self::claim($f, 5);
                self::check($last->attempt === 2 && $last->token !== $first->token && $last->leaseUntil == self::at(5) && self::sameOccurrence($last->occurrence, $expected), 'Final acquisition changed identity or deadline.');
                $f->setTime(self::at(1, 500000));
                $renewed = $f->outbox->renew($last, 10);
                self::check($renewed !== null && $renewed->token === $last->token && $renewed->attempt === 2 && $renewed->leaseUntil == self::at(11, 500000) && self::sameOccurrence($renewed->occurrence, $expected), 'Final acquisition could not renew.');
                $f->setTime(self::at(5));
                self::check($f->outbox->claim(5) === null && $admin->failure($expected->id) === null, 'Renewed final acquisition was prematurely quarantined.');
                self::check($f->outbox->acknowledge($last), 'Final acquisition could not acknowledge.');
                self::rejectAcquisitions($f, [$first, $last]);
                $f->setTime(self::at(11, 500000));
                self::check($f->outbox->claim(5) === null && $admin->failure($expected->id) === null, 'Acknowledged final acquisition reappeared.');
            },
        ]);
    }

    /**
     * Optional detailed-poll profile: two attempts per delivery cycle, two
     * registration/outbox slots, one quarantine per poll, administrative port,
     * and eager acquisition of non-exhausted eligible work in quiescence.
     * @param callable(): StoreFixture $fresh
     * @return array<string, Closure(): void>
     */
    public static function pollingCases(callable $fresh): array
    {
        return self::bind($fresh, [
            'store: detailed and legacy acquisition share lease and delay authority' => static function (StoreFixture $f): void {
                $outbox = self::pollingPort($f);
                $admin = $f->failures ?? throw new RuntimeException('Missing failure capability.');
                self::check($outbox->poll(5) === OutboxPollStatus::Idle, 'Empty detailed poll was not idle.');
                $expected = self::stage($f, 'poll-live');
                self::reject(static fn () => $outbox->poll(0));
                self::reject(static fn () => $outbox->poll(604801));
                $first = self::pollDelivery($outbox, 5);
                self::check($first->attempt === 1 && $first->leaseUntil == self::at(5) && self::sameOccurrence($first->occurrence, $expected), 'Incorrect detailed acquisition.');
                self::check($outbox->claim(5) === null, 'Legacy claim bypassed a detailed lease.');
                self::check($outbox->poll(5) === OutboxPollStatus::Idle, 'Live detailed lease did not yield idle.');
                self::check($outbox->release($first, 2), 'Detailed acquisition could not release.');
                $f->setTime(self::at(1, 999999));
                self::check($outbox->poll(5) === OutboxPollStatus::Idle, 'Detailed poll bypassed release delay.');
                $f->setTime(self::at(2));
                $last = self::claim($f, 5);
                self::check($last->attempt === 2 && $last->token !== $first->token && $last->leaseUntil == self::at(7) && self::sameOccurrence($last->occurrence, $expected), 'Legacy reacquisition changed detailed lease identity.');
                self::rejectAcquisitions($f, [$first]);
                $f->setTime(self::at(6, 999999));
                self::check($outbox->poll(5) === OutboxPollStatus::Idle && $admin->failure($expected->id) === null, 'Final live lease was acquired or quarantined early.');
                self::check($outbox->acknowledge($last), 'Final legacy acquisition could not acknowledge.');
                $f->setTime(self::at(7));
                self::check($outbox->poll(5) === OutboxPollStatus::Idle && $admin->failure($expected->id) === null, 'Acknowledged detailed work reappeared.');
            },
            'store: detailed maintenance reports each bounded quarantine and legacy claim remains nullable' => static function (StoreFixture $f): void {
                $outbox = self::pollingPort($f);
                $admin = $f->failures ?? throw new RuntimeException('Missing failure capability.');
                $left = self::stage($f, 'poll-a');
                $right = self::stage($f, 'poll-b');
                $expected = [$left->id => $left, $right->id => $right];
                $tokens = [];
                for ($attempt = 1; $attempt <= 2; ++$attempt) {
                    $remaining = $expected;
                    for ($i = 0; $i < 2; ++$i) {
                        $delivery = self::pollDelivery($outbox, 5);
                        $id = $delivery->occurrence->id;
                        $run = $remaining[$id] ?? null;
                        self::check($run !== null && self::sameOccurrence($delivery->occurrence, $run) && $delivery->attempt === $attempt && $delivery->leaseUntil == self::at(5 * $attempt), 'Detailed acquisition lost or duplicated work.');
                        self::check(!isset($tokens[$delivery->token]), 'Detailed acquisition reused a token.');
                        $tokens[$delivery->token] = true;
                        unset($remaining[$id]);
                    }
                    self::check($outbox->poll(5) === OutboxPollStatus::Idle && $admin->failures() === [], 'Detailed poll settled a live acquisition.');
                    $f->setTime(self::at(5 * $attempt));
                }
                $records = [];
                for ($count = 1; $count <= 2; ++$count) {
                    self::check($outbox->poll(5) === OutboxPollStatus::MaintenancePerformed, 'Exhausted detailed poll did not report maintenance.');
                    $records = $admin->failures();
                    self::check(count($records) === $count, 'Detailed poll exceeded or missed its quarantine budget.');
                    foreach ($records as $record) {
                        $run = $expected[$record->occurrence->id] ?? null;
                        self::check($run !== null && self::sameOccurrence($record->occurrence, $run) && $record->attempts === 2 && $record->failedAt == self::at(10), 'Detailed quarantine changed occurrence metadata.');
                    }
                }
                self::check($records[0]->occurrence->id !== $records[1]->occurrence->id, 'Detailed quarantine duplicated a record.');
                self::check($outbox->poll(5) === OutboxPollStatus::Idle, 'Completed maintenance did not become idle.');
                $old = $records[0];
                self::check($admin->redrive($old), 'Detailed quarantine could not redrive.');
                $first = self::claim($f, 5);
                self::check($first->attempt === 1 && !isset($tokens[$first->token]) && $first->leaseUntil == self::at(15) && self::sameOccurrence($first->occurrence, $old->occurrence), 'Legacy claim did not recover detailed quarantine.');
                $tokens[$first->token] = true;
                self::check($outbox->release($first), 'Redriven legacy acquisition could not release.');
                $last = self::pollDelivery($outbox, 5);
                self::check($last->attempt === 2 && !isset($tokens[$last->token]) && $last->leaseUntil == self::at(15) && self::sameOccurrence($last->occurrence, $old->occurrence), 'Redriven detailed acquisition changed identity.');
                self::check($outbox->release($last), 'Redriven final acquisition could not release.');
                self::check($outbox->claim(5) === null, 'Legacy claim returned an exhausted occurrence.');
                $new = $admin->failure($old->occurrence->id) ?? throw new RuntimeException('Legacy claim did not perform maintenance.');
                self::check($new->failureId !== $old->failureId && $new->attempts === 2 && self::sameOccurrence($new->occurrence, $old->occurrence) && $new->failedAt == self::at(10), 'Legacy maintenance changed failure identity.');
                self::check($outbox->poll(5) === OutboxPollStatus::Idle, 'Legacy maintenance left eligible work.');
            },
            'store: exhausted delayed work remains ineligible until the exact release deadline' => static function (StoreFixture $f): void {
                $outbox = self::pollingPort($f);
                $admin = $f->failures ?? throw new RuntimeException('Missing failure capability.');
                $expected = self::stage($f, 'poll-delayed');
                $first = self::pollDelivery($outbox, 5);
                self::check(self::sameOccurrence($first->occurrence, $expected) && $first->attempt === 1 && $first->leaseUntil == self::at(5), 'Incorrect initial delayed-work acquisition.');
                self::check($outbox->release($first), 'Initial delayed-work acquisition could not release.');
                $last = self::claim($f, 5);
                self::check(self::sameOccurrence($last->occurrence, $expected) && $last->attempt === 2 && $last->token !== $first->token && $last->leaseUntil == self::at(5), 'Incorrect final delayed-work acquisition.');
                $f->setTime(self::at(0, 250000));
                self::check($outbox->release($last, 3), 'Final delayed-work acquisition could not release.');
                self::check($admin->failure($expected->id) === null, 'Final release quarantined work immediately.');
                // The unrelated fresh occurrence must remain acquirable even
                // though the first occurrence has used its attempt budget.
                $fresh = self::stage($f, 'poll-fresh');
                $delivery = self::pollDelivery($outbox, 5);
                self::check(self::sameOccurrence($delivery->occurrence, $fresh) && $delivery->attempt === 1 && $delivery->leaseUntil == self::at(5, 250000), 'Delayed exhausted work blocked or changed fresh acquisition.');
                self::check($admin->failure($expected->id) === null, 'Fresh acquisition quarantined delayed work early.');
                self::check($outbox->acknowledge($delivery), 'Fresh acquisition could not acknowledge.');
                $f->setTime(self::at(3, 249999));
                self::check($outbox->claim(5) === null && $admin->failure($expected->id) === null, 'Legacy claim bypassed exhausted release delay.');
                self::check($outbox->poll(5) === OutboxPollStatus::Idle && $admin->failure($expected->id) === null, 'Detailed poll bypassed exhausted release delay.');
                $f->setTime(self::at(3, 250000));
                foreach ([0, 604801] as $invalid) {
                    self::reject(static fn () => $outbox->poll($invalid));
                    self::check($admin->failures() === [], 'Rejected detailed poll performed maintenance.');
                }
                self::check($outbox->poll(5) === OutboxPollStatus::MaintenancePerformed, 'Exhausted delay did not yield maintenance at its deadline.');
                $failure = $admin->failure($expected->id) ?? throw new RuntimeException('Missing delayed failure.');
                self::check(self::sameOccurrence($failure->occurrence, $expected) && $failure->attempts === 2 && $failure->failedAt == self::at(3, 250000), 'Delayed quarantine changed occurrence metadata.');
                self::check($outbox->poll(5) === OutboxPollStatus::Idle, 'Completed delayed maintenance did not become idle.');
                $page = $admin->failures();
                self::check(count($page) === 1 && $page[0]->failureId === $failure->failureId && self::sameOccurrence($page[0]->occurrence, $expected) && $page[0]->attempts === 2 && $page[0]->failedAt == self::at(3, 250000), 'Completed delayed maintenance changed its retained failure.');
            },
        ]);
    }

    private static function pollingPort(StoreFixture $f): PollingOutboxStoreInterface
    {
        if (!$f->outbox instanceof PollingOutboxStoreInterface) {
            throw new RuntimeException('Missing detailed polling capability.');
        }
        return $f->outbox;
    }

    private static function pollDelivery(PollingOutboxStoreInterface $outbox, int $seconds): Delivery
    {
        $result = $outbox->poll($seconds);
        if (!$result instanceof Delivery) {
            throw new RuntimeException('Expected an available detailed acquisition.');
        }
        return $result;
    }

    /**
     * Fresh authority with exactly one outbox slot and one tombstone slot,
     * at least two registration slots and >= 3 attempts.
     * @param callable(): StoreFixture $fresh
     * @return array<string, Closure(): void>
     */
    public static function capacityCases(callable $fresh): array
    {
        return self::bind($fresh, [
            'store: oversized batch cannot stage a prefix' => static function (StoreFixture $f): void {
                $task = new ScheduledTask('large', 'report.run', '', new IntervalSchedule(self::at(), 1), MissedRunPolicy::CatchUp);
                self::check($f->schedules->register(new ScheduleState($task, 0, self::at())), 'Registration failed.');
                $f->setTime(self::at(1));
                $planner = new Planner();
                $plan = $planner->plan(self::state($f, 'large'), self::at(1), 2);
                self::check($f->schedules->commit($plan) === CommitResult::Capacity, 'Oversized batch was accepted.');
                $state = self::state($f, 'large');
                self::check($state->revision === 0 && $state->nextRun == self::at() && $f->outbox->claim(10) === null, 'Rejected batch partially committed.');
                self::check($f->schedules->commit($planner->plan($state, self::at(1), 1)) === CommitResult::Committed, 'Smaller batch did not recover.');
                $d = self::claim($f);
                self::check(self::sameOccurrence($d->occurrence, new Occurrence($task, self::at())) && $f->outbox->acknowledge($d), 'Wrong occurrence after recovery.');
                self::check($f->outbox->claim(10) === null, 'Recovery left additional occurrences.');
            },
            'store: capacity rejection is atomic' => static function (StoreFixture $f): void {
                $s = $f->schedules;
                $first = self::stage($f, 'first');
                $second = self::initial('second');
                self::check($s->register($second), 'Registration failed.');
                $plan = (new Planner())->plan(self::state($f, 'second'), self::at(), 1);
                self::check($s->commit($plan) === CommitResult::Capacity, 'Full outbox accepted another occurrence.');
                self::check(self::state($f, 'second')->revision === 0 && self::state($f, 'second')->nextRun == self::at(), 'Capacity rejection advanced cursor.');
                $a = self::claim($f);
                self::check(self::sameOccurrence($a->occurrence, $first) && $f->outbox->acknowledge($a), 'Rejected commit changed existing work.');
                self::check($s->commit($plan) === CommitResult::Committed, 'Capacity was not recoverable.');
                self::check($s->retire('first') === RetirementResult::Retired && $s->retire('second') === RetirementResult::Capacity, 'Tombstone capacity is not enforced.');
                self::check($s->status('second') === RegistrationStatus::Registered && $s->replace('second', self::initial('third')) === ReplacementResult::Capacity && $s->status('third') === RegistrationStatus::Unknown, 'Rejected replacement changed lifecycle state.');
                $b = self::claim($f);
                self::check(self::sameOccurrence($b->occurrence, new Occurrence($second->task, self::at())) && $f->outbox->acknowledge($b), 'Lifecycle rejection changed staged work.');
            },
        ]);
    }

    /**
     * Fresh isolated authority per case, with conditional pause support, room
     * for two registrations, two outbox entries and one retirement. The factory
     * must also be able to create a second independent authority in the same case.
     * @param callable(): StoreFixture $fresh
     * @return array<string, Closure(): void>
     */
    public static function conditionalPauseCases(callable $fresh): array
    {
        return self::bind($fresh, [
            'store: conditional pause fences stale plans and preserves staged work' => static function (StoreFixture $f): void {
                $s = $f->schedules;
                if (!$s instanceof ConditionalPauseStoreInterface) {
                    throw new RuntimeException('Missing conditional pause capability.');
                }
                $task = new ScheduledTask('conditional', 'report.run', "\0\xffpause", new IntervalSchedule(self::at(), 1), MissedRunPolicy::CatchUp);
                self::check($s->register(new ScheduleState($task, 0, self::at())), 'Registration failed.');
                $planner = new Planner();
                self::check($s->commit($planner->plan(self::state($f, $task->id), self::at(), 1)) === CommitResult::Committed, 'Initial staging failed.');
                $f->setTime(self::at(1));
                $snapshot = self::state($f, $task->id);
                $oldPlan = $planner->plan($snapshot, self::at(1), 1);
                self::check($s->pauseIfCurrent($snapshot), 'Current snapshot was not paused.');
                $paused = self::state($f, $task->id);
                self::check(self::sameState($paused, new ScheduleState($task, 2, self::at(1), true)), 'Conditional pause changed the cursor or definition.');
                self::check($s->due(self::at(1), 1) === [], 'Conditional pause left work due.');
                self::check($s->commit($oldPlan) === CommitResult::Conflict, 'Pre-pause plan was accepted.');
                self::check(!$s->pauseIfCurrent($snapshot), 'Stale snapshot was paused.');
                self::check(!$s->pauseIfCurrent($paused), 'Already paused snapshot was accepted.');
                self::check(self::sameState(self::state($f, $task->id), $paused), 'Rejected pause changed state.');
                self::check($s->setPaused($task->id, false), 'Resume failed.');
                $resumed = self::state($f, $task->id);
                self::check(self::sameState($resumed, new ScheduleState($task, 3, self::at(1))), 'Resume changed the definition or cursor.');
                self::check(!$s->pauseIfCurrent($snapshot), 'Pre-pause snapshot was accepted after resume.');
                self::check(!$s->pauseIfCurrent($paused), 'Paused snapshot was accepted after resume.');
                self::check(self::sameState(self::state($f, $task->id), $resumed), 'Rejected stale pause changed the resumed snapshot.');
                self::check($s->commit($oldPlan) === CommitResult::Conflict, 'Pre-pause plan was accepted after resume.');
                self::check($s->commit($planner->plan($resumed, self::at(1), 1)) === CommitResult::Committed, 'Resumed planning failed.');
                $expected = [];
                foreach ([self::at(), self::at(1)] as $time) {
                    $run = new Occurrence($task, $time);
                    $expected[$run->id] = $run;
                }
                for ($i = 0; $i < 2; ++$i) {
                    $delivery = self::claim($f);
                    $run = $expected[$delivery->occurrence->id] ?? null;
                    self::check($run !== null && self::sameOccurrence($delivery->occurrence, $run), 'Conditional pause changed staged work.');
                    unset($expected[$delivery->occurrence->id]);
                    self::check($f->outbox->acknowledge($delivery), 'Acknowledgement failed.');
                }
                self::check($expected === [] && $f->outbox->claim(10) === null, 'Conditional pause lost or invented staged work.');
            },
            'store: conditional pause rejects foreign retired and exhausted snapshots' => static function (StoreFixture $f) use ($fresh): void {
                $s = $f->schedules;
                if (!$s instanceof ConditionalPauseStoreInterface) {
                    throw new RuntimeException('Missing conditional pause capability.');
                }
                $other = $fresh();
                $other->setTime(self::at());
                $initial = self::initial('foreign');
                self::check($s->register($initial) && $other->schedules->register($initial), 'Registration failed.');
                $own = self::state($f, 'foreign');
                $foreign = self::state($other, 'foreign');
                self::check(!$s->pauseIfCurrent($foreign), 'Foreign snapshot was accepted.');
                self::check(self::sameState(self::state($f, 'foreign'), $own), 'Rejected foreign pause changed state.');
                self::check(self::sameState(self::state($other, 'foreign'), $foreign), 'Foreign authority changed.');
                self::check($other->schedules->register(self::initial('missing')), 'Registration failed.');
                self::check(!$s->pauseIfCurrent(self::state($other, 'missing')), 'Missing snapshot was accepted.');
                self::check($s->status('missing') === RegistrationStatus::Unknown, 'Rejected pause reserved a missing ID.');
                $plan = (new Planner())->plan($own, self::at(), 1);
                self::check($s->commit($plan) === CommitResult::Committed, 'Initial staging failed.');
                $exhausted = self::state($f, 'foreign');
                self::check(!$s->pauseIfCurrent($exhausted), 'Exhausted snapshot was accepted.');
                self::check(self::sameState(self::state($f, 'foreign'), new ScheduleState($initial->task, 1, null)), 'Rejected exhausted pause changed state.');
                self::check($s->retire('foreign') === RetirementResult::Retired, 'Retirement failed.');
                self::check(!$s->pauseIfCurrent($own), 'Retired snapshot was accepted.');
                self::check($s->status('foreign') === RegistrationStatus::Retired && $s->state('foreign') === null, 'Rejected pause revived a retired generation.');
                $delivery = self::claim($f);
                self::check(self::sameOccurrence($delivery->occurrence, new Occurrence($initial->task, self::at())), 'Rejected pause changed staged work.');
                self::check($f->outbox->acknowledge($delivery) && $f->outbox->claim(10) === null, 'Rejected pause left extra staged work.');
            },
        ]);
    }

    /**
     * Optional built-in calendar codec profile: at least one registration, six
     * outbox slots and six runs per plan. Supports cron, bounded, excluded,
     * composite and date-list schedules with their declared offset policies.
     *
     * @param callable(): StoreFixture $fresh
     * @return array<string, Closure(): void>
     */
    public static function calendarCases(callable $fresh): array
    {
        return self::bind($fresh, [
            'store: complex calendar definition and DST policies survive storage' => static function (StoreFixture $f): void {
                $s = $f->schedules;
                $date = static fn (string $iso): DateTimeImmutable => new DateTimeImmutable($iso);
                $cron = new CronSchedule('30 2 * * *', new DateTimeZone('Europe/Stockholm'), CronGapPolicy::AtTransition, CronFoldPolicy::Later);
                $spring = new BoundedSchedule($cron, $date('2026-03-28T00:00:00Z'), $date('2026-03-30T23:59:59Z'));
                $autumn = new BoundedSchedule($cron, $date('2026-10-24T00:00:00Z'), $date('2026-10-26T23:59:59Z'));
                // Duplicate an ordinary occurrence, not a DST transition: neither
                // offset policy may be masked by an explicit manual date.
                $extra = new DateListSchedule($date('2026-03-28T01:30:00Z'), $date('2026-03-29T04:00:00Z'), $date('2026-10-25T02:00:00Z'));
                $schedule = new ExcludedSchedule(
                    new CompositeSchedule($spring, $autumn, $extra),
                    ExclusionWindow::instant($date('2026-03-30T00:30:00Z')),
                    ExclusionWindow::instant($date('2026-10-24T00:30:00Z')),
                );
                // Literal UTC oracle: spring gap maps to 01:00Z; the later
                // autumn fold is 01:30Z. Bounds, exclusions and duplicate
                // manual occurrences must survive persistence independently.
                $runs = array_map($date, [
                    '2026-03-28T01:30:00Z',
                    '2026-03-29T01:00:00Z',
                    '2026-03-29T04:00:00Z',
                    '2026-10-25T01:30:00Z',
                    '2026-10-25T02:00:00Z',
                    '2026-10-26T01:30:00Z',
                ]);
                $task = new ScheduledTask('calendar:v1', 'calendar.run', "\0\xffcalendar", $schedule, MissedRunPolicy::CatchUp);
                $initial = new ScheduleState($task, 0, $runs[0]);
                self::check($s->register($initial), 'Calendar registration failed.');
                $stored = self::state($f, $task->id);
                self::check(self::sameState($stored, $initial) && self::sameCalendar($stored->task->schedule, $runs), 'Calendar registration changed definition.');
                $observed = $runs[5];
                $f->setTime($observed);
                $due = $s->due($observed, 1);
                self::check(count($due) === 1 && self::sameState($due[0], $initial) && self::sameCalendar($due[0]->task->schedule, $runs), 'Calendar due snapshot changed definition.');
                self::check($s->setPaused($task->id, true), 'Calendar pause failed.');
                $paused = self::state($f, $task->id);
                self::check(self::sameState($paused, new ScheduleState($task, 1, $runs[0], true)) && self::sameCalendar($paused->task->schedule, $runs), 'Calendar pause changed definition.');
                self::check($s->setPaused($task->id, false), 'Calendar resume failed.');
                $resumed = self::state($f, $task->id);
                self::check(self::sameState($resumed, new ScheduleState($task, 2, $runs[0])) && self::sameCalendar($resumed->task->schedule, $runs), 'Calendar resume changed definition.');
                self::check($s->commit((new Planner())->plan($resumed, $observed, 6)) === CommitResult::Committed, 'Calendar staging failed.');
                $exhausted = self::state($f, $task->id);
                self::check(self::sameState($exhausted, new ScheduleState($task, 3, null)) && self::sameCalendar($exhausted->task->schedule, $runs), 'Calendar advancement changed definition.');
                $remaining = [];
                foreach ($runs as $instant) {
                    $occurrence = new Occurrence($task, $instant);
                    $remaining[$occurrence->id] = $occurrence;
                }
                for ($i = 0; $i < 6; ++$i) {
                    $delivery = self::claim($f);
                    $expected = $remaining[$delivery->occurrence->id] ?? null;
                    self::check($expected !== null && self::sameOccurrence($delivery->occurrence, $expected), 'Calendar staging changed occurrence identity or content.');
                    unset($remaining[$delivery->occurrence->id]);
                    self::check($f->outbox->acknowledge($delivery), 'Calendar acknowledgement failed.');
                }
                self::check($remaining === [] && $f->outbox->claim(10) === null, 'Calendar staging lost or invented work.');
            },
        ]);
    }

    /** @param non-empty-list<DateTimeImmutable> $runs */
    private static function sameCalendar(ScheduleInterface $schedule, array $runs): bool
    {
        $before = $runs[0]->modify('-1 microsecond');
        $cursor = $before;
        foreach ($runs as $run) {
            if ($schedule->nextRunAfter($cursor) != $run || $schedule->previousRunAtOrBefore($run) != $run) {
                return false;
            }
            $cursor = $run;
        }
        if ($schedule->nextRunAfter($cursor) !== null || $schedule->previousRunAtOrBefore($before) !== null) {
            return false;
        }
        for ($i = count($runs) - 1; $i > 0; --$i) {
            if ($schedule->previousRunAtOrBefore($runs[$i]->modify('-1 microsecond')) != $runs[$i - 1]) {
                return false;
            }
        }
        return true;
    }

    /** @param callable(): StoreFixture $fresh
     * @param array<string, Closure(StoreFixture): void> $cases
     * @return array<string, Closure(): void>
     */
    private static function bind(callable $fresh, array $cases): array
    {
        $bound = [];
        foreach ($cases as $name => $case) {
            $bound[$name] = static function () use ($fresh, $case): void {
                $fixture = $fresh();
                $fixture->setTime(self::at());
                $case($fixture);
            };
        }
        return $bound;
    }

    private static function at(int $seconds = 0, int $micros = 0): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', self::BASE + $seconds, $micros));
        if ($date === false) {
            throw new RuntimeException('Invalid fixture instant.');
        }
        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    private static function initial(string $id, int $offset = 0): ScheduleState
    {
        $date = self::at($offset);
        return new ScheduleState(new ScheduledTask($id, 'report.run', "\0\xffpayload", new OnceSchedule($date)), 0, $date);
    }

    private static function state(StoreFixture $f, string $id): ScheduleState
    {
        return $f->schedules->state($id) ?? throw new RuntimeException('Missing schedule snapshot.');
    }

    private static function stage(StoreFixture $f, string $id): Occurrence
    {
        $initial = self::initial($id);
        self::check($f->schedules->register($initial), 'Registration failed.');
        $plan = (new Planner())->plan(self::state($f, $id), self::at(), 1);
        self::check($f->schedules->commit($plan) === CommitResult::Committed, 'Staging failed.');
        return new Occurrence($initial->task, self::at());
    }

    /** Compare stored values and sampled recurrence behavior, not PHP object identity. */
    private static function sameState(ScheduleState $actual, ScheduleState $expected): bool
    {
        $a = $actual->task;
        $e = $expected->task;
        if ([$a->id, $a->handler, $a->payload, $a->missedRunPolicy, $a->graceSeconds, $actual->revision, $actual->paused, $actual->nextRun?->format('U.u e')]
            !== [$e->id, $e->handler, $e->payload, $e->missedRunPolicy, $e->graceSeconds, $expected->revision, $expected->paused, $expected->nextRun?->format('U.u e')]) {
            return false;
        }
        foreach ([self::at(), self::at(9), self::at(10), self::at(16), self::at(19), self::at(24)] as $query) {
            if ($a->schedule->nextRunAfter($query)?->format('U.u') !== $e->schedule->nextRunAfter($query)?->format('U.u')
                || $a->schedule->previousRunAtOrBefore($query)?->format('U.u') !== $e->schedule->previousRunAtOrBefore($query)?->format('U.u')) {
                return false;
            }
        }
        return true;
    }

    /** Compare transport values, not PHP object identity; binary payloads are exact. */
    private static function sameOccurrence(Occurrence $actual, Occurrence $expected): bool
    {
        return [$actual->id, $actual->taskId, $actual->handler, $actual->payload, $actual->scheduledAt->format('U.u e')]
            === [$expected->id, $expected->taskId, $expected->handler, $expected->payload, $expected->scheduledAt->format('U.u e')];
    }

    private static function claim(StoreFixture $f, int $seconds = 10): Delivery
    {
        return $f->outbox->claim($seconds) ?? throw new RuntimeException('Expected an available occurrence.');
    }

    /** @param list<Delivery> $stale */
    private static function rejectAcquisitions(StoreFixture $f, array $stale): void
    {
        foreach ($stale as $delivery) {
            self::check($f->outbox->renew($delivery, 5) === null, 'Earlier acquisition could renew.');
            self::check(!$f->outbox->release($delivery), 'Earlier acquisition could release.');
            self::check(!$f->outbox->acknowledge($delivery), 'Earlier acquisition could acknowledge.');
        }
    }

    /** @param callable(): mixed $operation */
    private static function reject(callable $operation): void
    {
        try {
            $operation();
        } catch (\InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Invalid argument was accepted.');
    }

    private static function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}
