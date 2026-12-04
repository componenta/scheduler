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
