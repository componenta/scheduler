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

The counts above are query pairs/traces, not PHPUnit test counts, coverage or
mutation scores. Minute-oracle zones use modern whole-minute offsets; separate
explicit cases cover historical second offsets, a date-line gap and a half-hour
DST fold. The model tests are finite sampled evidence, not proof for all inputs.

## Release gates not executed locally

- Composer dependency solve/install, PHPUnit, PHPStan, code-style tool.
- PHP 8.5, Windows, alternate tzdb versions, real database/broker concurrency.
- Coverage and mutation testing. No percentage is asserted.
- Stable publication/release, durable store and actual queue/CQRS integration.

Composer was not installed in the runtime and external DNS for getcomposer.org
failed. A GitHub workflow is included but has not run. The standalone tests do
not substitute for the release gates. The package is a working core preview,
not a verified production distributed scheduler.
