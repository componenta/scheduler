<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase
{
    /** @return iterable<string, array{Closure(): void}> */
    public static function scenarios(): iterable
    {
        foreach (array_merge(cases(), oracleCases(), lifecycleCases(), scheduleCases(), dstCases(), exclusionCases(), deliveryCases(), failureCases(), publicationCases(), indexCases(), outboxIndexCases(), conformanceCases()) as $name => $case) {
            yield $name => [$case];
        }
    }

    /** @param Closure(): void $scenario */
    #[DataProvider('scenarios')]
    public function testContract(Closure $scenario): void
    {
        $scenario();
        self::assertTrue(true); // custom assertions throw independently of zend.assertions
    }
}
