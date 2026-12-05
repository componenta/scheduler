# Coverage and mutation quality gates

These are development-only tools. The runtime dependencies are unchanged.
The quality targets are thresholds, not a claim about a measurement that has
not completed. The standalone contract suite remains runnable without them.

| Gate | Scope | Target |
| --- | --- | --- |
| PHPUnit executable-line coverage | All `src`, including uncovered files and portable conformance helpers | 95% |
| Infection overall MSI | Default mutators, including uncovered code | 90% |
| Infection covered-code MSI | Mutants on covered code | 90% |

## Run and inspect

```sh
composer install --no-interaction --no-plugins --no-scripts
composer test
composer coverage
composer mutate
```

Install PCOV (line coverage) or Xdebug (with coverage mode enabled) in the PHP
CLI used for these commands. `composer coverage` runs the gate's own fixture
checks, runs PHPUnit to produce Clover and HTML reports, then compares the
exact integer counts of covered and total executable statements. It fails on
missing, malformed or empty reports; a below-threshold report exits 1 and an
invalid report/argument exits 2. Uncovered statement line numbers are printed
for each file. No production source annotations are excluded from coverage.
The command `composer coverage:check` checks the existing `coverage.xml`;
regenerate it before making a claim about changed source. CI uploads
`coverage.xml` and `coverage-html/` even if the threshold fails.

Infection uses `infection.json5.dist`, the default mutator profile, and
`--with-uncovered` so missing coverage is not silently removed from the
mutation universe. The configuration has no source or mutator exclusions.
`--only-covering-test-cases` narrows the executed tests to those covering each
mutated line. A timed-out mutant counts as escaped, not killed. The workflow
retains its detailed, summary and per-mutator reports. Inspect actual escaped
mutants and errors before asserting the target has been met. For an escaped
mutant with different observable behavior, add a public-contract regression;
for a genuinely equivalent mutation, record the equivalence argument before
considering an exclusion. Never weaken the target or exclude an entire source
file merely to get a green result. A sample of hand-selected mutants is not
an Infection MSI measurement.

The normal CI matrix collects coverage on Linux/PHP 8.4 only. Mutation testing
runs on changes to its own configuration/workflow, mutation-focused tests
(`tests/mutation-*.php`), conformance tests or the portable conformance
helpers, changes to the composition engine or graph tests, or by `workflow_dispatch` from the Actions tab. The job has a 90-minute upper time budget; cancellation,
missing artifacts and incomplete execution are not valid quality evidence.
The workflow avoids scheduling a full mutation run on every ordinary commit.

References: [PHPUnit coverage metrics](https://docs.phpunit.de/en/12.5/code-coverage.html),
[Infection CLI and MSI](https://infection.github.io/guide/command-line-options.html),
[Infection configuration](https://infection.github.io/guide/usage.html).
