# Componenta Scheduler

Independent PHP scheduling core with explicit time semantics, bounded catch-up,
atomic occurrence staging and recoverable publication. The runtime depends only
on PSR-20, not on a framework, queue, database or process supervisor.

**Development preview:** the included `MemoryStore` is process-local. Durable
scheduling and cross-process coordination require a transactional store adapter.
Do not use a new in-memory store on each invocation of system cron if schedule
progress must survive restarts.

## Requirements

PHP 8.4+ (64-bit), `psr/clock:^1.0`. No PHP extension beyond those supplied by
standard PHP builds. PHP's timezone database determines calendar behavior.

## Example

```php
use Componenta\Scheduler\CallbackDispatcher;
use Componenta\Scheduler\CronSchedule;
use Componenta\Scheduler\MemoryStore;
use Componenta\Scheduler\MissedRunPolicy;
use Componenta\Scheduler\Occurrence;
use Componenta\Scheduler\OutboxPublisher;
use Componenta\Scheduler\PublishResult;
use Componenta\Scheduler\ScheduledTask;
use Componenta\Scheduler\Scheduler;
use Psr\Clock\ClockInterface;

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
};

$store = new MemoryStore($clock);
$scheduler = new Scheduler($store, $clock);

$registeredAt = $clock->now();
$startAt = $registeredAt->setTimestamp($registeredAt->getTimestamp());
$scheduler->register(new ScheduledTask(
    id: 'daily-report:v1',
    handler: 'report.generate',
    payload: '{"format":"csv"}',
    schedule: CronSchedule::daily(2, 30, new DateTimeZone('Europe/Stockholm')),
    missedRunPolicy: MissedRunPolicy::Latest,
), $startAt);

// A daemon or an external trigger calls tick repeatedly with the SAME store.
$report = $scheduler->tick(limit: 100, maxRunsPerTask: 20);

$dispatcher = new CallbackDispatcher(static function (Occurrence $run): void {
    // Resolve the application-owned handler alias and pass $run->id as the
    // idempotency key. Return only after confirmed downstream acceptance.
    echo $run->handler, ' ', $run->scheduledAt->format(DATE_ATOM), PHP_EOL;
});
$publisher = new OutboxPublisher($store, $dispatcher, leaseSeconds: 60);
for ($i = 0; $i < 100; ++$i) {
    $result = $publisher->publishOne();
    if ($result === PublishResult::Idle) {
        break;
    }
    if ($result === PublishResult::LeaseLost) {
        // Acceptance succeeded but acknowledgement did not. Monitor/reconcile.
        break;
    }
}
```

The demonstration callback prints a value; it is not a durable queue or an
idempotent business handler. The store is intentionally kept alive across ticks.

MemoryStore protects compound state/index operations from reentry through
PHP's automatic cycle collection and lazy class autoloading. The previous
GC setting is restored even on exceptions. Injected clocks run outside
the protected region; retired/replaced schedules are released only after
the transition completes. This is synchronous process-local isolation,
not a cross-process lock. Do not call a live store from asynchronous signal
handlers; keep batches proportionate to memory.

## Schedules

| Type | Meaning |
| --- | --- |
| `OnceSchedule($at)` | One absolute instant. |
| `IntervalSchedule($anchor, $seconds)` | Fixed elapsed seconds from an anchor; no drift or calendar interpretation. |
| `CronSchedule($expression, $timezone)` | Five-field calendar cron with explicit timezone. |
| `CronSchedule::daily/weekly/monthly(...)` | Convenience constructors over the same calendar rules. |
| `CompositeSchedule($first, ...$others)` | Union of one or more members; equal instants produce a single run. |
| `DateListSchedule(...$instants)` | Finite set of explicit instants; sorts, deduplicates, and allows an empty set. |
| `BoundedSchedule($schedule, $from, $until)` | Intersects any schedule with an inclusive absolute-time interval; either bound may be null. |
| `ExcludedSchedule($schedule, ...$windows)` | Subtracts closed absolute-time exclusion windows without changing recurrence phase. |
| `SearchLimitedSchedule($schedule, $limits)` | Selects query-local composition resource limits without changing the occurrence set. |

`ScheduleInterface::nextRunAfter()` is exclusive; `previousRunAtOrBefore()`
is inclusive. The latter is necessary for efficiently coalescing a long backlog.
Both are deterministic, side-effect-free and return the nearest occurrence or
`null` on exhaustion of the supported domain. Collaborator failures and explicit
search limits throw. Built-ins return native immutable UTC datetimes with
whole-second precision. Queries may include fractional seconds. Registration and
occurrence instants must be whole seconds. The supported UTC epoch is
1970-01-01 through 9999-12-31 inclusive. `tick()` samples a PSR-20 clock once.

Nested compositions of `CompositeSchedule`, `BoundedSchedule` and
`ExcludedSchedule` are evaluated iteratively. Within one lookup, each
distinct (object, effective query second) pair is evaluated at most once,
including exhausted results. The direction is fixed by the lookup. Other
schedule implementations are opaque leaves. No results persist across calls,
and the public composition properties preserve the original structure.

By default a composition lookup accepts at most 65,536 node requests
(including the root and memo hits) and 8,192 active built-in composition
levels. Use an explicit policy wrapper to increase, decrease or disable
either limit:

```php
$schedule = new SearchLimitedSchedule(
    $schedule,
    new SearchLimits(maxRequests: 250_000, maxDepth: 20_000),
);
// Trusted finite input only:
$schedule = new SearchLimitedSchedule($originalSchedule, SearchLimits::unlimited());
```

The root policy wrapper selects the initial limits. Nested policy wrappers
can only tighten the entire lookup's limits, including work already performed;
they never reset counters. A policy wrapper counts as a node request but does
not add an active composition frame. Exceeding a limit throws
`SearchLimitException`, not an exhausted result. These are traversal budgets,
not elapsed-time, memory-byte or custom leaf execution limits. They do not
override the independent cron horizon or constrain arbitrary opaque schedules.

Explicit date lists normalize all values to exact UTC seconds at construction.
The readonly `instants` property is sorted and deduplicated; materialized
input has no fixed count limit. Next/previous queries use binary search. Empty
lists are valid and always exhausted. Bounded schedules normalize exact bounds,
reject reversed intervals, include both endpoints only if the wrapped schedule
has an occurrence there, and retain the original recurrence phase. A null
bound means no additional restriction within the supported epoch. Queries in
provably empty directions do not call the wrapped schedule; other collaborator
errors (including search limits) propagate. Bounds are absolute instants, not
local calendar dates, and do not collapse distinct DST-fold occurrences.

`ExcludedSchedule` accepts materialized `ExclusionWindow` values without a
fixed count limit. `ExcludedSchedule::fromIterable($schedule, $windows,
maxInputs: 10000)` bounds collection of lazy input before normalization;
pass a different positive limit or null explicitly. Each window
has inclusive exact UTC-second endpoints; `ExclusionWindow::instant($at)`
excludes a single instant. Empty input preserves the wrapped schedule. The
readonly `windows` list is sorted, merged (including adjacent intervals) and
canonical. A lookup jumps over whole excluded intervals instead of enumerating
all their occurrences. Exclusions are absolute, so either occurrence of a
repeated local time can be excluded separately. For local-date holidays, choose
and convert the intended local boundaries explicitly. The decorator changes the
occurrence set before missed-run policies apply; it does not cancel already
staged occurrences or alter the phase of a recurring schedule.

```php
use Componenta\Scheduler\ExcludedSchedule;
use Componenta\Scheduler\ExclusionWindow;

$schedule = new ExcludedSchedule(
    $schedule,
    ExclusionWindow::instant(new DateTimeImmutable('2026-12-25T01:30:00Z')),
    new ExclusionWindow(
        new DateTimeImmutable('2026-12-31T22:00:00Z'),
        new DateTimeImmutable('2027-01-01T04:59:59Z'),
    ),
);
```

Cron supports numbers, named months/weekdays, comma-separated lists, ascending
ranges, `*`, `*/step`, range steps and the documented standard calendar macros
(`@hourly`, `@daily`, `@midnight`, `@weekly`, `@monthly`, `@yearly`, `@annually`).
Sunday is 0 or 7. Both day predicates must match if either day field contains
`*`; if neither contains `*`, the two day predicates are ORed. Other fields
always intersect. By default missing local times are skipped and repeated local
times yield both distinct UTC instants. Monthly day 31 skips shorter months. No shell
commands, seconds field, wrapping ranges, `L`, `W`, `#`, `?`, `@reboot`, or
randomized fields. A step is 1..99 and applies only to `*` or an ascending
range. Expressions are capped at 1024 bytes. Queries default to a horizon of 146,097 elapsed days (one Gregorian
400-year cycle). The constructor and daily/weekly/monthly factories accept
`maxSearchDays: ...` (positive integer, or null to search through the
remaining supported epoch). The inclusive search boundary is measured from
the first candidate UTC second and clipped to the supported time range.
The horizon is checked before multiplication to prevent overflow. If the
search cannot prove exhaustion and finds no occurrence,
`SearchLimitException` is thrown instead of falsely returning `null`.

### Calendar offset transitions

Both the constructor and `daily/weekly/monthly` factories accept independent
`gapPolicy: CronGapPolicy` and `foldPolicy: CronFoldPolicy` parameters.

| Policy | Meaning |
| --- | --- |
| `CronGapPolicy::Skip` (default) | Omit nonexistent matching local times. |
| `CronGapPolicy::AtTransition` | Map all matching missing local times in a forward jump to the first instant after the jump. |
| `CronFoldPolicy::Both` (default) | Keep all distinct absolute representations of a matching repeated local time. |
| `CronFoldPolicy::Earlier` | Keep only its earliest absolute representation. |
| `CronFoldPolicy::Later` | Keep only its latest absolute representation. |
| `CronFoldPolicy::Skip` | Omit ambiguous matching local times. |

For example, `CronSchedule::daily(2, 30, new DateTimeZone('Europe/Stockholm'),
gapPolicy: CronGapPolicy::AtTransition, foldPolicy: CronFoldPolicy::Earlier)`
chooses a single occurrence on a spring-forward or fall-back day. Gap mapping
is a set union: multiple missing wall times and a matching ordinary run at the
same transition instant yield one UTC occurrence. It is not a shift of every
missing wall time by the offset difference. Calendar predicates apply to the
original missing wall time. Non-hour and date-line offset changes follow the
same rules, whether or not a transition is labelled DST. Fixed offsets do not
have gaps or folds. Both search directions use the same set of UTC instants.
See [contracts](docs/contracts.md#cron-offset-policies) for bounds.

## Missed runs

For the stored cursor `c` and the sampled observation time `now`, a run is due
when its scheduled instant is `<= now`.

| Policy | Behavior |
| --- | --- |
| `CatchUp` | Stage each due occurrence chronologically, at most `maxRunsPerTask` per tick. |
| `Latest` (default) | Stage only the latest due occurrence; discard earlier unstaged ones. |
| `Skip` | Require `graceSeconds >= 0`; discard runs strictly earlier than `now - graceSeconds`, stage remaining due runs chronologically within the limit. |

`Skip` evaluates the grace window at each tick, not at actual execution time.
A worker's start deadline, business retry policy and application idempotency
belong to the worker/queue boundary. The grace value is not accepted for the
other two policies. A skipped one-shot becomes exhausted. A pause preserves the
cursor and existing outbox items; resume applies the selected missed-run policy.
Pause does not cancel already accepted work.

## State and delivery

`ScheduleStoreInterface` owns registration, pause/resume, ordered due snapshots
and an atomic `commit(SchedulePlan)` operation. `OutboxStoreInterface` owns claim,
acknowledge and delayed release. `MemoryStore` implements both against one state
authority. A persistent implementation must commit schedule progress and outbox
rows in the same transaction. The caller must not substitute a separate cache
write followed by a broker publish.

`Scheduler::tick()` examines at most `limit` due schedules, each at most
once per call, and stages up to `maxRunsPerTask` per schedule. Both call
arguments are positive finite integers (default 100 each). Their policy
ceilings default to 1,000 each. Select matching custom planning ceilings
for the planner and reference store:

```php
$limits = new PlanningLimits(maxSchedulesPerTick: 2_000, maxRunsPerTask: 5_000);
$store = new MemoryStore($clock, planningLimits: $limits);
$scheduler = new Scheduler($store, $clock, new Planner($limits));
$report = $scheduler->tick(limit: 2_000, maxRunsPerTask: 5_000);
```

`PlanningLimits::unlimited()` removes both policy ceilings, not the
requirement to choose positive finite batch sizes. The reference store's
ceilings are independently enforced: an excessive due request throws;
an oversized current plan returns Capacity without mutation.
`outboxCapacity`, `scheduleCapacity`, and `retiredCapacity` remain independent
positive count limits (10,000 each by default); each accepts null to
disable its count cap. No tombstone eviction or generation reuse is
introduced. Disabling caps requires a trusted workload and external
resource controls.
An optional third tick argument, `maxPlannedRunsPerTick`, bounds aggregate
planning slots across the selected due page. For example,
`$scheduler->tick(limit: 100, maxRunsPerTask: 20, maxPlannedRunsPerTick: 500)`.
The positive budget charges each original plan's run count even if storage
rejects or reduces it, and charges the full requested allowance on a handled
planning failure. Empty plans consume no slots. Once exhausted, remaining
selected snapshots are deferred unchanged; `TickReport::$deferred` counts them.
Null (default) retains the prior behavior. This is not a wall-time, byte,
schedule callback, or storage-transaction budget.

`TickReport` describes confirmed state changes and final per-snapshot outcomes. A competing
commit or full outbox has no effect on that schedule and is counted separately.
A thrown error aborts the remaining tick by default; earlier confirmed commits remain.
A capacity rejection is batch-atomic, so reduce `maxRunsPerTask` when a store's
free capacity cannot fit a batch. Due order is oldest cursor then binary task ID;
there is no global fairness or cross-schedule execution ordering guarantee.

To recover from an oversized batch automatically, opt into `new Scheduler($store,
$clock, capacityRecovery: CapacityRecoveryPolicy::ReduceBatch)` (import
`Componenta\Scheduler\CapacityRecoveryPolicy`). After an explicit `Capacity`
response, Scheduler halves the selected run count, commits an atomic prefix
against the same snapshot, and stops on success, conflict, exception or a
rejected single-run plan. The first omitted occurrence becomes the new cursor;
there is no re-evaluation of schedule callbacks. The default `Block` preserves
existing behavior. This is bounded backpressure recovery, not a fairness or
maximum-throughput guarantee; a completely full outbox still requires draining.

### Planning failure isolation

`Scheduler` accepts a `failurePolicy: PlanningFailurePolicy` option:

| Policy | On an exception from the planner |
| --- | --- |
| `FailFast` (default) | Rethrow unchanged and stop the tick. |
| `Continue` | Report the failure, leave the schedule unchanged and process remaining selected snapshots. |
| `PauseFailed` | Conditionally pause the exact failing snapshot, report the outcome and process remaining selected snapshots. |

`PauseFailed` requires a store implementing `ConditionalPauseStoreInterface`.
The pause is an atomic compare-and-set, not an unconditional pause by task ID.
A concurrent revision change, retirement or replacement cannot pause a newer
snapshot. A successful pause preserves the cursor and already staged work.
Use the normal resume/replace lifecycle to recover. `Continue` only isolates
the selected batch; permanently failing oldest schedules can still occupy
the whole due limit on subsequent ticks.

`TickReport::$planningFailures` is a list of failures with the task ID,
observed revision, original throwable and nullable `pauseApplied` (null:
not attempted; false: stale/conflict; true: applied). `planningFailed`
counts these failures separately from commit conflicts and capacity blocks.
The report is for trusted operational code; do not expose raw exception
objects or traces to untrusted clients. Errors from the clock, due validation
or commit remain fail-fast under every policy. A failed/uncertain conditional
pause aborts with `PlanningRecoveryException`, preserving both throwables.

### Registration lifecycle

Each registration has an application-chosen ID unique across all schedulers
publishing to the same idempotency domain. A registration ID is a generation,
not a reusable name. Duplicate registration (including retired IDs) returns
false without changes; it is not an upsert.

- `status($id)` distinguishes `Unknown`, `Registered` (active, paused or
  exhausted) and `Retired`; `state($id)` on the store returns a snapshot only
  for registered generations.
- `retire($id)` permanently removes a registered generation from planning,
  frees its registration slot and retains a tombstone. Repeating retirement
  returns `AlreadyRetired`; an unknown ID returns `Missing` and is not reserved.
- `replace($oldId, $replacement, $startAt)` atomically retires the old generation
  and registers a new, unused generation at revision zero. The new start and
  policy are independent; the replacement is not paused. Reusing the same ID
  is invalid. The same successor ID on a retry returns `AlreadyReplaced` even
  if the successor was subsequently retired. This confirms the historical
  transition, not equality of task contents or current activity.
- `Capacity` means the tombstone budget cannot accommodate the transition;
  the source and target remain unchanged. `DuplicateId` on replacement means
  the target is registered or retired. `Missing`/`Retired` refer to the source.

The reference store retains tombstones for its lifetime (10,000 by default,
configurable with `retiredCapacity`, null means no count cap), separately
from the registration capacity.
Tombstones contain only the ID and optional successor ID, not task payloads or
schedules. There is intentionally no unsafe tombstone eviction or ID reuse.
Replacement works at full registration capacity because the registered count
is unchanged. Failed cursor computation has no lifecycle effects from the core.

Retirement and replacement invalidate stale plans but do not recall previously
staged or published occurrences. Old and new generations have distinct run IDs,
including at the same instant; choose the replacement start time accordingly.
Cancellation of accepted work and mutual exclusion across generations must be
implemented at the actual execution boundary. See [the lifecycle contract](docs/contracts.md#retirement-and-replacement).

`Occurrence` snapshots handler alias, opaque payload, scheduled instant and a
stable SHA-256 ID derived from the versioned task ID and scheduled UTC second.
It contains no arbitrary PHP executable or class name resolution. Use a trusted
handler registry in an adapter. Payload defaults to a 1 MiB byte limit per
registration; set `ScheduledTask(..., maxPayloadBytes: ...)` explicitly to
increase or reduce it (zero allows only empty payload, null removes the cap).
The limit is an input policy, not occurrence metadata. Durable transports
must accept the chosen size or reject it explicitly.

A claim uses an opaque token and a store-authoritative microsecond deadline.
Acknowledgement and release require that the token still owns an unexpired
claim. At the exact expiry instant it is stale. An expired or explicitly released
item can be claimed again under a fresh token with the same occurrence ID.
`Delivery::$attempt` counts acquisitions, starting at one, including claims lost
to crashes. Release preserves the counter. `renew($delivery, $leaseSeconds)`
extends the live lease to the greater of its current deadline and store time
plus the requested duration, returning a fresh immutable snapshot or null for
stale ownership. It neither increments attempts nor rotates the acquisition
token; old snapshots of that acquisition remain valid until release,
acknowledgement or expiry. The actual deadline is store-owned, not the snapshot
property. Renewal is cooperative: callers using the store directly can renew;
`OutboxPublisher::publishOne()` does not automatically renew while a dispatcher
is running.
`OutboxPublisher::publishOne()` returns `Idle`, `Published` or `LeaseLost`.
By default a dispatcher exception propagates unchanged and the claim expires
for redelivery. A store exception can mean an unknown settlement. `Published`
means acceptance AND acknowledgement, not completion of a business operation.

### Delivery duration limits

`DeliveryLimits` configures lease and deferred-release duration ceilings
independently. Both default to 604,800 seconds (seven days). Configure
matching policies for the publisher, retry strategy and adapter:

```php
$limits = new DeliveryLimits(maxLeaseSeconds: 864_000, maxDelaySeconds: 1_209_600);
$store = new MemoryStore($clock, deliveryLimits: $limits);
$publisher = new OutboxPublisher(
    $store,
    $dispatcher,
    leaseSeconds: 864_000,
    retryPolicy: new FixedPublicationRetryPolicy(700_000, $limits),
    deliveryLimits: $limits,
);
```

`DeliveryLimits::unlimited()` disables policy ceilings, never the epoch
or integer representation checks. Leases remain positive; delays remain
nonnegative. A duration whose deadline would exceed the supported epoch
is rejected before changing the occurrence. Adapter-specific constraints
may be stricter than the publisher policy.

### Deferred publication retry

To explicitly release a failed publication for another attempt after a delay:

```php
$publisher = new OutboxPublisher(
    store: $store,
    dispatcher: $dispatcher,
    leaseSeconds: 60,
    retryPolicy: new FixedPublicationRetryPolicy(5),
);
```

Implement `PublicationRetryPolicyInterface::delayAfterFailure()` to classify
errors and choose a delay within the configured policy (0..604800 seconds
by default), or return null to leave the
current claim until expiry. The policy receives the immutable occurrence,
acquisition attempt and original throwable, but no lease token. The delay is
measured from the store's release time; no sleeping or inline retry occurs.
A stale release never affects a newer claim. The original dispatcher exception
is still thrown, including when the release succeeds. If the policy or release
throws, `PublicationRecoveryException` preserves both original throwable
instances in `dispatchFailure` and `recoveryFailure`. Claim and acknowledgement
errors are not passed to the policy; no alternate settlement is attempted.
A policy returning null does not disable redelivery. Use a bounded delivery
profile and operator recovery to limit the number of acquisitions.

### Bounded delivery and recovery

By default, the store does not limit publication attempts. Configure
`new MemoryStore($clock, maxDeliveryAttempts: 5)` to allow at most five
acquisitions per delivery cycle, counting expired and explicitly released
claims. At the final acquisition the holder can still renew and acknowledge.
If it expires or is released, a poll that encounters it while eligible
quarantines it instead of acquiring it again. A delayed release must first
become eligible. The same poll can acquire another item.

For a large exhausted backlog, optionally set `maxQuarantinesPerClaim: 256`
on MemoryStore. The positive integer limits newly quarantined records per
poll; null (default) imposes no such ceiling. After reaching the limit, an
immediately following fresh item can still be acquired, but encountering
another exhausted item ends the poll without an acquisition. Keep polling:
`claim() === null` and publisher `Idle` do not prove the eligible backlog
is empty. Use `OutboxPublisher::pollOne()` when a polling loop needs to
observe maintenance-only progress. It returns `PublishPollResult::MaintenancePerformed`
when storage made progress but no occurrence was acquired; poll again within
your loop's budget. `Idle` means no eligible work at that observation, not
an empty queue. Legacy stores return `IndeterminateIdle` on a null claim.
`Published` and `LeaseLost` keep their existing meaning. The optional
`PollingOutboxStoreInterface::poll()` provides the corresponding storage
capability, implemented by MemoryStore. The original `claim()` and
`publishOne()` APIs keep their nullable/legacy result semantics.

This option limits quarantine preparation, not total readiness
promotion, process memory, or elapsed time. It does not change delivery
attempt limits, the shared capacity or the rotation order.

For mass expiry of leases or deferred releases, MemoryStore also accepts
`maxPromotionsPerClaim: 256`. This independent positive limit bounds moves
from the waiting index to the ready index during one poll; null (default)
preserves eager promotion. With a finite budget, an augmented ordered waiting
index finds the earliest eligible rotation orders without scanning the entire
expired backlog. The poll promotes at most that budget, then processes only
the provably ordered ready prefix before the first unpromoted eligible entry.
A nonempty eligible set always exposes at least one entry; new expiries do
not impose a global promotion barrier. Claim may still return null after
quarantining an exhausted prefix while other eligible work remains.
The bounded mode adds index maintenance cost to acquisition/update operations.
Together the two budgets bound their respective work, not total time or bytes.

`FailedOutboxStoreInterface` exposes `failure($occurrenceId)` and bounded,
binary-ID-ordered `failures(afterId: ..., limit: ...)` pages. A `FailedOccurrence`
retains the original occurrence, a distinct failure ID, acquisition count and
store-authoritative failure timestamp. It records an exhausted publication
budget, **not** confirmed business failure or even confirmed non-delivery.
There are no stored exception messages, traces or arbitrary diagnostics.

- `redrive($failure)` atomically restores eligible work with the same occurrence
  ID and payload, resets the acquisition count and clears the previous lease.
- `discard($failure)` deliberately deletes that failed generation. Both methods
  return false for missing or stale failure snapshots, including after redrive
  followed by a newer failure. Do not retry an uncertain settlement with a
  different failure identity. Inspect current state and reconcile first.
- Pending and failed work share the configured `outboxCapacity`. Quarantine and
  redrive do not free capacity; successful acknowledgement or explicit discard
  do. Monitor both `pendingCount` and `failedCount`; a full store applies
  backpressure rather than silently deleting work.

`$store->diagnostics` provides an immutable, advisory MemoryStore snapshot of
configured capacities, registered/retired/pending/failed counts, free slots and
store planning limits. Unlimited capacities are represented by null free-slot
counts. It also exposes the last valid lease clock sample, the effective
high-water instant, and their lag in exact microseconds. A positive lag signals
that the sampled clock is behind its previously observed maximum. All clock
fields are null before the first valid lease observation. Reading diagnostics
never calls the injected clock, promotes entries, reserves capacity or changes
ownership. Do not reset the high-water mark to recover from a clock anomaly:
that could restore expired authority. Diagnose and correct the clock source;
monitor until it catches up or follow an application-owned recovery procedure.
A diagnostic snapshot alone cannot detect an isolated forward jump or guarantee
that a later operation will fit.

The bound applies per delivery cycle; an explicit redrive starts a new one.
A limited store requires continued polling and operator recovery of exhausted
work. With `maxDeliveryAttempts: null`, the default behavior is unchanged.

**Delivery is at-least-once under durable storage and continued polling (with
recovery of exhausted work if bounded), not exactly-once execution.** A crash or expired lease after successful acceptance
can cause repeat publication. Consumers must deduplicate by occurrence ID (for
example with Componenta Idempotency), and define their own retry/dead-letter
policy. The memory reference does not survive process loss. It clamps observed
lease time against clock rollback; if wall time goes backwards, expiration can
be delayed until it catches up. The store rotates acquired items so a failing
item cannot monopolize a finite eligible set.

`NonOverlappingDispatcher` is an optional **local synchronous** decorator. It
rejects concurrent or reentrant calls for the same task through that instance,
releases its guard on exceptions and does not guarantee exclusion across hosts,
queue workers or different generations. Like `MemoryStore`, it is a live
process-local authority: cloning and serialization/hydration are rejected.
Create another instance for a separate guard. The actual execution adapter must own
cross-process overlap, fencing, lease renewal and start deadlines; publishing
under a lease cannot guarantee that a remote worker has finished. The core
never attempts to interrupt arbitrary PHP code.

## MemoryStore performance

The reference adapter indexes active, non-exhausted schedule cursors. Small
due queries traverse a bounded heap frontier, while larger requested fractions
use native sorting; empty due queries do not scan registrations. The index is
updated together with each state transition and does not change ordering,
snapshot identity or the semantics of rejected plans. It costs additional
memory and registration/update work; measure the actual workload. Outbox claims
use separate indexes for waiting deadlines and ready rotation order. Empty
polls do not scan all busy entries; after promotion, eligible entries retain
insertion/rotation order, not deadline order. Renewal, release, quarantine and
redrive maintain the indexes. Mass expiry may promote many entries in one poll;
the index increases retained memory and may slow small uncontended workloads.

The standalone benchmark runs each profile in a separate process:

```sh
php -d opcache.enable_cli=0 benchmarks/MemoryStore.php due-empty 10000
php -d opcache.enable_cli=0 benchmarks/MemoryStore.php due-first 10000
php -d opcache.enable_cli=0 benchmarks/MemoryStore.php due-batch 10000
php -d opcache.enable_cli=0 benchmarks/MemoryStore.php busy-poll 10000
php -d opcache.enable_cli=0 benchmarks/MemoryStore.php sparse-claim 10000
php -d opcache.enable_cli=0 benchmarks/MemoryStore.php expire-drain 10000
```

See [the measurements](docs/performance.md) for before/after profiles and their
limitations. No timing threshold is used as a correctness test.

For repeated isolated measurements using PHPBench (development dependency):

```sh
composer bench
composer bench:smoke
```

The full run measures schedules, planning and indexed storage operations at
1,000 and 10,000 entries. The smoke run uses one revolution/iteration per
subject variant, without timing assertions. Destructive drain subjects require
a fresh fixture per revolution: do not override their revolution count above one.

## Adapter conformance

The optional `Componenta\Scheduler\Testing` namespace exposes portable,
runner-independent store acceptance cases for core, bounded delivery and
capacity profiles. See [adapter testing](docs/adapter-testing.md) for fixture
requirements and additional real-storage verification.

## Verification

```sh
php tests/run.php          # standalone, including independent reference models
composer install
composer test             # PHPUnit runs the same cases using real PSR-20
composer analyse          # PHPStan max
composer check
composer coverage        # requires PCOV or Xdebug
composer mutate          # Infection, requires a coverage driver
```

`composer coverage` checks all executable lines in `src`, including uncovered
files and the portable conformance helpers, with a minimum of 95%. It emits
Clover and HTML reports; `composer coverage:check` evaluates the existing
report without rounding the comparison. Linux/PHP 8.4 CI runs the gate and
retains reports even on a failed threshold. This is line coverage, not branch
or path coverage.

`composer mutate` uses Infection's default mutation profile across all of
`src`, including uncovered code, with minimum overall and covered-code MSI of
90%. Timeouts count as escaped. Full mutation testing is dispatched manually
(or when the mutation workflow/configuration changes), rather than on every
ordinary commit. It may exceed the CI time budget; an incomplete run is not a
passing score. Reports are retained for review. See [quality measurement](docs/quality.md).

The standalone fixture declares the PSR-20 signature for a dependency-free
local run; it is not used as evidence of Composer dependency resolution.
The exact executed checks and remaining release gates are in
[docs/verification.md](docs/verification.md). See the [contract specification](docs/contracts.md)
and [research](docs/research.md) for design rationale.

## License

[MIT](LICENSE).
