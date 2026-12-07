# Reference adapter performance

## Active schedule index

A process-local indexed minimum heap stores exactly one entry per active,
non-exhausted schedule. Mutation is O(log n), a query with no eligible schedule
is O(1), and selecting a small ordered prefix of k eligible entries costs
O(k log(k+1)) work and O(k) temporary space. A request for at least 32 entries
and at least one quarter of indexed entries instead filters and natively sorts
eligible keys (O(n + m log m), with m eligible). All paths preserve cursor order
and binary task-ID ties. The index adds O(n) retained memory and no stale entries.
The threshold is an implementation heuristic, not a public performance promise.

### Local comparison

PHP 8.4.24 CLI, 64-bit, OPcache disabled, same process-local workload and
benchmark script, separate fresh processes. Baseline is `991afbb` (before the
index). One run per profile, mean over the indicated repetitions; this is a
local microbenchmark, not a latency SLA. Registration is timed as a whole batch.
All inputs use short IDs and empty payloads. Outbox and application execution
are excluded from the due/registration timings.

| Registered | Profile | Iterations | Before | Indexed |
| ---: | --- | ---: | ---: | ---: |
| 1,000 | Empty due | 300 | 36.2 µs | 0.9 µs |
| 1,000 | Sparse due (1 eligible) | 300 | 36.3 µs | 1.9 µs |
| 1,000 | First of all due | 300 | 943 µs | 1.8 µs |
| 1,000 | Batch of 1,000 due | 30 | 907 µs | 234 µs |
| 1,000 | Register all | 1 | 6.13 ms | 7.76 ms |
| 10,000 | Empty due | 300 | 346 µs | 1.3 µs |
| 10,000 | Sparse due (10 eligible) | 300 | 359 µs | 12.7 µs |
| 10,000 | First of all due | 300 | 12.74 ms | 1.6 µs |
| 10,000 | Batch of 1,000 due | 30 | 13.29 ms | 4.56 ms |
| 10,000 | Register all | 1 | 63.96 ms | 82.05 ms |

Retained heap after registering 10,000 due schedules, measured using
`memory_get_usage(false)` relative to an empty store: 12,959,944 → 14,256,944
bytes (approximately +10%). PHP memory allocator RSS and real application
payloads may differ. The initial pure-frontier implementation took 3.54 ms to
return all 1,000 eligible entries at n=1,000; the hybrid avoids that regression.
Register-heavy or very small workloads may not benefit from indexing.

Run `php -d opcache.enable_cli=0 benchmarks/MemoryStore.php PROFILE COUNT`.
The optional third argument is a trusted checkout of another revision to load
through its test bootstrap; this permits the exact same workload to compare
revisions without changing their source. Profiles validate result counts and
report JSON with timings and heap measurements. Use independent processes and
multiple repetitions for a stronger comparison.

## Pending outbox index

Two indexed minimum heaps and a stable internal rotation-order map retain
exactly one heap entry per pending occurrence. Waiting priority is
`max(availableAt, leaseUntil ?? 0)` in microseconds. The ready heap uses
insertion/rotation sequence, not time priority; time only controls eligibility.
Renew/release preserve order, claim rotates, redrive appends, and terminal
transitions remove. Both heaps have explicit deletion and updating; there are
no lazy stale entries. Order counters are rebased at integer exhaustion without
changing order. The monotonic readiness watermark is derived from the store's
lease clock, not a second clock or a new timing authority.

When no waiting entries become eligible and no ready entries exist, claim
selection is O(1). Mutations cost O(log n). A claim that promotes p waiting
entries costs O(p log n) for the promotion; it prepares only the eligible
exhausted prefix before a successful acquisition, matching the old scan's
quarantine behavior. Prefix traversal uses O(k) temporary space for k visited
ready entries; successful selection and quarantine remove each committed entry
from its index. Mass expiry can incur substantial one-off work. Failed claim
preparation may leave derived readiness promoted, but never changes pending or
failed records, counters, tokens or order. The store's clock high-water mark
still advances as before. No collaborator is called during index mutation.

### Local comparison

Same PHP 8.4.24 runtime and fresh-process methodology as above. Baseline is
`36b40bf` (schedule index present, pending index absent). The polling and sparse
acquisition measurements are means over 300 operations; each drain measurement
is a complete batch timed once, excluding registration, staging and (for expired
drains) initial acquisition. Results are workload-dependent, not a universal
throughput claim. The sparse case leaves the last occurrence eligible among
leased items and repeatedly claims/releases it without changing store time.

| Pending | Profile | Before | Indexed |
| ---: | --- | ---: | ---: |
| 1,000 | All busy, poll | 33.1 µs | 1.5 µs |
| 1,000 | Sparse claim/release | 46.6 µs | 8.8 µs |
| 1,000 | Drain | 9.01 ms | 10.67 ms |
| 1,000 | Drain after simultaneous expiry | 8.97 ms | 13.15 ms |
| 10,000 | All busy, poll | 329 µs | 1.46 µs |
| 10,000 | Sparse claim/release | 426 µs | 9.87 µs |
| 10,000 | Drain | 435.78 ms | 117.41 ms |
| 10,000 | Drain after simultaneous expiry | 427.82 ms | 182.49 ms |

Retained heap for the 10,000 busy case: 19,927,848 → 23,737,128 bytes relative
to the empty store (approximately +19%). The 1,000-entry full drain and mass
expiry workloads are slower (~18% and ~47% respectively). The index primarily
benefits large or heavily leased workloads; it is not intended as a speedup for
every scenario. See the standalone script for the exact operation mix. For a
distributed deployment measure the actual persistent adapter separately.

## PHPBench subjects

`composer bench` runs PHPBench 1.7+ with the configuration in
`phpbench.json.dist`, using the actual Composer autoloader. See the [PHPBench
attribute reference](https://phpbench.readthedocs.io/en/latest/annotributes.html)
and [runner guide](https://phpbench.readthedocs.io/en/latest/guides/benchmark-runner.html).

| Class | Subjects | Variants |
| --- | --- | --- |
| ScheduleBench | Interval pair, dense/sparse cron pair, repeated local time pair, large exclusion jump, catch-up batch, latest backlog, flat/shared union pair | Fixed calendar, elapsed and union queries |
| MemoryStoreBench | Empty/first/ten/1,000 due queries, all-busy polling, sparse claim/release, drain, drain after simultaneous expiry | 1,000 and 10,000 records |

Fixture creation is outside timed subjects. Each subject uses five iterations;
revolutions vary with cost. The two destructive drain subjects execute one
revolution per fresh iteration. Do not enable warmup or override their
revolutions above one, because the next execution would observe a drained
store. Sparse claim/release rotates the same single eligible occurrence;
attempts increase intentionally with the unlimited profile. The reported time
includes the lightweight result validation in the benchmark subject. Calendar
lookup pairs report the cost of both directions together. Drain reports the
whole batch, not a single claim.

`composer bench:smoke` executes one iteration and revolution of all 25 variants
without timing thresholds. CI runs it on Linux/PHP 8.4. Use the existing
standalone script for before/after comparisons and retained heap estimates;
PHPBench measures isolated samples rather than replacing those scenarios.

## Shared schedule union graphs (previous implementation)

Before the mixed-graph improvement, each lookup walked the reachable union graph in first encounter order, with a
local identity set and explicit stack. Every distinct union node is expanded
once; every distinct opaque leaf is queried once. Traversal overhead is O(V+E)
for V distinct objects and E direct member references of reachable union nodes,
plus the leaf lookup costs. This is not a bound on arbitrary user-defined leaf
implementations or on unions reached through opaque decorators.

A local PHP 8.4.24 CLI probe (OPcache disabled, median of three fresh process
runs) on a depth-18 graph with two references to the same child at each level
reduced the leaf invocation count from 262,144 to 1, and the cold next lookup
from 1,277.930 ms to 0.745 ms. Cold timings include class loading. The count
is the primary reproducible regression assertion; no wall-clock threshold is
imposed. Flat unions of 2, 8 and 64 distinct interval leaves were also sampled
(median of five batches of 2,000 lookups): 6.202/23.921/164.818 microseconds
before versus 6.718/22.819/170.083 microseconds after. These short local samples
indicate a small overhead for some flat workloads, not a universal speedup.
The two PHPBench union subjects permit repeatable measurements with the actual
Composer runtime.

## Mixed composition graphs

The shared query engine evaluates union, bounded and exclusion nodes using
an explicit stack of suspended steps. Its local memo is keyed by object
identity and effective UTC query second; the lookup direction is fixed.
Null results are memoized as well. A unary wrapper over an opaque leaf uses
the same steps without allocating a memo. This avoids repeated evaluation
when different branches lead to the same node and query. The work and memory
still depend on the number of distinct node/query pairs and exclusion
interval visits; the simple pure-union O(V+E) bound is not a bound for all
mixed graphs. Custom leaves can perform arbitrary work of their own.

On PHP 8.4.24 CLI with OPcache disabled, a depth-12 mixed graph of shared
bounded/excluded branches over one leaf performed 4,096 leaf queries before
and one afterward. A local warmed probe (median of three batches, five
lookups per mixed batch) measured 41,615.193 versus 25.236 microseconds per
next lookup. The deterministic invocation count is the primary regression
measure. The same probe sampled simple bound/exclusion and flat unions with
three batches of 1,000 lookups. Bound: 3.137 to 3.550 us; exclusion: 6.216 to
6.942 us; flat unions of 2/8/64 leaves: 6.182/23.282/164.349 to
6.715/23.803/176.615 us. These short measurements show the trade-off, not
universal latency guarantees. A mixed union PHPBench subject is provided.

## Mixed graph traversal budgets

Query-local memoization does not bound the number of distinct effective
query seconds. A local PHP 8.4.24 probe constructed a shared chain of 2,000
unary wrappers, 1,600 branches with different lower bounds, and a shallow
union tree. Before the guard, a next lookup exhausted a 48 MiB PHP memory
limit. With the new fixed 65,536-request and 8,192-active-level budgets,
the same lookup raised `SearchLimitException` in 35.662 ms, with a reported
10 MiB peak allocated memory. A smaller 500-wrapper/100-branch probe
completed with the correct result. These are local measurements, not hard
byte or latency guarantees. The new limits cap traversal and memo entries
without changing successful lookup semantics below the limits. They do
not limit leaf-specific searches or the construction of the input graph.

### Configurable composition budgets

The fixed limits described in earlier measurements are now defaults. A root
SearchLimitedSchedule can select larger, smaller or unlimited budgets;
nested policies only tighten them. The direct-wrapper path also counts
requests, so large exclusion lists cannot bypass the default. Materialized
input collections have no artificial count caps, but their construction
still consumes memory and sorting work. The streamed exclusion factory
bounds input consumption independently of lookup budgets.

## Failure-page scans

MemoryStore lazily builds a binary-sorted list of failure IDs on the first
page read. It invalidates the derived list on successful quarantine, redrive
or discard. Reading subsequent pages while membership is unchanged uses
an upper-bound binary search and a slice of the packed key list rather than
re-sorting every failure. The first page after a membership change retains
the O(n log n) sorting cost. A warm page uses O(log n + k) search/output
work for k returned records, with O(n) retained ID references. Pages remain
advisory; this does not create an immutable snapshot across requests.

Reproduce with PHP 8.4+:

```sh
php -d opcache.enable_cli=0 benchmarks/FailurePages.php 30000 100 3
php -d opcache.enable_cli=0 benchmarks/FailurePages.php 30000 100 3 /path/to/older/checkout
```

The benchmark builds real quarantined occurrences through the public API,
measures the cold first page separately, and checks count, strict binary
ordering and the SHA-256 digest of every full scan. Local PHP 8.4.24 CLI,
OPcache disabled; 100 records/page:

| Failure count | Old median scan | New median scan | Old/new cold first page |
| --- | ---: | ---: | ---: |
| 1,000 (5 scans) | 1.550 ms | 0.158 ms | 0.208 / 0.129 ms |
| 30,000 (3 scans) | 1,989.297 ms | 10.149 ms | 6.258 / 6.695 ms |

The 30,000-ID scan digest matched in both implementations. The additional
retained heap was 528,440 bytes (about 516 KiB) at 30,000 IDs and 20,536
bytes at 1,000 IDs. These are local stable-membership measurements, not
latency guarantees. A write-heavy workload that changes membership before
every read still needs repeated sorting. No wall-clock gate is imposed.

## Optional quarantine batches

A poll may otherwise prepare failure snapshots for the entire exhausted
eligible prefix. An optional positive MemoryStore `maxQuarantinesPerClaim`
bounds that preparation while preserving atomicity and rotation order.
The default remains unlimited. In a bounded configuration, a maintenance-only
poll can leave eligible work behind; callers must keep polling.

```sh
php -d opcache.enable_cli=0 benchmarks/QuarantineBatch.php 30000 unlimited released
php -d opcache.enable_cli=0 benchmarks/QuarantineBatch.php 30000 256 released
php -d opcache.enable_cli=0 benchmarks/QuarantineBatch.php 30000 unlimited expired
php -d opcache.enable_cli=0 benchmarks/QuarantineBatch.php 30000 256 expired
```

Local PHP 8.4.24 CLI, one run per configuration, 30,000 real acquisitions
followed by immediate release or simultaneous expiry:

| Scenario | Batch | Polls | Maximum poll | Total maintenance | Maximum additional per-poll heap peak |
| --- | ---: | ---: | ---: | ---: | ---: |
| Released | unlimited | 1 | 508.633 ms | 508.633 ms | 20,278,904 B |
| Released | 256 | 118 | 8.875 ms | 431.296 ms | 1,458,232 B |
| Expired | unlimited | 1 | 787.094 ms | 787.094 ms | 20,278,936 B |
| Expired | 256 | 118 | 204.048 ms | 612.573 ms | 1,458,232 B |

Every run verified all 30,000 retained occurrence IDs and shared capacity
accounting after each poll. The heap statistic is the largest increase
over heap usage at the start of an individual poll; it is not overall peak
memory or a bound on retained failure storage. Readiness promotion can
still dominate the first mass-expiry poll. These are illustrative
measurements rather than timing or byte guarantees.

## Optional readiness promotion batches (previous implementation)

The quarantine budget does not bound the eager movement of expired or
released waiting entries into the ready index. The preceding implementation optionally
limited that movement with `maxPromotionsPerClaim`. When promotion is
incomplete the poll returns no acquisition, preserving rotation order
rather than dispatching from an incomplete ready set. The default null
keeps the existing eager behavior. Quarantine preparation has its own
independent budget.

```sh
php -d opcache.enable_cli=0 benchmarks/QuarantineBatch.php 30000 256 expired unlimited
php -d opcache.enable_cli=0 benchmarks/QuarantineBatch.php 30000 256 expired 256
```

Local PHP 8.4.24 CLI, OPcache disabled, three fresh processes per
configuration, 30,000 simultaneously expired acquisitions:

| Promotion budget | Polls | Promotion-only polls | Median of maximum poll duration | Median total maintenance |
| --- | ---: | ---: | ---: | ---: |
| unlimited | 118 | 0 | 235.138 ms | 689.950 ms |
| 256 | 235 | 117 | 12.116 ms | 729.482 ms |

The largest additional per-poll heap peak remained 1,458,232 bytes in
both configurations. All six runs checked all retained occurrence IDs
and capacity accounting. An additional released-lease run with both
budgets set to 256 required 118 polls, none promotion-only. The result
trades latency spikes for additional polls and possible delayed
acquisition. It does not bound array reallocations, total time or memory,
and sustained readiness influx can postpone delivery. No timing gate.

## Ordered bounded promotion

The former finite-promotion path required the whole due waiting set to
be promoted before dispatch or quarantine. Under sustained expiry influx
this barrier could postpone acquisition indefinitely. The new path uses
an AVL tree ordered by rotation ordinal, augmented with the minimum
eligibility time in each subtree. Insert, update, removal and the
first-eligible query take O(log n) for n waiting entries. A positive
budget promotes the earliest eligible waiting orders, and the next
unpromoted eligible order bounds the ready prefix. Every nonempty eligible
set therefore exposes useful work immediately. The unlimited path keeps
the deadline heap. Rare ordinal rebasing can still rebuild indexes.

Reproduction: run the QuarantineBatch benchmark in each checkout and
use PromotionSetup to measure the initial acquisition cost separately.

```sh
php -d opcache.enable_cli=0 benchmarks/QuarantineBatch.php 30000 256 expired 256
php -d opcache.enable_cli=0 benchmarks/PromotionSetup.php 10000 unlimited
php -d opcache.enable_cli=0 benchmarks/PromotionSetup.php 10000 256
php -d opcache.enable_cli=0 benchmarks/PromotionSetup.php 10000 256 /path/to/older/checkout
```

Local PHP 8.4.24 CLI with OPcache disabled, median of three fresh
processes per configuration, compared with c2eca21842b9236a0b0c1ce16004f53a00bdf7ac.

| 30,000 simultaneously expired records, both budgets 256 | Before | After |
| --- | ---: | ---: |
| Polls | 235 | 118 |
| Promotion-only polls | 117 | 0 |
| Total maintenance | 674.094 ms | 382.369 ms |
| Median of maximum poll duration | 11.727 ms | 14.449 ms |
| Additional per-poll heap peak | 1,458,232 B | 1,417,272 B |

All six runs checked all retained identities and capacity accounting.
The deterministic removal of promotion-only polls and progress under
ongoing expiry are the main guarantees. Total maintenance improved in
this sample; maximum poll duration did not improve in the final series.

| Initial acquisitions / busy polls | Before | After |
| --- | ---: | ---: |
| 10,000 acquisitions, unlimited promotion | 108.452 ms | 115.532 ms |
| 10,000 acquisitions, promotion budget 256 | 116.566 ms | 139.460 ms |
| 5,000 busy polls, unlimited promotion | 7.593 ms | 7.691 ms |
| 5,000 busy polls, promotion budget 256 | 7.463 ms | 7.499 ms |

Retained heap after 10,000 acquisitions with the finite budget increased
by 117,400 bytes in this local probe. The ordered waiting path incurs
additional insertion/update cost; the initial acquisition measurements
increased by about 20% in bounded mode and 7% in unlimited mode.
These are workload-dependent measurements, not universal speedups or
timing gates. Choose finite budgets for predictable cooperative work and
progress, not a guarantee of higher throughput.
