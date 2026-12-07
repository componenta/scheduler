# Verification record

Local runtime: PHP 8.4.24 CLI, 64-bit, system tzdb. Standalone run uses test-only
PSR-20 signature because Composer and vendor dependencies are unavailable.

## Red/green evidence

1. Wrote 19 behavior scenarios before production implementations. After declaring
   the two referenced interfaces, the first runner invocation failed all 19
   (missing production classes). Implemented the core and all 19 passed.
2. Added 6 further boundary scenarios before changing the implementation. Five
   failed: microsecond lease truncation, fractional delayed release, retry
   starvation, rare multi-decade recurrence, wildcard-list-order dependence.
   Corrected the five issues; all 25 passed.
3. Added 5 independent or interleaved controls. Final suite: 30 named scenarios,
   including 2,400 interval next/previous query pairs, 480 cron query pairs in
   eight zones against independent minute enumeration, 750 randomized complete
   scheduler traces, a real PHP Fiber interleaving and epoch endpoint checks.
   Standalone final run: zero failures and zero runtime diagnostics.
4. A second audit added two regression cases: foreign-store snapshots and
   unordered due batches. Both failed before the corrections, then passed.
   Total: 32 named cases, zero failures and diagnostics.
5. PHP lint for all source/test PHP files. No syntax errors.
6. Lifecycle extension: eight new tests written before the methods existed,
   including a 4,000-operation independent model and a real Fiber race between
   replacement and planning. All eight failed in the first run; all 40 cases
   passed after the implementation (zero diagnostics). Two further controls
   verify direct-store validation and observable lifecycle state at old schedule
   destruction. Final total: 42 scenarios, zero failures or diagnostics. All 43
   source/test PHP files passed syntax checking.

The counts above are query pairs/traces, not PHPUnit test counts, coverage or
mutation scores. Minute-oracle zones use modern whole-minute offsets; separate
explicit cases cover historical second offsets, a date-line gap and a half-hour
DST fold. The model tests are finite sampled evidence, not proof for all inputs.

7. Finite date lists and inclusive bounded schedules: seven scenarios written
   before either class existed; all seven failed, then passed after implementation.
   Added 3,000 next/previous query pairs against independent linear scanning,
   exact boundaries, DST-fold composition and planning to exhaustion. Final
   standalone run: 49 cases, zero failures/diagnostics; 46 PHP files linted.

## Release gates not executed locally

- Composer dependency solve/install, PHPUnit, PHPStan, code-style tool.
- PHP 8.5, Windows, alternate tzdb versions, real database/broker concurrency.
- Coverage and mutation testing. No percentage is asserted.
- Stable publication/release, durable store and actual queue/CQRS integration.

Composer was not installed in the local runtime and external DNS for getcomposer.org
failed. The initial core commit ea2bed596704a2a2751c9c987748a08b183ef699 passed
[CI run 47339979884](https://github.com/componenta/scheduler/actions/runs/47339979884):
Linux PHP 8.4/8.5 and Windows PHP 8.4, standalone tests, Composer validation and
installation, PHPUnit and PHPStan. These results belong to the initial commit,
not subsequent changes. The standalone tests do not substitute for the release
gates. The package remains a core preview, not a verified production distributed scheduler.

## Offset-transition policies

- Six behavior scenarios were added before the implementation and failed on the
  missing policy API. All six passed after implementing the two policy enums and
  the offset-context search. Two additional tests (historical second offsets and
  the independent enumeration oracle) passed.
- 57 standalone cases, zero failures or diagnostics on PHP 8.4.24. All 49
  PHP source/test files passed lint. The independent DST oracle compares 960
  next/previous query pairs around ten transitions in six named zones under all
  eight policy combinations. Separate controls cover fractional seconds, epoch
  endpoints, fixed offsets, calendar predicates, and one outbox occurrence when
  gap mapping and a natural run coincide.
- Available named-zone offsets in the local tzdb from 1970 to 2400 (including
  context near the epoch start) range from -43200 to 50400 seconds. The policy
  algorithm's supported named-zone offset envelope is [-86400, 86400]. This is
  a runtime inspection, not a proof about every future or modified tzdb.
- The previous commit's CI passed. Composer/PHPUnit/PHPStan for this change
  require its own CI result; no local coverage or mutation result is asserted.

## Exclusion intervals

- Seven additional scenarios were written first; all failed on the missing
  types. After implementing ExclusionWindow and ExcludedSchedule, all passed.
- 64 standalone cases, zero failures or diagnostics on PHP 8.4.24. All 52
  source/test PHP files passed lint. 3,000 further independent finite-set
  subtraction query pairs cover normalization, bounds and holes; explicit
  controls cover both epoch ends, offset-equivalent instants, fold identity,
  nested decorators, invalid extension responses, and skipping a billion-second
  interval using bounded underlying lookups rather than enumerating its runs.
- The preceding DST commit passed CI on PHP 8.4/8.5 Linux and PHP 8.4 Windows,
  including Composer, PHPUnit and PHPStan. CI for this change is separate.

## Lease renewal and delivery attempts

- Six additional scenarios were written first; all failed on the missing API.
  After implementing renewal and acquisition counters, all passed. A 3,000-step
  independent model exercises claim, renew and delayed release, stale handles
  and backwards clock samples. Explicit controls cover fractional deadlines,
  overflow rejection, foreign authorities and retention of the original token.
- 70 standalone cases, zero failures or runtime diagnostics on PHP 8.4.24;
  all 53 PHP source/test files passed lint. The preceding exclusions commit
  passed its CI matrix; this change requires its own Composer/PHPUnit/PHPStan CI.

## Bounded publication attempts and failed outbox

- Seven additional scenarios were written first and all failed on the missing
  bounded profile. All pass after implementation, including a 2,500-step
  independent model of claims, delayed release, renewal, exhaustion and redrive
  with stale handles. Explicit tests cover final-claim acknowledgement, exact
  deadline, shared capacity, stale administration across failure generations and
  authorities, bounded paging and claim-preparation failure without partial
  quarantine.
- 77 standalone cases, zero failures or runtime diagnostics on PHP 8.4.24;
  all 56 PHP source/test files passed lint. No durable or distributed storage
  claim is inferred from this reference adapter. CI for this change is separate.

## Deferred publication retry policy

- Seven additional scenarios were written first and all failed on the missing
  API. All pass after implementation, covering exact fractional release time,
  null/zero delays, invalid policy responses, original throwable identity,
  recovery errors, claim and acknowledgement isolation, a real Fiber race
  against a new acquisition and composition with bounded delivery/redrive.
- 84 standalone cases, zero failures or runtime diagnostics on PHP 8.4.24;
  all 60 PHP source/test files passed lint. No execution-level retry or
  automatic heartbeat is claimed. Composer/PHPUnit/PHPStan CI is separate.

## Indexed schedule selection

- Four additional scenarios were written first. The new heap API case failed on
  the missing class; the three public behavior controls passed on the baseline.
  All four pass with the index and hybrid bounded query. The independent map
  oracle exercises 12,000 randomized heap mutations/reads, including ordered
  prefixes and early traversal abandonment. A second oracle compares 6,000
  mixed registration, pause, resume, retirement, replacement and planning
  operations against independently sorted authoritative snapshots. Other cases
  cover 2,000 tied binary IDs, exact snapshot identity and rejection semantics.
- 88 standalone scenarios, zero failures or runtime diagnostics, PHP 8.4.24.
  The standalone performance harness compares the same workloads against the
  previous checkout; see [performance.md](performance.md). CI is separate.

## Indexed pending outbox

- Four additional scenarios were written first. The new internal index case
  failed on the missing class; all three public behavior controls passed on the
  baseline. All pass after implementation. The multi-occurrence model checks
  9,000 randomized registration, claim, renew, release, acknowledge, quarantine,
  redrive and discard transitions using an independent insertion-ordered map,
  including stale handles and clock rollback. Explicit cases cover order versus
  deadline, counter rebasing, 2,000 leases and mass expiry. Existing regression
  cases still verify the no-partial-quarantine guarantee on claim failure.
- 92 standalone scenarios, zero failures or runtime diagnostics, PHP 8.4.24.
  The benchmark compares busy polls, sparse acquisition and full drains on 1,000
  and 10,000 entries. The tradeoffs are documented in [performance.md](performance.md).
- The first schedule-index CI run passed the runtime suites on all platforms but
  reported three PHPStan list-assignment diagnostics. The dense internal array
  annotation was corrected in a separate commit without suppressions or changes
  to behavior. The final index CI result is a separate release gate.

## Portable adapter conformance

- Added ten runner-independent cases for the core, bounded-delivery and capacity
  profiles. They use public storage ports and an isolated fixture with a
  controllable authoritative clock. A separate negative control proves that
  the lease-fencing case rejects an adapter acknowledging an expired token.
- The initial test run failed because the new API did not exist. After adding
  the suite, all 103 standalone scenarios passed on PHP 8.4.24 with zero
  failures and runtime diagnostics; all 68 PHP files (including the benchmark)
  passed lint. No Composer installation or PHPStan run was available locally.
- The preceding indexed-outbox commit passed its three-platform CI matrix.
  The current commit has its own CI gate. These portable scenarios do not
  replace real-database transaction and crash-recovery tests.

## PHPBench integration

- The first portable-conformance CI run passed the runtime suites but PHPStan
  reported five diagnostics from remembered return values on stateful store
  methods. The storage ports now explicitly declare `@phpstan-impure`,
  preserving the runtime contract without suppressing analysis errors. See
  [PHPStan's returned-value analysis](https://phpstan.org/blog/remembering-and-forgetting-returned-values).
- Added seven schedule/planner subjects and eight storage subjects, each
  storage subject at two sizes. Direct invocation of all 23 subject variants
  (including setup and result validation) passed on PHP 8.4.24, as did the
  103 standalone contract scenarios. Direct invocation is not a PHPBench
  runner measurement. Composer and the actual benchmark runner were not
  available locally. CI has a one-iteration smoke check for PHPBench, with
  no performance thresholds.

## Boundary and calendar test audit

The published index and conformance/benchmark head `8ec1d462e493588c42db82212e5c974cda6508bd`
passed [CI run 47439628271](https://github.com/componenta/scheduler/actions/runs/47439628271).
On PHP 8.4.24 the exact baseline tree (8591d0e103ca8117f77fabc352d5ff1e4306b7a9)
passed 103 standalone scenarios. The expanded suite passes 116, with zero
failures or diagnostics; all 72 source, test and benchmark PHP files pass lint.

New checks exercise the public construction boundaries (including accepted
maximums), a fixed occurrence-ID golden vector, malformed due responses with
no partial writes, one clock sample per tick, independent Gregorian leap-day
enumeration of all 97 leap years in 2000–2399 in both search directions, cron
macros/grammar, and callback dispatch. The standalone and PHPUnit runners now
share a scenario registry that rejects empty suites and duplicate scenario
names across groups instead of silently overwriting cases.

A targeted mutation experiment used 15 isolated, syntax-valid source changes,
each run with the previous and expanded standalone suite. The previous suite
rejected two; the expanded suite rejected 14 initially. The escaped annual
macro mutation prompted an additional non-December observation, after which
that mutation was also rejected. No mutant was counted merely for a syntax
error, diagnostic, or timeout. This intentionally selected sample is not a
representative mutation score or a substitute for an exhaustive Infection run.

| Mutation | Original suite detected | Expanded checks detected |
| --- | --- | --- |
| Ignore handler alias validation | No | Yes |
| Reject a payload of exactly 1 MiB | No | Yes |
| Accept grace with non-Skip policies | No | Yes |
| Change occurrence hash namespace version | No | Yes |
| Accept a plan containing 1,001 distinct run times | No | Yes |
| Accept an associative plan run array | No | Yes |
| Allow a run equal to the new cursor | No | Yes |
| Allow an empty plan to advance only to observed time | No | Yes |
| Accept an associative due response | No | Yes |
| Reject the valid maximum tick limit | Yes | Yes |
| Accept an empty lease token | No | Yes |
| Accept a zero delivery attempt | Yes | Yes |
| Remove the cron expression length limit | No | Yes |
| Make the annual cron alias monthly | No | Yes (additional case) |
| Drop callback invocation | No | Yes |

The mutation experiment was executed in disposable copies, one change at a
time. The original source was not modified; all named scenarios subsequently
passed on the unmodified implementation. These checks cover no real database
or broker behavior. Composer and coverage drivers were unavailable locally.

## Automated quality measurement

The development manifest adds Infection 0.35 and a dedicated mutation workflow.
PHPUnit explicitly includes uncovered files; the CI coverage job reports and
requires at least 95% executable-line coverage. Infection uses the full `src`
scope, default mutators with uncovered code included, minimum overall and
covered-code MSI of 90%, and treats timeouts as escaped. Report artifacts are
retained even on a threshold failure. The coverage gate has 13 independent
synthetic report cases, including exact threshold, rounding, malformed data,
empty denominator and invalid counts. See [quality.md](quality.md).

The local environment lacks Composer, DOM and coverage drivers. The gate and
its fixture script were linted; missing-report and invalid-argument failures
were observed. The complete fixture run, Composer resolution, measured coverage
and Infection MSI require the new CI results. No percentage is asserted here.

## First complete coverage and mutation results

For `ca134427dcaa2f0e511a1acbc76becab334af4b0`,
[CI run 47447760391](https://github.com/componenta/scheduler/actions/runs/47447760391)
passed all three platform jobs, including the executable-line coverage gate:
983/1,005 statements (97.8109%). The first full Infection run
[47447760337](https://github.com/componenta/scheduler/actions/runs/47447760337)
generated 2,014 mutants; 1,539 were killed by the tests, 19 were uncovered,
and 426 covered mutants escaped. The overall MSI was 76.42%, below the 90%
target. No thresholds or mutator exclusions were changed.

## Mutation-guided contract tests

- Added 11 boundary scenarios covering all Gregorian month lengths, cron
  grammar and search-window endpoints, fixed sub-minute offsets and epoch
  limits, composition properties, exact store capacities and tick defaults,
  lease and retry boundaries, task-scoped exclusion, and index updates.
- Added ten fault-injection scenarios, one for each portable storage case,
  with 115 deliberately corrupted adapter responses. These controls check
  the expected specific diagnostic and verify that the injected response
  was reached, not merely that the scenario threw some exception.
- Reproduced a conformance defect: a missing schedule snapshot after staging
  a one-shot could be accepted as an exhausted existing registration. The
  negative control failed before the correction and passed afterward.
- Replayed 107 selected mutations from the preceding Infection report
  individually with the new focused tests. All were detected; none timed
  out. This is a targeted local witness, not a recalculated full MSI.
- PHP 8.4.24 standalone: 137 scenarios passed, zero failures or diagnostics.
  All 76 source, test, script and benchmark PHP files passed lint. Composer,
  PHPUnit, PCOV and Infection remain unavailable locally. A new complete
  CI run is required for current coverage, static analysis and MSI.

## Independent calendar round-trip audit

- The preceding `f471119` commit passed [CI run 47511363119](https://github.com/componenta/scheduler/actions/runs/47511363119): 137 PHPUnit scenarios, PHPStan max on Linux PHP 8.4/8.5 and Windows PHP 8.4, PHPBench smoke, and 990/1005 covered executable lines (98.5075%). Its second full Infection run was still in progress at the time of this audit.
- Added a second, independent calendar oracle: it enumerates local minute labels and tests every possible nearby offset by actual timezone conversion, rather than copying the production segment-clipping and subtraction algorithm. It samples one actual offset change per named zone with a change in 1970–2050, plus representatives of distinct signed changes and historical fractional-minute offsets. The local tzdb supplied 311 transitions and 22,392 next/previous query pairs under all eight gap/fold policy combinations, with no mismatches. The exact sample count depends on tzdb; the test derives its inputs from the installed database.
- The oracle passed before and after replacing the handwritten month-length table with PHP's native Gregorian `checkdate()` using a known leap year. A day exists in a given month in some Gregorian year if and only if it exists in the same month of 2000. All supported cron day predicates and the existing 400-year acceptance checks retain their behavior. The change removes a redundant manually maintained calendar table; no mutation exclusions were introduced.
- Local PHP 8.4.24: 138 scenarios, zero failures or runtime diagnostics; 77 PHP files passed lint. No new full Infection result or coverage percentage is claimed for this change until its own CI finishes.

## Mutation follow-up and live authority audit

- Full Infection run [47511363083](https://github.com/componenta/scheduler/actions/runs/47511363083) on `f471119`: 2,013 generated, 1,735 killed, 234 escaped, 12 uncovered, 32 timed out. MSI 86.19%, up from 76.42%; the 90% gate still fails. Timeouts remain escaped and no exclusions or threshold changes were made.
- Calendar audit commit `46e2a18` passed [CI run 47512419508](https://github.com/componenta/scheduler/actions/runs/47512419508), all three platform jobs; 138 scenarios and 991/1006 covered statements (98.5089%).
- Added eleven named scenarios: suspended clock samples racing claim/renew/release/acknowledge both after observed expiry and after a new acquisition; clock exceptions; rejection of live authority cloning, serialization and same-ID replacement; exact default failed-page size; order-independent composite union; cron wildcard hour origin; named variadic exclusion; bounded calendar search vs epoch exhaustion; inconsistent Latest results; exact release overflow without losing ownership.
- Reproduced two faults before fixing them: (1) a portable failure-page scenario accepted success from discard without observing whether failed records were actually gone; the injected stale page now fails with the intended diagnostic; (2) cloning a `NonOverlappingDispatcher` while a Fiber holds its guard can retain an orphaned active flag. The live guard rejects cloning and serialization/hydration, as MemoryStore does; both controls pass after the changes. No change to normal dispatch behavior. Removed the redundant `array_values` before `usort` in exclusion normalization because `usort` itself resets keys, including named variadic arguments; the named-argument control passes.
- Replayed a small set of reported/targeted mutations locally: 13 of the first 15 failed the focused scenario; one survivor was the redundant `array_values` removal (equivalent for the immediately following `usort`), and the other was an old clock sample with no intervening replacement. Added the stronger clock interleaving and confirmed that it rejects removal of the monotonic watermark. These are selected witnesses, not a full MSI estimate.
- Some remaining mutations are potentially equivalent (e.g. choosing the native sort versus heap frontier without changing the returned prefix, or changing the arbitrary fixture's lease duration when the case only asserts no delivery). A separate equivalence review is needed; no such mutant is excluded here. The local code uses native PHP date objects as immutable under their ordinary API; manual magic hydration/reflection is explicitly outside the trusted in-process contract, not a security sandbox.
- Local PHP 8.4.24 final run: 149 scenarios passed, zero failures or diagnostics; all 78 PHP files passed lint. The mutation-focused test filename triggers a fresh full Infection run. Its score and new coverage remain unmeasured until CI completes.


## Third full mutation result and snapshot conformance follow-up

- Commit `0f92d01040f79ec572dc3039b9cfd75cbbbfcfb8` passed [CI run 47513480025](https://github.com/componenta/scheduler/actions/runs/47513480025): all three platform jobs, 149 PHPUnit scenarios, PHPStan max, PHPBench smoke and 998/1009 executable lines (98.9098%). Full [Infection run 47513480044](https://github.com/componenta/scheduler/actions/runs/47513480044) generated 1968 mutations, killed 1713, left 213 covered escapes and 8 uncovered, with 34 timeouts. MSI 87.04%; the target remains 90%. No source/mutator exclusions or threshold changes.
- Reviewed survivor diffs. The portable conformance checks did not consistently compare the complete occurrence or the exact new lease deadline. The new negative controls reproduced failures in five scenario groups before correction. They now compare against the original immutable fixture, including binary payload, handler, UTC instant and IDs; verify the deadlines of repeated acquisitions; and verify the actual contents of paginated failures. The fault probe exercises 144 faulty responses (28 more than the preceding version), requiring the expected diagnostic and an observed injection.
- Added eight focused scenarios: invalid month bounds with both restricted day predicates, reversed cron ranges mixed with valid values, direct invalid registration, same-ID replacement before schedule evaluation, inconsistent Latest cursor, positive inclusive registration without backward search, immediate release at the Unix epoch, bounded exclusion lookup and missing failure administration (the grammar checks form one scenario). The runtime scheduler implementation is unchanged in this follow-up; the published Testing helper is stronger.
- Replayed 13 selected modifications individually in the local working copy, based on previously escaped mutations and newly strengthened assertions, restoring the original bytes after every probe. All 13 were detected, with zero timeouts. This is a focused witness, not a full Infection result. Algorithm-selection and equivalent-value mutations must be assessed by observable guarantees, not by adding assertions about incidental internal choices.
- PHP 8.4.24 standalone: 157 named scenarios, zero failures or runtime diagnostics. All 79 PHP source, test, script and benchmark files passed syntax checking. Composer, PHPUnit, PHPStan and coverage drivers are unavailable locally; the updated CI and Infection runs are separate evidence.


## Registration definition round-trip

- Commit `7bd5092c1bc081f3cf90437e406bfbc6917a058d` passed [CI run 47519518752](https://github.com/componenta/scheduler/actions/runs/47519518752): 157 PHPUnit scenarios, all three platform jobs, PHPStan max, PHPBench smoke and 1010/1021 executable lines (98.9226%). Its fourth full Infection run was still in progress when this follow-up was prepared.
- Added a portable case that exercises preservation of an immutable recurring definition, including binary payload, handler, policy, grace, cursor, pause state, revision and recurrence phase. It rejects stale plans after pause/resume and confirms distinct old/new occurrences survive replacement. The new negative control failed on the missing scenario before it was implemented; 35 injected wrong responses now produce their intended failures. In total 179 injected responses are covered. An additional positive control accepts reconstructed schedules with the same absolute occurrences represented in other timezones.
- PHP 8.4.24 standalone: 160 named scenarios, zero failures or runtime diagnostics; all 79 PHP files passed lint. No core runtime behavior, dependency, mutation exclusion or quality threshold changed. The new sample verifies observable behavior at selected instants; it does not prove arbitrary codec equivalence. The latest full MSI and coverage require this commit's own CI.


## Cross-occurrence ownership and capacity recovery audit

- Commit `b172fdf0bbb67bd1bce46a9f4e043cdcc7fd65e6` passed [CI run 47520621498](https://github.com/componenta/scheduler/actions/runs/47520621498): 160 PHPUnit scenarios, all three platform jobs, PHPStan max, PHPBench smoke and 1064/1075 executable lines (98.9767%). The fourth full [Infection run 47519518735](https://github.com/componenta/scheduler/actions/runs/47519518735) generated 2061 mutations, killed 1831, left 188 covered escapes and 8 uncovered, with 34 timeouts (MSI 88.84%). The fifth full [Infection run 47520621470](https://github.com/componenta/scheduler/actions/runs/47520621470) generated 2214 mutations, killed 1944, left 228 covered escapes and 8 uncovered, with 34 timeouts (MSI 87.80%). The expanded conformance source increased the mutation universe. The required 90% gate is not met; no exclusions or threshold changes were made.
- Reviewed the survivor diffs. Changes to equivalent comparison boundaries, internal batch/window sizes or opaque token encodings need separate equivalence analysis; they are not automatically defects or excluded mutants. The timeout count alone does not establish whether an individual mutant loops or simply exceeds the runner budget.
- Added a portable cross-occurrence lease scenario with two live acquisitions. It rejects a token transplanted onto a different occurrence, verifies no change in availability, accepts an old/altered view of a live acquisition but returns the authoritative deadline, attempt and occurrence, and rejects an invented future deadline after expiry. Extended the bounded profile to reject cross-occurrence failure identities and to restore the authoritative payload after redrive. The capacity profile now checks the full recovered snapshot rather than only the task ID or scheduled instant, and observes an empty outbox after the smaller batch is settled. Invalid renewals beyond the upper lease bound are also tested.
- The MemoryStore implementation already satisfies these contracts; no runtime behavior change was needed. Expanded the fault injection controls from 179 to 208 faulty responses. The initial local run exposed an outdated fault-injection ordinal in the extended failure page scenario; corrected it and verified that all controls observe the intended faulty response and diagnostic. Replayed 15 deliberately selected modifications to the store or conformance checks in isolation, restoring the original bytes after each. All were detected without timeouts. This is not a full MSI estimate.
- PHP 8.4.24 standalone: 162 named scenarios, zero failures or runtime diagnostics; all 79 PHP source, test, script and benchmark files passed syntax checking. Composer/PHPUnit/PHPStan, coverage and Infection are not available in this local runtime. The published commit has its own CI and full mutation gate.


## Shared union graph audit

- Commit `84fd34831dbe7df83a8b2effbce1e49a61492bee` passed [CI run 47525497542](https://github.com/componenta/scheduler/actions/runs/47525497542): 162 PHPUnit scenarios, all three platform jobs, PHPStan max, PHPBench smoke and 1107/1118 executable lines (99.0161%). Its sixth full Infection run was still in progress at the time of this audit.
- Reproduced exponential repeated evaluation of shared nested union nodes: a depth-18 union with only 18 distinct composite objects and one leaf performed 262,144 identical leaf lookups. The result was correct, but the cost scaled with the expanded tree rather than the actual graph.
- Replaced recursive union expansion with an iterative per-query traversal and object-identity deduplication. No persistent lookup cache or change to the original direct members. Non-union decorators remain opaque. Added three scenarios covering a deep shared graph, an independent finite-set union oracle including a bounded decorator, and first-encounter exception propagation. Two scenarios failed before the fix. All pass afterward, with the depth-18 probe making one leaf lookup. Added two PHPBench subjects; see `performance.md` for the measured trade-off on flat unions.
- Local PHP 8.4.24 standalone: 165 scenarios, zero failures or runtime diagnostics. All 80 PHP source, test, script and benchmark files passed syntax checking. Composer/PHPUnit/PHPStan, coverage and full Infection results for this change require CI. No dependency, mutation exclusion or quality threshold changed.

## Mixed composition graph audit

- Previous commit cb7be45c067bf4f2f4a10fbfe7811b94cb746ec9 passed
  [CI run 47526490354](https://github.com/componenta/scheduler/actions/runs/47526490354)
  with 165 scenarios and 1118/1129 executable lines (99.0257%). The sixth
  Infection run (against 84fd348) finished with 2049/2342 killed mutants,
  251 escapes, 8 uncovered and 34 timeouts (MSI 87.49%). The 90% gate is
  still unmet.
- Reproduced repeated evaluation on the published calendar-class bytes:
  mixed depth-12 composition made 4096 identical leaf queries. Five new
  scenarios exercise memoization of exhausted results, distinct effective
  cursors, 3360 finite-set next/previous query pairs, interleaved Fibers,
  exception identity and a 5000-node unary chain. Three scenarios failed
  before the fix. All pass with the query-local iterative engine.
- Five hand-selected modifications to the new engine (null caching,
  effective cursor key, bounds and direction) were detected by focused
  fail-fast runs after adding exact boundary assertions. This is not a
  full Infection result. Original bytes restored after each probe.
- The current sandbox was restored from saved copies. The calendar source
  blob IDs were compared with main, and the changed implementation and
  five new scenarios were tested. The available local suite (152 previous
  scenarios plus five new) passed with zero failures and diagnostics;
  the entire current main test suite and PHPStan, Composer and new
  coverage/mutation results require CI. The quality targets and mutation
  configuration have not been weakened.

## Composition resource budget audit

- Commit `0ca099ae51a6e4c4c6dbfbea6ea04203eaee2bb8` passed
  [CI run 47553845931](https://github.com/componenta/scheduler/actions/runs/47553845931):
  170 PHPUnit scenarios, three platform jobs, PHPStan max, PHPBench and
  1131/1142 executable lines (99.0368%). Its
  [Infection run 47553845925](https://github.com/componenta/scheduler/actions/runs/47553845925)
  produced 2397 mutations, of which 2089 were killed, 257 escaped, 8 were
  uncovered and 39 timed out. MSI 87.32%; the 90% gate is not met.
- Reproduced exhaustion of PHP's 48 MiB memory limit in a relatively small
  shared composition with many distinct effective query seconds. Added a
  fixed 65,536-node-request and 8,192-active-composition-level budget, with
  explicit SearchLimitException on exhaustion. The single-wrapper fast
  path remains intrinsically bounded. No partial result or shared state.
  The same memory-limited probe now terminates with the exception.
- Added three scenarios before implementation: exact request boundary
  including memo hits and reset across calls, exact depth boundary in
  both directions, and registration/planning failure without state or
  outbox mutation followed by successful recovery. All three failed
  before the fix and pass afterward. Six selected guard mutations
  (one-off bounds and removed guards) were detected without timeouts.
- Reconstructed the local sandbox from saved copies; the original
  composition source and prior mixed-graph tests were verified against
  the published blob IDs. Local PHP 8.4.24: 160 available scenarios,
  including all five previous mixed-graph scenarios and three new ones,
  zero failures/diagnostics; 81 available PHP files linted. The entire
  current suite, Composer, PHPStan, coverage and full Infection require
  CI on this commit. No mutation exclusions or lowered thresholds.

## Counter exhaustion and eighth mutation report

- Commit ae1f7a93e1e1167f4fa447a2f13cc173434edc1a passed
  [CI run 47581174219](https://github.com/componenta/scheduler/actions/runs/47581174219):
  173 PHPUnit scenarios, all three platform jobs, PHPStan max, PHPBench and
  1136/1147 executable lines (99.0410%). The
  [eighth Infection run](https://github.com/componenta/scheduler/actions/runs/47581174198)
  reports 2405 generated mutants, 2101 killed, 255 escaped, 8 uncovered,
  37 timed out and 4 errored (MSI 87.53%, covered-code MSI 87.82%).
  The 90% gates are not met.
- Inspection of the detailed mutation artifact found 137 of the 255
  escapes in StoreConformance, 51 in CronSchedule, 20 in IndexedMinHeap,
  20 in MemoryStore and 27 elsewhere. The 37 timeouts mutate progress
  conditions in cron searches, binary searches, graph evaluation or heap
  and readiness operations. They remain failures to detect under the
  configured conservative policy; no timeout was reclassified as killed.
- Added three reference-adapter regression scenarios for revision and
  acquisition-counter exhaustion. Test setup accelerates otherwise
  impractical counters using Reflection while preserving the cursor,
  eligibility and counter invariants. All operations and assertions
  after setup use public methods. The final representable values remain
  usable, failed increments do not change authoritative snapshots,
  index membership or outbox contents, and preparation of failed-entry
  quarantine does not commit when the next acquisition overflows.
- Replayed seven selected mutations of MemoryStore independently
  (counter conjunction, three sequence changes, two revision guard
  changes and premature quarantine). All seven were detected without
  timeout; the original blob was restored. These targeted results are
  not a replacement for full Infection.
- The available local PHP 8.4.24 suite contained 157 recovered scenarios
  plus the three new tests: 160/160 passed with no runtime diagnostics;
  all 81 available PHP files linted. The tested MemoryStore and
  CompositionSearch blobs matched main. The complete 176-scenario
  checkout, Composer, PHPStan, coverage and full Infection are CI gates.
  No runtime code, dependency, mutation exclusion or quality threshold
  was changed in this iteration.

## Planning failure isolation

- Added seven focused scenarios covering default exception identity, continuing
  after planning failure, conditional pause and subsequent progress, foreign
  and stale snapshots, a real Fiber race, counter exhaustion during recovery,
  and an uncertain commit response. The initial focused run passed the old
  default behavior and failed the five new capability scenarios; after
  implementation and the additional double-failure scenario, all seven pass.
- Local PHP 8.4.24: 159 available scenarios (152 recovered plus seven new),
  zero failures or runtime diagnostics; source and test PHP lint passed.
  The local checkout does not contain every latest test; the full current
  183-scenario suite, Composer, PHPStan and coverage are CI gates.
- No existing storage port is extended with a required new method. The
  conditional pause capability is opt-in. The default remains fail-fast;
  a separate durable quarantine status is intentionally not simulated by
  pause. No mutation exclusions or lowered thresholds.

## Configurable composition limits

- The planning-isolation commit passed CI run 47706865545 on all three platforms:
  183 PHPUnit scenarios and 1158/1167 executable lines (99.2288%).
- Six new scenarios cover exact configurable boundaries, nested budget
  tightening (including prior depth and requests), trusted unlimited mode,
  large materialized collections, the fast-path default limit across 65535
  exclusions, and bounded iterable collection before normalization. The first
  five failed on the recovered baseline and passed after implementation.
- Local PHP 8.4.24: 165 available scenarios passed without diagnostics, including
  the seven planning-failure cases and six new search-limit cases. Source,
  tests, scripts and benchmark syntax checks passed. The full current 189-case
  suite requires its own CI result. No lowered mutation thresholds or exclusions.

## Configurable planning and storage limits

- Three new focused scenarios cover enlarged planning batches, independent
  adapter ceilings with atomic capacity rejection, and disabled policy/count
  caps. They failed before implementation. All pass after implementation,
  including 10,001 registrations, 10,001 retirements and 10,001 staged,
  claimed and acknowledged occurrences. Tombstones still prevent ID reuse.
- Local PHP 8.4.24: 168 available scenarios, zero failures or diagnostics;
  syntax checks passed. Full current 192-case suite requires CI.
- The default planner and adapter ceilings remain 1,000; all tick requests
  must be finite positive integers. SchedulePlan validates structural
  invariants; operational caps belong to Planner and the adapter. No
  mutation exclusions or lowered thresholds.

## Configurable delivery and payload limits

- Five scenarios failed before the new configuration was implemented. All
  pass afterward, covering independent lease/delay ceilings, exact long
  fractional deadlines, epoch arithmetic with disabled policy caps, long
  publication retry delays and large binary payloads. Default conformance
  bounds remain unchanged. No mutation exclusions or lowered thresholds.
- Local PHP 8.4.24: 173 available scenarios passed without diagnostics;
  source, tests, scripts and benchmark syntax checks passed. The full
  current 197-case suite requires CI.

## Configurable cron search horizon

- Three focused scenarios cover inclusive forward/backward boundaries,
  factory forwarding, actual exhaustion versus a bounded search failure,
  unbounded search across more than 400 years and huge horizon arithmetic.
  All three failed before implementation and pass afterward.
- Local PHP 8.4.24: 176 available scenarios, zero failures or runtime
  diagnostics; syntax checks passed. The full current 200-case suite
  requires CI. The previous default 400-year horizon remains unchanged;
  disabling the policy cap does not extend the supported epoch.

## Configurable-policy follow-up audit

- Commit d44ef7347dd82fc28b855aa725a45b9e0f41c9dd passed
  [CI run 47708490566](https://github.com/componenta/scheduler/actions/runs/47708490566):
  200 scenarios, Linux PHP 8.4/8.5 and Windows PHP 8.4, PHPStan max,
  PHPBench smoke and 1213/1223 executable lines (99.1823%). Its full
  Infection result was still pending at the start of this audit.
- Added an optional portable conditional-pause profile. Two scenarios
  cover successful compare-and-set, unchanged cursor/definition and
  staged work, stale plans before and after resume, and distinct
  authorities plus retired/exhausted snapshots. Four deliberately
  incorrect adapter behaviors are rejected with the expected diagnostics.
- Added a policy interaction test: a real composition request limit
  allows registration, then fails during planning as a previously
  pruned branch becomes eligible. FailFast propagates, Continue reports
  without changing the snapshot, PauseFailed conditionally pauses, and
  unaffected work is staged only under the continuation policies.
- The available local PHP 8.4.24 suite (176 recovered scenarios plus
  five new) passed 181/181, with zero runtime diagnostics; 95 available
  PHP files passed lint. All 19 changed runtime implementation blob IDs
  were checked against the published base. The restored local copy has
  an older version of the pre-existing conformance cases and lacks
  some previously published tests; the new profile and its test
  interactions were tested locally, and the complete 205-scenario
  checkout requires CI. No scheduler runtime logic, dependencies or
  quality thresholds changed.

## Failure pagination follow-up

- Base bac3078d3ce940473519550076d254a3e72c85f9 passed
  [CI run 47710738351](https://github.com/componenta/scheduler/actions/runs/47710738351):
  205 scenarios, three platform configurations, PHPStan max, PHPBench and
  1280/1292 executable lines (99.0712%).
  [Infection run 47710738421](https://github.com/componenta/scheduler/actions/runs/47710738421):
  2741 generated, 2386 killed, 310 escaped, 7 uncovered, 34 timed out,
  4 errored; MSI 87.19%. Both 90% mutation gates remain unmet.
- Removed repeated full sorting and prefix scans from unchanged failure
  membership. The derived sorted key list is invalidated on every successful
  membership transition. A regression scenario uses an independent
  sort/filter/slice model over 257 occurrences, all their IDs, absent
  cursors and binary strings, and reads between discard, redrive and
  subsequent quarantine operations. Existing failure snapshots are retained
  and generation fencing is unchanged.
- Ten selected modifications (three missing invalidations, reversed order,
  inclusive/reversed cursor, larger/smaller limit and wrong slice offsets)
  were independently detected by the new test without timeout. Original
  bytes were restored after each probe. This is not a full MSI estimate.
- Ran the available restored PHP 8.4.24 standalone suite: 182 scenarios,
  zero failures or runtime diagnostics; 95 available PHP files linted.
  The original MemoryStore blob matches the published base; the local
  restored checkout still lacks some previously published tests and has
  an older conformance helper. Full current 206-case validation and
  mutation metrics require CI. See performance.md for measured scans
  and the new standalone benchmark. No API, dependencies, mutation
  configuration or thresholds changed.

## Quarantine maintenance budget follow-up

- Base 23da832c34a53937f332ed83e8c1d8d01fe58def passed
  [CI run 47807155547](https://github.com/componenta/scheduler/actions/runs/47807155547):
  206 scenarios, three platform configurations, PHPStan max, PHPBench and
  1291/1303 executable lines (99.0790%). Its full Infection run was still
  in progress when this audit began.
- Added an opt-in positive quarantine preparation limit per MemoryStore
  claim. Default null retains the previous behavior. Maintenance may return
  null with eligible work remaining; a fresh item immediately after a
  full prefix is still claimable atomically with the prefix.
- Three new scenarios first failed before the option existed, then passed.
  They verify bounded progress, order, publisher Idle/Published results,
  capacity accounting, generation fencing after redrive, exact budget
  followed by a fresh claim, rollback when deadline arithmetic fails,
  invalid limits, unlimited behavior and delayed-release/expiry boundaries.
  Seven independently injected modifications of the new guard or
  termination behavior were detected without timeouts; original bytes
  restored after each probe.
- Local PHP 8.4.24 standalone: 185 available scenarios, zero failures
  or diagnostics; 97 available PHP files linted. Four public-API benchmark
  runs each preserved 30,000 occurrence IDs. See performance.md for measured
  per-poll work and limitations. The restored local checkout lacks some
  previously published tests, so full 209-case validation and current
  mutation/coverage metrics require CI. No dependency, mutation exclusions
  or quality threshold changed.

## Readiness promotion budget audit

- Base 40fad704fd2b075df889956a40bd0d909702e302 passed
  [CI run 47810819894](https://github.com/componenta/scheduler/actions/runs/47810819894):
  209 scenarios, all three platform configurations, PHPStan max, PHPBench
  smoke and 1295/1307 executable lines (99.0819%). Its mutation run was
  still in progress when this audit began.
- Added an opt-in promotion budget independent of the quarantine budget.
  The default retains eager promotion. A partial promotion cannot expose
  an incorrectly ordered prefix; no occurrence is settled or acquired
  before the order is complete. Completed derived index work is retained.
  Explicitly documented the latency/progress trade-off and the possibility
  of deferred delivery under sustained expiry influx.
- Four regression scenarios cover exact budget boundaries, different
  deadline and rotation orders, mutation of index membership between
  partial polls, clock rollback and stale fencing, combined budgets,
  redrive and a 5,000-operation independent readiness model. Three of
  these scenarios failed before implementation. All four passed after.
- Seven independently applied guard/counter/watermark modifications
  were detected by focused tests without timeouts; original bytes were
  restored. Local PHP 8.4.24: 189 available standalone scenarios, zero
  failures or diagnostics; 98 available PHP files linted. The restored
  local checkout lacks some earlier tests; full 213-case validation,
  PHPStan and current mutation/coverage metrics require CI.
- Reproducible mass-expiry benchmark extended with an independent promotion
  budget. Six 30,000-entry expiry runs and a released-entry run retained
  every failure identity. No dependency, mutation exclusion or quality
  threshold changed.

## Ordered promotion progress audit

- Base c2eca21842b9236a0b0c1ce16004f53a00bdf7ac passed
  [CI run 47812277646](https://github.com/componenta/scheduler/actions/runs/47812277646):
  213 PHPUnit scenarios, all three platform configurations, PHPStan max,
  PHPBench and 1302/1314 executable lines (99.0868%). The latest completed
  earlier [Infection run 47807155540](https://github.com/componenta/scheduler/actions/runs/47807155540)
  produced 2749 mutants, 2389 killed, 312 escaped, 7 uncovered,
  4 errored and 37 timed out (MSI 87.05%). The 90% gates are not met.
- Two public-API regressions reproduced the bounded promotion barrier:
  an eligible acquisition was blocked by incomplete promotion, including
  with additional expiries on every poll. Replaced only the finite-budget
  waiting structure with an augmented AVL tree and exposed a provably
  ordered ready prefix. Kept the default eager deadline-heap path and the
  configured promotion/quarantine count budgets. Avoided redundant index
  lookups when rotating an acquired entry.
- Added four named regression cases and revised the previous four
  promotion cases for the stronger progress contract. The 5,000-operation
  independent index model compares the exact safe prefix, not merely
  nonempty/full pages. The new 20,000-operation tree model checks
  earliest eligible order and deadlines, plus balance, strict ordering,
  subtree minima and node count through controlled invariant inspection.
  Tested waiting/ready ordinal rebasing near PHP_INT_MAX.
- Nine individually injected changes (left boundary, subtree minima,
  balance, successor deadline, refresh, unsafe prefix, missing decrement
  and lost rebase entry) were detected by focused cases without timeout.
  Original source restored. This is not a full Infection result.
- Restored local PHP 8.4.24 checkout: 193 available scenarios, zero
  failures/diagnostics; 102 PHP files linted. Published baseline blobs
  for the changed implementation, promotion tests and benchmark match
  the local baseline. The restored checkout lacks some earlier published
  tests; the complete 217-case checkout, PHPStan, coverage and full
  Infection remain CI checks. The measured progress, throughput and
  insertion-cost trade-off are recorded in performance.md. No dependency,
  mutation exclusion or quality threshold changed.

## Waiting-order static analysis follow-up

- CI run 47815132502 for 9741c4468e4264e87f36da37591b07cad126caa1
  passed all 217 PHPUnit scenarios but failed PHPStan on eight redundant
  nullsafe accesses on the left of null coalescing in the AVL implementation.
  Coverage and benchmark steps did not run in that CI job.
- Replaced those eight accesses with ordinary property access under `??`,
  which already handles null children. No balance, deadline, rotation,
  or promotion algorithm changed. No suppressions or analysis configuration
  changes. Verified original local blobs against the published versions,
  linted both edited files and reran all 193 available local scenarios on
  PHP 8.4.24 (zero failures, zero diagnostics). Full current-suite and
  PHPStan confirmation require the new CI run.

## Public readiness equivalence check

- Commit e69b434cf55754f635124610b1af8fdb0973f977 passed
  [CI run 47816416078](https://github.com/componenta/scheduler/actions/runs/47816416078):
  217 scenarios, all three platform configurations, PHPStan max, PHPBench
  smoke and 1402/1414 executable lines (99.1513%). The static-analysis
  correction did not change scheduling semantics.
- Added a deterministic public-API differential trace comparing eager
  readiness and two finite promotion budgets (1 and 7), with no attempt
  or quarantine ceiling. All three stores execute the same 6,000 mixed
  operations plus initial mass acquisition and final drain. Compare exact
  occurrence transport values, acquisition count, microsecond deadline,
  and acknowledgement/release/renewal outcomes. Each authority uses its
  own opaque lease tokens. Clock steps include rollback and exact lease
  boundaries. Check pending and failed counts throughout, and require
  complete ordered drain. This complements the independent tree/map
  models, rather than treating the eager implementation as a proof of
  correctness on its own.
- Local PHP 8.4.24: 194 available standalone scenarios, zero failures or
  diagnostics; 103 PHP files linted. The local checkout lacks some earlier
  tests; full 218-case validation requires CI.
- Mutation run 47812277838 on c2eca21842b9236a0b0c1ce16004f53a00bdf7ac:
  2775 generated, 2416 killed, 311 escaped, 7 uncovered, 4 errors and
  37 timeouts, MSI 87.21%. The subsequent AVL mutation run was still
  executing at the time of this check. Both 90% gates remain in force.

## Policy boundaries and bounded recovery oracle

- Commit a5c30f70cacdc38a05a09497cc7731af075aa4c6 passed
  [CI run 47817354205](https://github.com/componenta/scheduler/actions/runs/47817354205):
  218 scenarios, all three platform configurations, PHPStan max, PHPBench
  smoke and 1402/1414 executable lines (99.1513%).
- Added three focused boundary scenarios derived from actual escaped
  production mutants in run 47812277838: smallest and largest supported
  finite policies; nested budgets through all built-in wrapper types;
  negative local day arithmetic at the epoch, using fixed offsets with
  seconds and offsets exceeding one day. The latter compares 2,892
  next/previous pairs against an independent minute-set oracle.
  All fourteen selected changes were individually detected, including
  six invalid endpoint rejections, five opaque-leaf/fast-path mistakes
  and three negative-day arithmetic errors.
- Added a public state-machine oracle for combined maintenance budgets:
  4,000 mixed operations each for unlimited, 1/1 and 7/3 promotion and
  quarantine policies, with bounded attempts and shared capacity. The
  model uses insertion order rather than the implementation's indexes.
  Checks include exact eligible prefix, required progress, unique
  acquisition and failure generations, fractional lease expiry, rollback,
  capacity rejection, retirement, redrive, discard, page order and full
  drain. Seven additional independently applied index/ownership/maintenance
  modifications were detected without timeouts. Original source bytes
  restored after every probe; these probes are not an Infection MSI estimate.
- Local PHP 8.4.24: 198 available scenarios, zero failures or runtime
  diagnostics, 105 PHP files linted. The restored checkout lacks some
  earlier published tests, so full 222-case validation requires CI.
  No runtime source, public contract, dependency, threshold or mutation
  exclusion changed. At audit start the two newest mutation runs were
  still in progress; the last completed MSI was 87.21%, below 90%.

## Epoch clipping and invalid clock recovery

- Commit d8f8808f262947cf0ed446ff85f23c7413423a11 passed
  [CI run 47820395452](https://github.com/componenta/scheduler/actions/runs/47820395452):
  222 named scenarios on all three platforms, PHPStan max, PHPBench smoke,
  and 1402/1414 executable lines (99.1513%). Infection run 47817354271
  on a5c30f70 finished at 2535/2908 killed (87.31% MSI), with 319 escapes,
  7 uncovered, 4 errors and 43 timeouts. Neither mutation threshold
  is lowered.
- Added exact one- and two-day horizon checks near both ends of the
  supported epoch, for all eight gap/fold policy combinations, including
  fixed second-level offsets. A finite horizon with a remainder of one
  or more seconds must not be silently extended to the domain boundary;
  a clipped horizon must never return an occurrence outside the epoch.
  All three selected escaped mutations of the horizon-clipping
  arithmetic (comparison and day-length divisor) were detected in
  isolation; original source bytes were restored.
- Added out-of-domain clock sample recovery checks in eager and bounded
  maintenance modes. Invalid samples at both integer extremes and both
  immediate domain boundaries cannot advance a due schedule, settle or
  extend an existing lease, acquire another occurrence or quarantine
  work. The previous valid ownership and time observation remain usable.
  This exercises the public invalid-input contract, not a contrived
  DateRangeError from an unsupported 32-bit runtime.
- Local PHP 8.4.24 standalone: 200 available cases, zero failures or
  diagnostics, 105 PHP files linted. The restored checkout does not
  include all previously published cases; full 224-case validation is
  delegated to CI. No production source, dependency or quality gate
  changed in this iteration.

## Complete checkout recovery and nonadjacent acquisition fencing

- Commit 1871604120690d79a82ef73308a4cf44d147c5a0 passed
  [CI run 47822277812](https://github.com/componenta/scheduler/actions/runs/47822277812):
  224 scenarios on all three platforms, PHPStan max, PHPBench smoke and
  1402/1414 executable lines (99.1513%). Infection run 47820395568
  on d8f8808 finished at 2548/2908 killed (87.76% MSI), with 306
  escapes, 7 uncovered, 4 errors and 43 timeouts.
- Restored the six missing test files and current conformance helper,
  interface documentation and suite. Compared all 104 PHP blobs in src
  and tests with the published tree. The full standalone 224-case suite
  passed on PHP 8.4.24. Composer and the DOM/coverage extensions are not
  present in this sandbox; the separate local coverage-gate fixture
  could not run for that reason. CI remains authoritative for static
  analysis and coverage.
- A stateful deliberately broken outbox adapter exposing two alternating
  tokens per occurrence passed all 8 previous core and both bounded
  conformance cases. Independently reproduced a stale first token
  acknowledging the third acquisition. Added a third-acquisition scenario
  and strengthened the redrive trace to check every previous token and
  reject stale renewal, release and acknowledgement. The same broken
  adapter now fails with the intended token-reuse diagnostics in both
  profiles. Added 32 targeted faulty responses with diagnostic checks.
  The reference MemoryStore already satisfies these guarantees; only
  the portable testing helper and its tests changed.
- Full local standalone suite after the change: 227 cases, zero failures
  or runtime diagnostics. No dependency, mutation exclusion or quality
  threshold changed. Both 90% mutation gates remain in force.


## Quality gates reached and final contract checks

- Commit 9a28e577cc1cf9b67b971e8c878e1a1695ac4846 passed
  [CI run 47877748539](https://github.com/componenta/scheduler/actions/runs/47877748539):
  263 named scenarios, zero standalone failures or diagnostics, all three
  platform configurations, PHPStan max, 18 PHPBench smoke subjects and
  1537/1547 executable lines (99.3536%).
- [Infection run 47877748439](https://github.com/componenta/scheduler/actions/runs/47877748439)
  passed both mutation gates. The retained JSON report records 3188 generated,
  2867 killed by tests, 265 escaped, 7 uncovered, 4 errors and 45 timeouts;
  MSI 90.06%, covered-code MSI 90.25%, mutation code coverage 99.78%.
  Infection's reported MSI includes the four errored mutants as detected;
  the strict test-killed fraction alone is 2867/3188 (89.93%). All timeouts
  remain escaped under the configured policy. No threshold or exclusion changed.
- Reviewed the timeout diffs: they affect search progression, cron field
  enumeration, binary search, heap/AVL traversal, promotion and capacity
  recovery. They occur in mutated code, not in the successful unmodified
  suite. Some invalid recursive mutants can also exhaust the worker.
  The default log does not retain details of the four errored mutants;
  a diagnostic run with `--log-verbosity=all` and, if necessary, `--debug`
  is required to classify those individually. No assumption that they
  are infrastructure errors is made.
- Independently recovered all 66 PHP source files from the exact successful
  coverage artifact and compared a digest of their sorted Git blob-SHA/path
  manifest with the published tree. PHP 8.4.24 lint passed for all 66 files.
  A separate finite-set model, seeded with 1261207, built 400 shared schedule
  graphs (16000 nodes) from date lists, one-shot/interval schedules, unions,
  bounds, exclusions and unlimited policy wrappers. It compared 408000
  next/previous queries (including fractional observations) with zero
  discrepancies.
- Added two public-contract scenarios for the original TickReport constructor
  defaults and valid lease-clock observations surviving failed deadline
  arithmetic without partially quarantining work. Focused local PHP 8.4.24
  checks passed, including eager and bounded maintenance. Both escaped
  deferred-default mutations and two independently introduced errors
  (premature quarantine and decreasing lease time) were individually
  detected; all source bytes were restored. This is focused mutation
  sensitivity evidence, not a new complete Infection measurement.
- Runtime implementation, public signatures, dependencies and quality gates
  are unchanged. Full verification of the new test revision remains with CI;
  local Composer and coverage extensions are unavailable. Distributed
  storage and real restart durability remain outside this reference
  adapter's verified scope.


## Post-isolation mutation review

- Commit ce5f5578c74c12e4137134c317f2d131141ade5b passed
  [CI run 47895336015](https://github.com/componenta/scheduler/actions/runs/47895336015):
  274 cases, zero standalone failures or diagnostics, three platforms,
  cold-autoload regression, PHPStan max, 18 benchmark smoke subjects,
  and 1611/1622 executable lines (99.3218%).
- [Infection run 47895335874](https://github.com/componenta/scheduler/actions/runs/47895335874)
  failed its unchanged gates: 3360 generated, 2981 killed, 319 escaped,
  11 uncovered, 4 errors, 45 timeouts, MSI 88.84%, covered MSI 89.13%.
  The detailed error report identifies four mutations of the composition-node
  dispatch predicate. They terminate the mutated test process without a normal
  PHPUnit result; their precise termination mechanism is not established by
  that report.
- Independently recovered all 66 PHP source files from the exact successful
  coverage artifact and compared their Git blob-SHA/path manifest digest
  (a8c8bce81b51bca6) with the published tree. Added two scenarios checking
  restoration of the caller's GC setting around conditional pause and lease
  settlement (including rejected/throwing operations), and a Fiber-interleaved
  clock observation. Two additional scenarios corrupt public bounded-profile
  metadata, stale settlement responses, and observations exactly at the
  former lease deadline. The four named tests passed on PHP 8.4.24 with a
  local standalone harness using the source files and equivalent test
  fixture helpers; Composer/PHPUnit are unavailable locally.
- Individually applied 61 previously escaped mutations from the retained
  detailed log. The focused tests detected 40 (all eight checked GC
  restoration mutations and 32 mutations of portable bounded observations).
  Remaining 21 were not detected by these focused tests. Restored source
  bytes after every mutation and reran the four tests successfully. This
  is not a new complete MSI measurement. No source, dependency, timeout
  classification, mutator exclusion or threshold is changed in this revision.


## Post-isolation quality gates and due-page conformance

- Commit 6d9ea725165365baaefef233398c680c8c197182 passed
  [CI run 47909724882](https://github.com/componenta/scheduler/actions/runs/47909724882):
  278 scenarios, zero standalone failures or diagnostics, three platforms,
  cold-autoload regression, PHPStan max, 18 benchmark smoke subjects,
  and 1611/1622 executable lines (99.3218%).
- [Infection run 47909724751](https://github.com/componenta/scheduler/actions/runs/47909724751)
  passed both unchanged gates: 3360 generated, 3021 killed by tests,
  279 escaped, 11 uncovered, 4 errors, 45 timeouts, MSI 90.03%,
  covered-code MSI 90.33%. The strict test-killed fraction is 89.91%.
  The 40 additional detected mutations are confirmed by the full run.
- Recovered all 66 PHP source files from the ce5f557 coverage artifact;
  their Git blob-SHA/path manifest digest (a8c8bce81b51bca6) matches the
  6d9ea72 tree. All 66 source files passed PHP 8.4.24 lint.
- The previous due-order conformance scenario did not observe selection
  after resume or at the future cursor. Six deliberately faulty public
  adapter observations therefore went unexercised. Strengthened the
  existing scenario to check resumed selection, the last microsecond
  before the future cursor, exact inclusion, chronological rather than
  global ID ordering, complete future snapshot metadata, and the bounded
  chronological prefix. The test-local fault adapter rejects all six
  bad observations with the expected diagnostics. All nine core profile
  scenarios pass on MemoryStore using a standalone PHP 8.4.24 harness
  with equivalent fixture helpers. Seven individually introduced changes
  (two future-cursor offsets and five removed checks) were detected;
  one produced an undefined-array-key diagnostic rather than a normal
  assertion failure. Restored source bytes after each experiment.
  This is focused sensitivity evidence, not a new complete MSI measurement.
  No scheduler runtime implementation, dependency, profile capacity,
  mutator exclusion or threshold is changed.


## Detailed polling adapter profile

- Commit 99c505c0b0592c697b6baf851e722cd3c14acba7 passed
  [CI run 47921626568](https://github.com/componenta/scheduler/actions/runs/47921626568):
  279 cases, zero failures or diagnostics, three platforms, cold-autoload
  regression, PHPStan max, 18 benchmark smoke subjects and 1623/1634
  executable lines (99.3268%).
- [Infection run 47921626513](https://github.com/componenta/scheduler/actions/runs/47921626513)
  passed both unchanged gates: 3397 generated, 3057 killed by tests,
  280 escaped, 11 uncovered, 4 errors, 45 timeouts. Based on these counts,
  overall MSI is 90.11%, covered-code MSI 90.40%; the strictly test-killed
  fraction is 89.99% (rounded to two decimal places).
- Recovered all 66 PHP source files from the exact successful coverage
  artifact and verified their sorted Git blob-SHA/path manifest digest
  (cebf73444e959e1e) against the published tree. All 66 passed PHP 8.4.24 lint.
- Added the optional one-quarantine-per-poll conformance profile. It tests
  mixed legacy/detailed acquisition, delay/expiry boundaries, bounded
  maintenance classification, metadata, token uniqueness through redrive,
  and invalid leases. The two positive traces pass on the real MemoryStore
  with unlimited readiness promotion and budgets 1 and 7 (6 executions).
  All 53 intentionally faulty adapter responses were rejected with the
  expected diagnostic; all 51 existing profile executions across the
  same three promotion configurations passed.
- Focused verification used PHP 8.4.24 with equivalent local fixture helpers;
  full repository PHPUnit, PHPStan and Infection are delegated to CI.
  Only portable acceptance helpers, tests and documentation change. No
  scheduling or outbox runtime behavior, dependency or quality gate changes.


## Exhausted release-delay boundary in the polling profile

- Commit 29ac076a78af767215cb4056d2e4c6d1d2460aa5 passed
  [CI run 47933524659](https://github.com/componenta/scheduler/actions/runs/47933524659):
  283 named cases, zero standalone failures or diagnostics, three platforms,
  cold-autoload regression, PHPStan max, 18 benchmark smoke subjects and
  1698/1710 executable lines (99.2982%). The mutation run for this revision
  was still in progress at the time of this check.
- The previous two detailed polling traces did not test a nonzero release
  delay on the final allowed acquisition. A negative-control adapter that
  discards the delay on its second release passes both previous traces but
  fails the added scenario because fresh acquisition quarantines the
  exhausted occurrence too early.
- The new scenario exercises the final release, unrelated fresh acquisition,
  one microsecond before delayed eligibility, both invalid lease boundaries,
  quarantine at the exact delayed instant, and retained failure metadata.
  Sixteen targeted faulty adapter interactions, including two that perform
  maintenance before throwing an invalid-argument exception, were rejected
  with the expected diagnostics.
- The local 66-source manifest digest (b732e838c3b162dc) matched the published
  29ac076 tree before the change. PHP 8.4.24 lint passed on both changed PHP
  files. All 51 existing profile executions and the three polling scenarios
  on unlimited, 1 and 7 promotion budgets (9 positive traces) passed on the
  standalone harness with equivalent fixture helpers. All original polling
  negative controls also passed. No runtime source, public interface,
  dependencies, fixture capacities or quality thresholds changed.
