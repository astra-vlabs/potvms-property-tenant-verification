<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\ChainActions;
use App\Services\Chain\IntegrityChecker;
use App\Services\Chain\IntegrityPanelService;
use App\Services\Chain\TamperSimulationService;
use PHPUnit\Framework\TestCase;

/**
 * The tenancy the integrity panel's "Simulate tampering" spotlight offers (review P2-11): one the demo tampered
 * with first (so it can be restored), then a seeded TN-DEMO-* tenancy before anything a rehearsal or
 * bin/chain-e2e.php created, then a two-party attestation before an import.
 */
final class IntegrityDemoRecordTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $records
     * @return array<string, mixed>|null
     */
    private static function pick(array $records): ?array
    {
        $method = new \ReflectionMethod(IntegrityPanelService::class, 'demoRecord');

        return $method->invoke(null, $records);
    }

    /**
     * @return array<string, mixed>
     */
    private static function tenancy(string $id, string $label, string $action, string $state = IntegrityChecker::MATCH, array $findings = []): array
    {
        return ['type' => 'tenancy', 'id' => $id, 'label' => $label, 'action' => $action, 'state' => $state, 'findings' => $findings,
            'block_number' => 10];
    }

    public function testASeededDemoTenancyIsPreferredToOneAnEndToEndRunCreated(): void
    {
        $e2e = self::tenancy('e2e', 'TN-ERNG-H7QK', ChainActions::PROPOSE_TENANCY);
        $seededImport = self::tenancy('seed-import', 'TN-DEMO-0003', ChainActions::IMPORT_TENANCY);
        $seededLive = self::tenancy('seed-live', 'TN-DEMO-0001', ChainActions::PROPOSE_TENANCY);
        $other = self::tenancy('other', 'TN-QYXX-ABCD', ChainActions::IMPORT_TENANCY);

        $this->assertSame('seed-live', self::pick([$e2e, $other, $seededImport, $seededLive])['id']);
        $this->assertSame('seed-import', self::pick([$e2e, $other, $seededImport])['id']);
        $this->assertSame('e2e', self::pick([$other, $e2e])['id']);

        // A tenancy the demo already tampered with comes first, whoever created it, so it can be put back.
        $tampered = self::tenancy('tampered', 'TN-ERNG-H7QK', ChainActions::PROPOSE_TENANCY, IntegrityChecker::MISMATCH, [
            ['code' => 'commitment_mismatch', 'fields' => [TamperSimulationService::FIELD]],
        ]);
        $this->assertSame('tampered', self::pick([$seededLive, $tampered])['id']);
    }
}
