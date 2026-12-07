# Adapter conformance

The optional `Componenta\Scheduler\Testing` namespace provides runner-independent
acceptance scenarios. It ships with the package (not only `autoload-dev`) so
another Composer library can use it without PHPUnit or a copy of the core tests.
It does not add a runtime dependency or automatically run any tests.

Each named closure creates its own isolated fixture. The fixture provides the
schedule and outbox ports of the **same authority** and a callback that controls
that authority's time, not merely the planner's clock. In a persistent adapter,
wire this to a test-only database clock seam; changing an unrelated PHP clock
is insufficient. Never expose a caller-controlled clock in production.
The adapter's test harness owns setup/teardown (including cleanup on failure).
For the deterministic quiescent profiles, due pages fill their limit when
possible and eligible work is returned without contention; a deployment with
concurrent writers or a bounded maintenance-only poll needs separate tests.

| Method | Fixture profile |
| --- | --- |
| `StoreConformance::coreCases($fresh)` | At least 4 registrations, 3 outbox slots, 2 tombstones, at least 3 delivery attempts (or unlimited). |
| `StoreConformance::boundedCases($fresh)` | Exactly 2 attempts per delivery cycle, room for 2 registrations and occurrences, administrative port exposed; both exhausted eligible records must be quarantinable in one poll. |
| `StoreConformance::capacityCases($fresh)` | Exactly 1 outbox slot and 1 tombstone slot, at least 2 registrations, at least 3 attempts (or unlimited). |
| `StoreConformance::conditionalPauseCases($fresh)` | Conditional pause capability, at least 2 registration and outbox slots and 1 tombstone; a second independent authority can be created within the same case. |
| `StoreConformance::pollingCases($fresh)` | Detailed polling and administrative capabilities, exactly 2 delivery attempts, 1 quarantine per poll, room for 2 registrations and occurrences, default lease/delay limits and eager acquisition of non-exhausted eligible work in quiescence. |

The optional detailed polling profile checks both `PollingOutboxStoreInterface::poll()`
and the inherited `claim()` against the same authority. A live lease and a
delayed release are not idle maintenance; neither path may acquire or
quarantine them prematurely. The final live attempt can still acknowledge.
For two simultaneously exhausted entries with a one-entry quarantine budget,
each poll must report `MaintenancePerformed` and retain exactly one new
failure, then report `Idle` when no eligible work remains. Redrive through
both acquisition methods must retain occurrence identity and use fresh tokens;
a legacy null claim must still perform its configured maintenance.
The exhausted-delay scenario checks that the final allowed acquisition can
release with a nonzero delay. Unrelated fresh work remains acquirable; neither
detailed nor legacy polling may quarantine the exhausted occurrence before
its exact release deadline. At that deadline, invalid lease durations must
be rejected without performing maintenance. A valid poll reports maintenance,
preserves the occurrence and failure metadata, and the next poll is idle.
Invalid lease durations are rejected before acquiring work.
Use this profile only with the stated fixture configuration. It does not impose
a universal quarantine limit or selection order, or require other adapters
with additional maintenance phases to use this eager profile. Run the core,
bounded (with its separate fixture configuration) and other applicable
profiles as well. This profile does not test concurrent polling or persistence.


The optional `StoreConformance::calendarCases($fresh)` profile requires one
registration, six outbox slots and a six-run batch. Run it for adapters that
support all of the built-in cron, bounded, excluded, composite and date-list
schedule definitions. A fixed UTC oracle spanning the 2026 Stockholm gap and
fold checks both lookup directions, including exact fractional boundaries,
calendar policies, deduplication of a non-transition occurrence, exclusions
and bounds after registration,
due reads, pause/resume and exhaustion. All six staged occurrences must retain
their identities and payloads. This finite profile is not a proof of arbitrary
codec equivalence or real restart durability. Negative controls independently
corrupt due-page length, stored metadata and recurrence behavior at each
lifecycle observation, publication content and settlement outcomes. Additional
controls return incorrect results at only one exact or fractional lookup
boundary, so a one-direction-only or incomplete reverse search check cannot
silently pass.

The conditional-pause profile exercises the exact observed generation and
revision, retained cursor and staged occurrences, invalidation of pre-pause
plans, and rejection of stale, foreign, paused, missing, retired and exhausted
snapshots. The second fixture must be a genuinely separate storage authority,
not a new connection to the same authority. This profile does not prove
concurrent compare-and-set atomicity; test that on real storage.

Only run optional profiles supported by the adapter. Each factory must return an
empty authority, including no tombstones, and the scenario sets its time to a
fixed UTC instant before acting. A factory must not reserve IDs shared with
other scenarios. The core suite checks the public behavior, not MemoryStore's
object identity, private indexes, acquisition rotation order or count properties.
The due-page scenario checks that resume restores selection, a second pause
removes it again, and a future record remains absent one microsecond before
its cursor but appears exactly at the cursor. The future ID sorts before
older records, so chronological ordering takes precedence over binary ID
ordering across unequal cursors. It checks the complete future snapshot and
that truncating the page preserves the chronological prefix. The required
fixture capacities and maximum page size are unchanged.
The staged occurrence is compared against the original fixture values, not just
against an earlier store response. Binary payload (including NUL and non-UTF-8
bytes), handler alias, registration/occurrence ID and exact UTC instant must
survive acknowledgement eligibility, renewal, expiry, release, quarantine,
redrive and failure-page reads. Acquisition attempts and deadlines are checked
against the fixture's controlled clock; identical task IDs alone are insufficient.

The definition round-trip scenario also verifies a recurring task's immutable
metadata, missed-run policy and grace, cursor, revision, pause state, and sampled
next/previous occurrence behavior after registration, rejected duplicate,
pause/resume, advancement and generation replacement. Both old and new staged
runs must survive with the correct definitions. Reconstructed objects and
equivalent timezone representations of schedule results are accepted; the
contract is about exact instants and recurrence behavior, not PHP class identity.
This finite sample is not a proof of equivalence for arbitrary schedule codecs.

The ownership scenario claims two distinct occurrences and verifies that
combining one occurrence ID with the other acquisition token cannot renew,
release or acknowledge either item. A current token is still valid when its
caller snapshot contains an obsolete deadline, altered attempt number or
altered occurrence content. Renewal returns the stored values; an invented
future deadline cannot revive an expired acquisition. The bounded profile
checks the same isolation for failure generation IDs, and redrive must restore
the stored occurrence rather than caller-supplied content. Capacity profiles
compare the entire recovered occurrence and check for additional unexpected
work. These are sequential conformance checks, not authorization or
cross-process isolation proofs.

Example with a real PSR-20 dependency and MemoryStore (substitute your own
adapter and authoritative clock seam):

```php
use Componenta\Scheduler\MemoryStore;
use Componenta\Scheduler\Testing\StoreConformance;
use Componenta\Scheduler\Testing\StoreFixture;
use Psr\Clock\ClockInterface;

$fresh = static function (): StoreFixture {
    $clock = new class implements ClockInterface {
        public DateTimeImmutable $time;
        public function now(): DateTimeImmutable { return $this->time; }
    };
    $store = new MemoryStore($clock);
    return new StoreFixture($store, $store, static function (DateTimeImmutable $time) use ($clock): void {
        $clock->time = $time;
    }, $store);
};

foreach (StoreConformance::coreCases($fresh) as $name => $case) {
    $case(); // throws on failure, even with zend.assertions disabled
    echo "PASS $name\n";
}
```

In PHPUnit/Pest, expose the named closures as data providers or individual test
cases, report their names on failure, and perform adapter cleanup in the normal
teardown. Use the same scenarios against a persistent adapter's public ports,
not its in-memory substitute. The bundled core runner additionally tests a
broken outbox wrapper which always acknowledges stale tokens; the portable
lease-fencing case must fail with the expected diagnostic. Additional controls
inject incorrect store responses into each portable case and check both the
specific rejection diagnostic and that the injected response was actually read.

## What these scenarios do not prove

They execute sequential traces on a controlled fixture and do not prove
transaction isolation, durable recovery, real database clock precision or
cross-process fencing. For a database adapter, additionally test competing
transactions through independent connections and processes, rollback between
cursor and outbox writes, unknown commit, restart/reopen persistence,
lease expiry against actual database time, worker/process loss after acceptance,
query plans, resource budgets and migrations. If a database cannot represent
binary payloads or exact timestamps, it must adapt the representation without
changing the public values. See [the adapter acceptance requirements](contracts.md#required-adapter-acceptance-cases).

The standard conformance fixtures use the portable default duration policy
(leases 1..604800 and release delays 0..604800 seconds). Adapters offering
other configured ceilings should additionally test exact custom boundaries,
large-duration arithmetic, and rejection without mutation using their own
profile. Transport-specific payload size limits must be tested separately.

The core profile also checks a third acquisition after both release and expiry.
Every earlier token must remain distinct from the current token and permanently
lose renewal, release and acknowledgement authority. The bounded profile checks
all four acquisitions across two delivery cycles and rejects stale operations
after redrive. Adjacent-token inequality alone is insufficient: the stateful
negative control alternates between two tokens per occurrence (ABA) and would
allow an earlier holder to settle a later acquisition.

A successful acknowledgement is also tested before and at the original lease
expiry: the acknowledged token must no longer renew, release or acknowledge,
and the occurrence must not become claimable when the former lease expires.
Negative controls cover both a false success that preserves ownership and a
false success that revokes ownership but defers the occurrence instead of
settling it. An immediate empty claim alone cannot prove terminal settlement.


The bounded profile also requires terminal discard: a discarded generation
must not redrive, discard again, or become claimable immediately or when
its former lease would expire. The last allowed acquisition is still an
ordinary live acquisition, not an exhausted failure: it must support
renewal with the same token and attempt, remain fenced through its original
deadline, and allow acknowledgement with the older snapshot of that renewed
acquisition. Successful acknowledgement must prevent both later redelivery
and quarantine. Negative controls use adapters that redrive instead of
discarding, reject renewal of the final attempt, or reject its acknowledgement.
