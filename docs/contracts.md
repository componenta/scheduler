# Observable contracts and boundaries

## Owners

| Concern | Authority | Required observable guarantee |
| --- | --- | --- |
| Calendar or elapsed schedule | ScheduleInterface | Nearest valid instant in the requested direction, deterministic on same input. |
| Missed-run policy | Planner | A pure immutable proposal, no writes, no callbacks to dispatch. |
| Cursor + occurrence outbox | ScheduleStoreInterface | Compare the expected generation/revision/cursor, stage all, and advance in one atomic state transition. |
| Publication ownership | OutboxStoreInterface | Fenced token, strict expiry, recoverable redelivery, stale acknowledgement has no effect. |
| Downstream acceptance | TaskDispatcherInterface | Return only after confirmed acceptance, preserve the occurrence ID; throw on failure or uncertainty. |
| Business execution | Application/queue worker | Idempotency, actual overlap, start deadlines, retries, deadlines, authorization. |

All dates stored by the core are exact instants, not local wall-time strings.
Use a declared IANA zone for recurring local times. No implicit default timezone.
Built-in schedules are immutable; custom schedules must also remain deterministic
and immutable while registered. A mutable external schedule or a changing tzdb
cannot provide that promise. Production deployments should pin/coordinate tzdata
versions or explicitly replan new generations after a rule change.
The in-process ports are trusted application boundaries. Immutability relies on
the normal `DateTimeImmutable` and `DateTimeZone` APIs; deliberate invocation
of native magic hydration methods, reflection writes or crafted PHP object
unserialization is not a supported state transition. Do not expose native object
deserialization or these live authorities to untrusted input.


## Schedule composition

`CompositeSchedule` is set union. It retains the original ordered list of
one or more direct member objects, including repeated references. Each lookup
evaluates built-in union, bounded and excluded nodes iteratively. Memoization
uses the object identity and the effective query second, with a fixed
direction for the entire lookup. Equal queries share results (including null);
different effective queries do not. Distinct leaf queries execute in first
encounter order. Custom schedule implementations remain opaque; the search
does not inspect or share caches with their own nested calls. All memoization
is local to a single lookup, never shared across Fibers or successive calls.
The deterministic immutable schedule contract makes repeated identical queries
redundant. Collaborator exceptions propagate unchanged and are not converted
into exhausted schedules. A single unary wrapper over an opaque leaf needs
no memoization because its effective cursor advances in one direction.

The built-in composition engine defaults to 65,536 node requests and 8,192
active composition levels per lookup. A root `SearchLimitedSchedule`
selects its immutable `SearchLimits` policy instead; each limit is positive
or null (unlimited). A policy wrapper consumes a request, but not a frame.
Nested policies monotonically tighten each finite limit for the whole
lookup, including requests and maximum expanded depth already observed.
They cannot relax a finite outer limit or reset counters. Only encountered
policies apply; provably empty branches are not evaluated. All memo hits
count as requests, but do not expand frames. The single-wrapper fast path
counts root and leaf requests against the same default request budget.
Additional requests or expansions beyond the current budget raise
`SearchLimitException`; no partial result is returned. A failed
registration or plan does not commit that schedule, and earlier successful
commits in a tick are unaffected. Limits do not bound supplied objects,
elapsed time, memory bytes, object destruction or work inside opaque
leaves (including independent cron searches). Disabling budgets is intended
for trusted finite graphs with external resource controls.

`DateListSchedule` accepts any finite materialized list of exact whole-second
instants. Construction sorts and normalizes to UTC. The readonly
`instants` property exposes a list of native immutable dates; equal absolute
instants collapse regardless of source timezone. Next/previous queries are
O(log n) and obey the same exclusive/inclusive semantics as other schedules.

`BoundedSchedule` intersects the wrapped schedule's occurrence set with the
closed interval `[from, until]`, using the supported epoch endpoints when a
bound is null. It accepts equal bounds, rejects reversed or fractional bounds,
and never invents a run at a boundary. For next lookup, queries below `from`
start at the first possible included instant; at/above `until` the result is
null without delegation. Previous lookup clamps the observation to `until`
and returns null without delegation below `from`. Other queries use the
wrapped schedule's nearest-occurrence contract, validate directional and
precision guarantees, and propagate collaborator errors. The inner schedule
must remain deterministic and immutable. Composition with cron preserves the
UTC identity of both occurrences in an ambiguous local-time fold.

### Exclusion windows

`ExcludedSchedule` is set subtraction: it returns exactly the wrapped
schedule's occurrences outside the union of `ExclusionWindow` values. The
window constructor requires two exact whole-second instants within the epoch,
normalizes to native immutable UTC and rejects reversed bounds. Both endpoints
are excluded. Equal endpoints denote one instant. The materialized constructor has no
fixed input count cap; zero is allowed. The fromIterable factory defaults
to at most 10,000 inputs before normalization, with a positive custom limit
or explicit null for unbounded collection. The readonly
`windows` snapshot sorts and merges overlapping and adjacent intervals, with
no expansion of the excluded set. Other windows remain disjoint. A local-day
blackout must be translated into absolute seconds by the caller.

The decorator uses a binary search for interval membership and advances the
underlying lookup beyond an excluded interval (strictly after its end or at
most one second before its start). Each skipped window can be visited at most
once per query; there are at most `k + 1` underlying schedule lookups when `k`
normalized windows are skipped. There is no per-occurrence enumeration of
an interval. Provably exhausted directions at the epoch bounds return null
without delegation. Other collaborator errors propagate, including explicit
search limits. Returned dates are validated by the same directional and
precision guards as other compositions. Like `BoundedSchedule`, the inner
schedule must remain immutable and deterministic; a changed exclusion set
requires a new registration generation. This does not revoke prior outbox
entries and is not an execution-time authorization or cancellation check.

## Cron offset policies

A cron expression selects local wall labels with whole-minute precision. A
local label may have zero, one or multiple absolute representations in the
zone. The default policies (`Skip` gap, `Both` fold) preserve the original
behavior. `Earlier` / `Later` keep the minimum / maximum absolute instant
for an ambiguous matching label; fold `Skip` keeps none. A unique label is
always kept. This selection is independent of the direction and window of a
query, including queries exactly at a transition or inside a fold.

Gap `AtTransition` adds the UTC instant of a forward offset jump if at least
one missing label in that jump satisfies the original calendar predicates and
has no actual representation. Multiple such labels map to one instant, also
deduplicated against any natural selected occurrence at that instant. Offset
changes need not be multiples of an hour or minute: the resulting UTC instant
may have nonzero seconds. `AtTransition` does not generate an execution for
each missing minute, nor shift them individually by the gap duration.

Nondefault policies search constant-offset segments with extra context on both
sides. For IANA named-zone offsets in [-86400, 86400] seconds, every alternative
representation lies within 172800 seconds of the instant being considered.
The algorithm uses 172801 seconds of context and subtracts overlapping wall
ranges before querying the calendar. It rejects a larger observed named-zone
offset with `SearchLimitException`. Fixed-offset zones are handled directly.
This supports standard PHP tzdb (locally inspected offsets for all available
named zones between 1970 and 2400 ranged from -43200 to 50400 seconds). A custom
or modified timezone database with offsets outside that range is not supported
by the nondefault policy path. The default search path remains unchanged.
Absolute results are still restricted to the existing supported epoch; nearby
context outside it is used only to resolve wall-label ambiguity. The query search horizon defaults to 146,097 elapsed days (400 Gregorian
years). CronSchedule and its factories accept a positive maxSearchDays or
null to search through the remaining epoch. Each horizon is inclusive,
measured from the first candidate UTC second in the chosen direction, and
clipped before multiplication to the supported epoch. A limited search
without a result throws SearchLimitException; a proven exhausted epoch
returns null. Composition budgets do not override the independent cron
horizon.

## Registration

- The caller supplies a unique generation ID, a handler alias, an opaque byte
  string, a schedule and a policy. No runtime execution of names from untrusted
  input. IDs and aliases are ASCII `[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}`.
- `Scheduler::register` computes the first instant `>= startAt` (whole UTC second)
  from the schedule and stores revision zero. Null is a valid exhausted cursor.
- Duplicate IDs (including retired IDs) are rejected without changing existing
  state. The computation precedes the insertion, so an invalid schedule may
  throw before a duplicate is observed. Registration is never an upsert.
- `setPaused` (or Scheduler pause/resume) atomically sets the desired state. An
  existing identical setting is a no-op; an actual change increments revision.
  A committed occurrence is not recalled on pause.

## Retirement and replacement

A registration ID identifies one immutable generation. The store is the
lifecycle authority; all transitions are atomic with respect to planning
commits and pause/resume. `status` distinguishes `Unknown`, `Registered` and
`Retired`. Registered includes paused and exhausted schedules. Retired has no
schedule snapshot, and pause/resume returns false. Unknown retirement has no
effect; it does not reserve the ID.

| Operation | Outcome | Effect |
| --- | --- | --- |
| retire | Retired | Remove state, retain tombstone, invalidate pending plans. |
| retire | AlreadyRetired / Missing / Capacity | No effect. |
| replace | Replaced | In one transition remove source, retain its successor ID, register target at revision zero. |
| replace | AlreadyReplaced | A prior replacement to this exact successor ID occurred; no effect now. |
| replace | Missing / Retired / DuplicateId / Capacity | No effect. |

Replacement validates an active revision-zero initial state with a different
ID before inspecting current state. After validation, precedence is: source
retired (same successor => AlreadyReplaced, otherwise Retired), source missing,
target known (DuplicateId), tombstone budget full (Capacity), then Replaced.
Retirement checks already retired, missing, then capacity. A replacement
recomputes the first cursor from its supplied start and schedule before the
store transition, even on a retry. The caller must reuse the same successor ID
for the same intent and supply valid deterministic schedule input. The outcome
does not compare definition contents or promise that the successor still exists
as a registered generation. Invalid inputs throw before mutation. Remote
exceptions can mean an unknown commit; reconcile with lifecycle status or retry
the same replacement intent. Do not retry with a different successor ID.

Any previously computed plan for the retired source conflicts with the store;
a previously confirmed commit remains visible in the outbox. Retirement and
replacement do not revoke claims, discard work or cancel remote execution. The
new cursor is independent of the old one; equal instants produce distinct IDs
across generations. The registered-state budget and the tombstone budget are
independent. MemoryStore retains at most `retiredCapacity` tombstones (10,000
by default) for its lifetime; each stores only the ID and optional successor ID.
No eviction or ID reuse is allowed. A durable adapter must retain an equivalent
identity record across restarts and must atomically change all affected state.

Custom schedule objects can be retained by external clients. When retiring a
state, MemoryStore keeps the old snapshot until the state transition is complete.
Resource release by application code after a transition cannot roll it back.

## Planning and commit

`PlanningLimits` owns policy ceilings for due-page and per-task run counts.
Each ceiling defaults to 1,000 and accepts a positive integer or null (no
policy ceiling). Planner exposes an immutable policy used by Scheduler for
argument validation before clock or store calls. The reference adapter
independently enforces its own policy: an excessive due request throws;
commit of an otherwise current plan with too many runs returns Capacity.
Plan values themselves enforce ordering, timestamps, active snapshots and
cursor progress, not the operational count ceiling. Every call still has
an explicit positive finite requested size. The staged counter is checked
for integer exhaustion before committing a plan. The defaults are
`PlanningLimits::DEFAULT_MAX_SCHEDULES`, `PlanningLimits::DEFAULT_MAX_RUNS`
and, for leases and retry delays, `DeliveryLimits::DEFAULT_MAX_SECONDS`.
Read the configured policy instance for the effective limits. Persistent
adapters must expose and enforce their own practical batch budgets.


The default failure policy is `FailFast`, preserving existing behavior.
`Continue` catches throwables from Planner only and reports them without
committing that schedule. `PauseFailed` also requires the optional
`ConditionalPauseStoreInterface`; unsupported stores are rejected at
Scheduler construction. Its `pauseIfCurrent(expected)` operation must
atomically compare an active non-exhausted snapshot from the same authority,
advance its revision, and set paused while retaining the cursor and outbox.
False has no effect; it is reported on the failed planning entry, not as a
commit conflict. MemoryStore compares its exact authoritative snapshot object.
Durable implementations must compare the authority, generation and revision
(and cursor/state as necessary) transactionally. A failure during this
operation can mean unknown settlement; Scheduler throws
`PlanningRecoveryException` with both the planning and recovery exceptions.
No commit is attempted for a failed planning result. Neither policy catches
clock, malformed-due-batch or commit exceptions; those terminate the tick.
Earlier successful commits remain confirmed, and later snapshots are not
processed after a storage failure. On a returned report,
examined = advanced + conflicts + capacityBlocked + planningFailed.
A paused failed schedule remains a normal paused registration, not a separate
durable quarantine status. Recovery and failure logging are application-owned.
Continue does not guarantee fairness beyond the due batch; PauseFailed
allows subsequent polls to progress past successfully paused poison tasks.


`due(at, limit)` returns an advisory immutable list of distinct active snapshots
with cursor `<= floor(at)`, ordered by cursor and binary task ID. A store may
return fewer than `limit` but must not return non-due or duplicate records.
Scheduler reads its clock once, validates the entire returned list and processes
each snapshot at most once. Storage may change after the list is read.

The plan contains the expected snapshot, the sampled observation instant,
strictly increasing selected occurrence times and the next cursor (null means
exhausted). Selected times lie in the closed interval `[oldCursor, observedAt]`,
strictly before the new cursor. A zero-run plan advances beyond `observedAt` or
exhausts. A successful commit increments the revision and stages all selected
occurrences, deriving their ID and content from the persisted task. Each batch
is all-or-nothing. The public storage port is a trusted internal application
boundary: it need not recalculate arbitrary trigger code or authorize external
requests, and is not an untrusted user API.

| Commit result | Effect |
| --- | --- |
| Committed | New cursor and all outbox rows visible together. |
| Conflict | Missing, paused, stale revision/cursor. No new occurrence or cursor update. |
| Capacity | No new occurrence or cursor update. Drain outbox or reduce batch size. |
| Exception | May be a failure or unknown commit on remote stores. Re-read state; never blindly advance again. |

No callback may execute inside a store's atomic transition. A remote adapter
must use a transaction with a conditional update and a uniqueness constraint on
occurrence ID. Two adapters sharing a database must use the same schema and
identity namespace. Do not mutate a schedule definition without a new generation.
A caller must use a snapshot from the same store authority. MemoryStore rejects
foreign or reconstructed snapshots using exact immutable snapshot identity; the
initial state is copied at registration so even shared input cannot alias two
authorities. Durable stores must define a suitable authority identity.

`CapacityRecoveryPolicy::Block` is the default. With `ReduceBatch`, only an
explicit side-effect-free Capacity response to a plan containing at least two
runs permits another attempt. The next proposal is a nonempty prefix of half
the previous run count (rounded down), with the first omitted run as its
cursor; it retains the exact expected snapshot and observation. No schedule
code or clock is queried again. Each examined schedule has at most one
successful commit; the report counts only its final outcome and actual staged
runs. Conflicts and exceptions stop retrying immediately; zero- and single-run
plans are never reduced. At most floor(log2(n)) additional attempts are made
for an original n-run plan. Later ticks apply the normal missed-run policy to
the remaining cursor. This cannot guarantee fairness or progress when even one
occurrence cannot fit, and does not attempt to maximize batch utilization.

The optional positive `maxPlannedRunsPerTick` argument is an aggregate
planning-slot budget, independent of both per-task and due-page limits.
Null preserves the previous behavior. Validate it before observing time or
storage. Validate the entire due page before any mutation, including the tail
that may be deferred. For each examined snapshot, the planner receives the
minimum of the per-task limit and remaining slots. A successful proposal
consumes its full original run count (zero for an empty plan), regardless of
the subsequent commit or reduced-prefix result. A handled planning failure
consumes its full granted allowance because it may already have done work.
Once the budget reaches zero, no further snapshots are planned; the remaining
selected snapshots are unchanged. `TickReport::examined` counts processed
snapshots only, and `deferred` counts selected but unexamined snapshots.
Their sum equals the validated page length; the original examined-outcome
equation still holds. This budget does not bound cron/composition searches,
opaque callback cost, bytes, elapsed time or the total number of commit
attempts. It does not impose a new store requirement.

A tick is not a global transaction. If an exception interrupts the second
schedule, a prior schedule's committed outbox rows remain recoverable.

## Outbox

`claim(leaseSeconds)` atomically acquires one available item (default duration 1..604800
seconds). The returned `Delivery` contains the exact immutable occurrence,
unique token, acquisition attempt (positive, starting at one), and expiry
(microsecond precision). Every successful claim increments the attempt; release
and renewal preserve it. Time must be sourced at the
state owner, not from a caller's supplied deadline. An adapter may rotate or
otherwise order eligible items; global FIFO is not promised. A valid claim
excludes another valid claim for that same item, not the underlying external
business effect after expiry. `acknowledge` and `release` verify both token and
strict deadline atomically. Release defers eligibility relative to store time;
a delay of zero is immediately eligible. At equality the old token is stale.
`renew(delivery, leaseSeconds)` checks current ownership using the store's time
and the occurrence ID/token, not caller-supplied attempt or expiry fields. A
valid renewal returns a snapshot with the same token, occurrence and attempt,
and the deadline `max(currentDeadline, storeTime + leaseSeconds)`. It cannot
shorten the lease. A stale/expired/absent claim returns null without mutation;
invalid duration or overflow throws without altering the claim. An exception
from a remote store can be an unknown outcome, not proof of continued ownership.
All handles to the same acquisition remain valid after renewal while its actual
lease is unexpired; a subsequent claim rotates its token. No implicit heartbeat
or interruption of the downstream work is promised.
If dispatch throws after an uncertain publish, no acknowledgement is attempted.
The default behavior is to retain the claim until expiry. `LeaseLost` means
downstream acceptance returned but the local acknowledgment was stale; another
publisher may retry. Acknowledgement exceptions can have unknown outcomes.

### Deferred publication retry policy

An optional `PublicationRetryPolicyInterface` classifies only a thrown exception
from `TaskDispatcherInterface::dispatch`, once for that acquisition. It receives
the occurrence, acquisition attempt and original throwable; no settlement
capability is passed. Returning null leaves the existing claim to expire. A
non-null nonnegative delay within the configured duration policy requests
one fenced release, measured from
store time, not publisher time. The publisher validates this range before
requesting release. A contract violation or exception from the policy/release
results in `PublicationRecoveryException` preserving both throwable identities;
its previous exception is the original dispatch error. No alternate settlement
is attempted after recovery failure. When release returns false, ownership was
lost and the publisher must not settle the newer claim. In all other dispatch
failure paths the original throwable is rethrown, not converted to a successful
publish result. No internal retry loop, sleep or automatic lease renewal.
Claim and acknowledgement exceptions bypass the policy and propagate unchanged.
The downstream effect may have been accepted even when dispatch throws; all
redeliveries preserve occurrence identity. The policy controls the next eligible
publication time, not the execution of a business operation or its retry budget.

### Detailed polling capability

`PollingOutboxStoreInterface` extends the existing acquisition contract with
`poll(leaseSeconds): Delivery|OutboxPollStatus`. It uses the same authoritative
clock and atomic transition as `claim`; a delivery has exactly the same ownership
guarantees. A maintenance-only result confirms actual progress without acquisition
and invites another poll, even if it just finished the last exhausted record.
Idle means no eligible work at the poll observation, not an empty outbox or a
guarantee against concurrently arriving work. A capable store must not report
Idle merely because a maintenance budget stopped selection. MemoryStore returns
MaintenancePerformed when it quarantined one or more entries without acquiring
an item. Its `claim()` maps both non-delivery statuses to null.

`OutboxPublisher::pollOne()` performs exactly one acquisition poll and at most
one dispatch, using the optional capability when available. Legacy stores use
`claim` and map a null result to `PublishPollResult::IndeterminateIdle`. Both
paths retain existing publication, retry, lease-lost and exception semantics.
`publishOne()` and `PublishResult` are unchanged. Neither method loops or renews
a lease implicitly; callers own the poll budget and backoff.

### Bounded acquisition profile

`MemoryStore(maxDeliveryAttempts: null)` preserves the unbounded acquisition
profile. A positive integer enables a maximum number of successful acquisitions
per delivery cycle; zero/negative configuration is invalid. Claims lost to
process failure and explicit releases count. Renewals do not count. The final
live claim may acknowledge or renew normally. Only when an exhausted entry is
otherwise eligible (its lease is absent/expired AND its delay has elapsed)
does a claim operation quarantine it. A single poll may quarantine eligible
exhausted records and still claim another entry, or return null after maintenance.
The reference adapter prepares all fallible work (including deadline arithmetic,
claim token and failure snapshots) before committing the encountered quarantines
and optional acquisition together. Clock high-water observation is independent.
No failure is quarantined solely because time passes without polling.

MemoryStore optionally limits the number of exhausted entries transferred to
failed storage by a single claim via `maxQuarantinesPerClaim`. A positive
integer bounds preparation of failure snapshots; null (the default) retains
unbounded maintenance. Upon encountering an exhausted entry after that
budget is filled, the poll commits only the prepared prefix and returns
null; it does not skip the remaining exhausted entry. A claimable item
immediately following the full prefix may still be acquired atomically
with the prepared maintenance. If preparing that acquisition throws, none
of the prepared failures are committed. A maintenance-only return is
therefore possible even when more eligible work remains. Rotation order,
fencing, eligibility and shared capacity accounting are unchanged. The
budget is not a bound on readiness promotion, total memory or wall time.

An independent optional MemoryStore `maxPromotionsPerClaim` bounds the
number of waiting-index entries moved into the ready index per claim.
A positive integer selects the limit; null retains eager promotion.
The store observes authoritative time before promotion. With a finite
budget, waiting entries are indexed by rotation order in an AVL tree
augmented with the minimum eligibility time of each subtree. The earliest
eligible waiting order is found in O(log n) time. Promotion selects these
orders first. After at most the configured number of transfers, the first
unpromoted eligible order (if any) strictly bounds the ready prefix;
if none remains, all ready entries can be traversed. Thus any nonempty
eligible set exposes a nonempty prefix in global rotation order without
waiting for every expiry to be promoted. No not-yet-eligible record is
exposed. The default unbounded mode still uses the original deadline heap.
The derived readiness watermark and completed transfers are retained;
authoritative occurrence snapshots, tokens, attempts and deadlines are
unchanged by promotion itself. Other operations use authoritative expiry,
including after clock rollback, and can update either index between polls.
Exhausted-prefix maintenance can still return null with eligible work
remaining; neither budget is a fairness, byte or elapsed-time guarantee.
In particular, rotation-counter rebasing and array allocations are not
bounded by the promotion count. A fixed finite set of earlier eligible
orders cannot be starved solely by new expiries later in rotation order.

A failure retains an immutable occurrence snapshot, positive acquisition count,
store-authoritative microsecond observation time and an opaque failure generation
ID. No business failure or lack of external effect is inferred. A released
entry retains the last acquisition token internally for failure identity; absent
lease expiry prevents it from granting authority. The new failure ID is distinct
from the claim token and derived from its unique acquisition identity. A failure
created after redrive has a fresh identity. The administrative interface
`FailedOutboxStoreInterface` is separate from the publisher's acquisition port.
`failure` observes one record; `failures(afterId, limit)` observes a page of at
most 1..1000 in strictly increasing binary occurrence ID order after the optional
exclusive ID. Separate pages are not a consistent snapshot; concurrent changes
may affect the enumeration. Reads never mutate work or sample time.

`redrive` and `discard` atomically compare the failure generation at the same
occurrence ID. Missing or stale returns false with no mutation. Redrive clears
failure/lease state, resets attempts to zero and makes the original occurrence
immediately eligible without changing its ID or payload. Discard explicitly
removes only the matching failed entry. Neither operation trusts caller-provided
payload, time or attempt fields; the stored snapshot is authoritative. A remote
exception can mean unknown outcome, requiring reconciliation. New failure
snapshots cannot be affected by retries of a previous failure's operation.
Pending and failed records share the outbox capacity; quarantine/redrive keep
the total count unchanged, acknowledgement/discard release one slot. No implicit
eviction. Limits are per cycle, not total attempts over all operator redrives.
Production adapters supporting this profile must implement the administrative
port with the same transition and identity guarantees, using real transactional
storage. Delivery still requires an idempotent downstream effect boundary.

The reference store is process-local, with configurable count bounds (defaults
10,000 schedules, 10,000 tombstones, and 10,000 pending plus failed entries;
not a byte budget). Each cap can be independently disabled with null.
Active schedules with a non-null cursor have an indexed minimum heap ordered
by exact UTC seconds and binary task ID. Registration, pause, resume,
replacement, retirement and commit maintain this derived index in the same
in-memory transition. Due reads do not modify it: small queries traverse a
bounded frontier, while large requested fractions use native sorting of
eligible indexed keys. An empty due query is constant-time in the number of
registrations. Pending entries use separate indexed heaps for future eligibility
and ready rotation order. Each pending entry has exactly one index membership;
claim promotes entries due by the monotonic observed store time, then considers
ready entries in the same insertion/rotation order as the original scan.
Renewal and release retain position, successful acquisition rotates to the end,
acknowledgement/quarantine remove the entry, and redrive appends it. Promotion
changes only derived state, so failure during preparation of a claim cannot
partially quarantine entries. Index priorities are internal and can be rebased
without changing order or public counters. A durable adapter should index active
due cursors and pending availability and use bounded SQL queries. Capacity
tuning is caller-owned.
A production adapter must specify cleanup, retention, authorization, error
mapping, ownership tokens, transactional failure and actual database isolation.

## Required adapter acceptance cases

Run the core cases, then real storage-specific integration tests: independent
processes committing one snapshot, uniqueness conflicts, transaction rollback
between cursor and insert, uncertain commit response, concurrent pause, exact
lease expiry against authoritative database time, stale token, redelivery after
crash, delayed release, full outbox and bounded indexed selection. For a bounded delivery profile, test
quarantine after expiry/release, atomic maintenance with acquisition failure,
capacity accounting, redrive/discard generation fencing and retained identity. Simulate
process kill after downstream acceptance and before acknowledgement. Verify no
loss, and verify that deduplication occurs at the actual business effect boundary.
In-memory tests cannot establish any database, broker or distributed guarantee.

## Process-local transition isolation

PHP can invoke application destructors automatically during cycle collection,
even when a storage method does not explicitly call user code. Lazy class
autoloading is another callback boundary. MemoryStore resolves its transition
dependencies during construction, before the live authority is returned.

Each compound authoritative observation or transition temporarily suppresses
automatic cycle collection, from before the first related state/index read
through the final mutation or snapshot construction. It restores the caller's
prior collection setting in a finally block, including on early return and
exception. It does not explicitly collect cycles or leave collection disabled
between operations. Single-map lookups and individual counts do not need a
compound critical section.

The injected clock is sampled and normalized outside this section; a clock
callback may reenter the store or suspend a Fiber. The validated sample is
merged with the current lease high-water mark inside the section, so an
intervening operation cannot make lease time decrease. A retired or replaced
schedule remains referenced until the transition and GC restoration complete.
Any last-reference destructor then observes the completed transition. A
throwing application destructor after a successful transition does not undo
the transition.

These are synchronous, process-local guarantees. The section must never call
application code, invoke explicit cycle collection, or suspend a Fiber.
Calling this authority from asynchronous signal handlers or instrumenting
internal operations with reentrant hooks is unsupported. This is not a
cross-thread/process lock or a transactional memory allocator. Automatic
collection can be deferred for the duration of a batch, so applications should
keep batches finite and proportionate to available memory.

## Reference store diagnostics

`MemoryStore::$diagnostics` returns a new immutable advisory snapshot, without
calling the clock, changing indexes, acquiring ownership or performing writes.
Free schedule and retirement slots are their independent configured capacities
minus retained counts; free outbox slots subtract both pending and failed
entries. Null denotes an unbounded configured capacity, not infinite physical
memory. Store due-page and per-task planning ceilings are reported separately.
An observed capacity is not a reservation, and cannot prove the reason for a
previous rejection after intervening operations.

The lease-clock sample is the last successfully normalized clock observation,
including a valid sample from a poll that did not acquire work. The effective
high-water instant never decreases. `leaseClockLagMicroseconds` is their exact
nonnegative difference; all three fields are null before the first valid
sample. Invalid clock values do not change this observation. A valid sample
may advance the high-water mark even when the subsequent operation fails.
A positive lag exposes rollback (including correction after a forward jump)
without undoing expiry or changing lease policy. This is diagnostic only:
it does not detect every clock anomaly or introduce an automatic reset.

## Initial scope exclusions

Tombstone compaction or reuse, cancellation of already staged work,
worker-level distributed exclusion, persistent storage, execution deadline,
business-execution retry/dead-letter configuration, queue/CQRS adapters, command supervision and
signal handling are not included. They are separate interfaces/packages because
the owners of those guarantees differ. A lease is not a process timeout and
cannot fence an external operation unless that service itself checks fencing.

## Local dispatch guard lifetime

`NonOverlappingDispatcher` owns only its own active dispatch set. Copying that
set while a call is suspended can leave an orphaned lock in the copy. A guard
therefore rejects cloning, serialization and deserialization; construct a fresh
instance explicitly when independent coordination is wanted. It cannot provide
cross-process mutual exclusion, and the wrapped dispatcher remains application-owned.

## Input and delivery policies

ScheduledTask defaults to a 1 MiB byte cap and accepts a nonnegative custom
maxPayloadBytes or null. The cap is a construction policy, not a component
of the task's immutable definition or occurrence identity; adapter codecs
and transports must preserve the exact payload or reject unsupported sizes.
DeliveryLimits independently configures lease and release-delay ceilings.
The portable default allows leases of 1..604800 and delays of 0..604800
seconds. Null disables the policy cap, but all durations and computed
deadlines must still fit the supported epoch. MemoryStore validates before
sampling its clock and checks remaining representable microseconds before
multiplication. Publisher and retry policies validate their own configured
ceilings; the store is the final authority and can reject stricter limits.
A duration-policy mismatch must not be interpreted as confirmed publication
or as a successful release. Recovery errors preserve both throwables.
