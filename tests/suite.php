<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use LogicException;

require_once __DIR__ . '/cases.php';
require_once __DIR__ . '/oracles.php';
require_once __DIR__ . '/lifecycle.php';
require_once __DIR__ . '/schedules.php';
require_once __DIR__ . '/dst.php';
require_once __DIR__ . '/exclusions.php';
require_once __DIR__ . '/delivery.php';
require_once __DIR__ . '/failures.php';
require_once __DIR__ . '/publication.php';
require_once __DIR__ . '/indexes.php';
require_once __DIR__ . '/outbox-index.php';
require_once __DIR__ . '/conformance.php';
require_once __DIR__ . '/guards.php';
require_once __DIR__ . '/mutation-boundaries.php';
require_once __DIR__ . '/conformance-faults.php';
require_once __DIR__ . '/calendar-oracle.php';
require_once __DIR__ . '/mutation-audit.php';
require_once __DIR__ . '/mutation-recovery.php';
require_once __DIR__ . '/composite-graph.php';
require_once __DIR__ . '/mixed-graph.php';
require_once __DIR__ . '/mutation-composition-limits.php';
require_once __DIR__ . '/mutation-overflow.php';
require_once __DIR__ . '/planning-failure.php';
require_once __DIR__ . '/mutation-search-limits.php';
require_once __DIR__ . '/mutation-planning-limits.php';
require_once __DIR__ . '/mutation-delivery-limits.php';
require_once __DIR__ . '/mutation-cron-limits.php';
require_once __DIR__ . '/conformance-conditional-pause.php';
require_once __DIR__ . '/mutation-policy-interactions.php';
require_once __DIR__ . '/mutation-failure-pagination.php';
require_once __DIR__ . '/mutation-quarantine-budget.php';
require_once __DIR__ . '/mutation-promotion-budget.php';
require_once __DIR__ . '/mutation-promotion-progress.php';
require_once __DIR__ . '/mutation-promotion-equivalence.php';
require_once __DIR__ . '/mutation-policy-boundaries.php';
require_once __DIR__ . '/mutation-bounded-recovery-model.php';
require_once __DIR__ . '/mutation-capacity-recovery.php';
require_once __DIR__ . '/mutation-detailed-poll.php';
require_once __DIR__ . '/mutation-conditional-pause-faults.php';
require_once __DIR__ . '/mutation-conformance-exact-boundaries.php';
require_once __DIR__ . '/conformance-calendar.php';
require_once __DIR__ . '/mutation-aggregate-planning-budget.php';
require_once __DIR__ . '/mutation-store-diagnostics.php';
require_once __DIR__ . '/mutation-final-contracts.php';
require_once __DIR__ . '/mutation-gc-atomicity.php';
require_once __DIR__ . '/conformance-bounded-settlement.php';
require_once __DIR__ . '/mutation-gc-restoration.php';
require_once __DIR__ . '/mutation-bounded-observations.php';
require_once __DIR__ . '/conformance-due-page.php';
require_once __DIR__ . '/conformance-polling.php';

/**
 * @param array<string, Closure(): void> ...$groups
 * @return non-empty-array<string, Closure(): void>
 */
function mergeCases(array ...$groups): array
{
    $cases = [];
    foreach ($groups as $group) {
        foreach ($group as $name => $case) {
            if (!is_string($name) || $name === '' || !$case instanceof Closure || isset($cases[$name])) {
                throw new LogicException('Invalid or duplicate contract scenario name: ' . $name);
            }
            $cases[$name] = $case;
        }
    }
    if ($cases === []) {
        throw new LogicException('Contract suite must not be empty.');
    }
    return $cases;
}

/** @return non-empty-array<string, Closure(): void> */
function suiteCases(): array
{
    return mergeCases(cases(), oracleCases(), lifecycleCases(), scheduleCases(), dstCases(), exclusionCases(), deliveryCases(), failureCases(), publicationCases(), indexCases(), outboxIndexCases(), conformanceCases(), guardCases(), mutationBoundaryCases(), conformanceFaultCases(), calendarOracleCases(), mutationAuditCases(), mutationRecoveryCases(), compositeGraphCases(), mixedGraphCases(), compositionLimitCases(), overflowCases(), planningFailureCases(), searchLimitCases(), planningLimitCases(), deliveryLimitCases(), cronLimitCases(), conditionalPauseConformanceCases(), policyInteractionCases(), failurePaginationCases(), quarantineBudgetCases(), promotionBudgetCases(), promotionProgressCases(), promotionEquivalenceCases(), policyBoundaryCases(), boundedRecoveryModelCases(), capacityRecoveryCases(), detailedPollCases(), conditionalPauseFaultCases(), conformanceExactBoundaryCases(), calendarConformanceCases(), aggregatePlanningBudgetCases(), storeDiagnosticsCases(), finalContractCases(), gcAtomicityCases(), boundedSettlementCases(), gcRestorationCases(), boundedObservationCases(), duePageConformanceCases(), pollingConformanceCases());
}
