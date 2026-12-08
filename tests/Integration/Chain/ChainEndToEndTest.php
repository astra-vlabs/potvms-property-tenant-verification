<?php

declare(strict_types=1);

namespace Tests\Integration\Chain;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainE2E\Sandbox;
use Tests\Support\ChainE2E\Scenario;

/**
 * TC29–TC35 end to end, on a REAL development chain (docs/CHAIN-E2E.md): the app under `php -S` with the chain
 * layer on, Ganache behind the dev-chain guard, the six contracts, the bridge, a following indexer and the worker,
 * all in a private sandbox (Tests\Support\ChainE2E\Sandbox: a scratch database <DB_TEST_NAME>_chain that is dropped
 * afterwards, random ports, a scratch deployment file). Every attestation is signed by the acting demo account's
 * own wallet through contracts/scripts/wallet-sim.js, the MetaMask stand-in, and posted back through a real
 * signed-in session. The steps are Tests\Support\ChainE2E\Scenario, the same ones bin/chain-e2e.php runs against a
 * developer's own environment.
 *
 * Skipped cleanly when no real chain can run here (the Node packages of bridge/, contracts/ and indexer/ are not
 * installed, or node is missing), or with CHAIN_E2E=0. It takes a few minutes, most of it seeding the demo
 * register on chain; like every Integration test it must not run in parallel with other users of the test server.
 */
final class ChainEndToEndTest extends TestCase
{
    private static ?Sandbox $sandbox = null;
    private static ?Scenario $scenario = null;
    private static ?string $skipped = null;

    /** @var list<string> the run's log, shown when a check fails */
    private static array $log = [];

    public static function setUpBeforeClass(): void
    {
        $base = dirname(__DIR__, 3);
        self::$skipped = Sandbox::unavailable($base);
        if (self::$skipped !== null) {
            return;
        }
        self::$sandbox = Sandbox::start($base);
    }

    public static function tearDownAfterClass(): void
    {
        self::$scenario = null;
        self::$sandbox?->stop();
        self::$sandbox = null;
    }

    private function step(string $step, array $options = []): array
    {
        if (self::$skipped !== null) {
            $this->markTestSkipped(self::$skipped);
        }
        if (self::$scenario === null) {
            self::$scenario = new Scenario(
                self::$sandbox->target(),
                function (bool $ok, string $what): void {
                    $this->assertTrue($ok, $what . "\n\nRun log:\n" . implode("\n", array_slice(self::$log, -40))
                        . "\n\nSandbox:\n" . self::$sandbox?->tail());
                },
                static function (string $line): void {
                    self::$log[] = $line;
                },
            );
        }

        return self::$scenario->run([$step], $options);
    }

    public function testWalletBindingByPersonalSignAndRoleWritesThroughTheBridge(): void
    {
        $report = $this->step('binding');
        $this->assertNotEmpty($report['facts']['binding']['grant_anchor']);
    }

    #[Depends('testWalletBindingByPersonalSignAndRoleWritesThroughTheBridge')]
    public function testANewPropertyIsAnchoredByItsLandlordAndEndorsedByTheCouncil(): void
    {
        $report = $this->step('property');
        $this->assertNotEmpty($report['facts']['property']['endorse_anchor']);
    }

    #[Depends('testANewPropertyIsAnchoredByItsLandlordAndEndorsedByTheCouncil')]
    public function testTc29ATenancyIsActiveOnlyOnceTheTenantsOwnConfirmationIsApplied(): void
    {
        $report = $this->step('tenancy');
        $this->assertNotEmpty($report['facts']['tenancy']['confirm_anchor']);
    }

    #[Depends('testTc29ATenancyIsActiveOnlyOnceTheTenantsOwnConfirmationIsApplied')]
    public function testTc31APathBCertificateVerifiesWithoutASessionOrAWallet(): void
    {
        $report = $this->step('certificate');
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', $report['facts']['certificate']['key']);
    }

    #[Depends('testTc31APathBCertificateVerifiesWithoutASessionOrAWallet')]
    public function testTc30ATenancyEditedDirectlyInMysqlIsReportedAsTampered(): void
    {
        $this->step('tamper');
        $this->addToAssertionCount(1);
    }

    #[Depends('testTc29ATenancyIsActiveOnlyOnceTheTenantsOwnConfirmationIsApplied')]
    public function testTc32TheRequestingOfficerCannotDecideTheirOwnRequest(): void
    {
        $report = $this->step('zrp');
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', (string) $report['facts']['zrp']['self_decision_tx']);
    }

    #[Depends('testTc32TheRequestingOfficerCannotDecideTheirOwnRequest')]
    public function testTc33AnAuditEntryIsProvenAgainstTheAnchoredRoot(): void
    {
        $report = $this->step('audit');
        $this->assertNotEmpty($report['facts']['audit']['root']);
    }

    #[Depends('testTc31APathBCertificateVerifiesWithoutASessionOrAWallet')]
    public function testTc34ARevokedCertificateReadsRevoked(): void
    {
        $this->step('revoked');
        $this->addToAssertionCount(1);
    }

    #[Depends('testTc34ARevokedCertificateReadsRevoked')]
    public function testTc35WithTheChainStoppedRecordsSaveAndEverythingCatchesUpIncludingAfterAReset(): void
    {
        $report = $this->step('outage', ['reset' => true]);
        $this->assertNotSame($report['facts']['outage']['reset']['old_genesis'], $report['facts']['outage']['reset']['new_genesis']);
    }

    #[Depends('testTc35WithTheChainStoppedRecordsSaveAndEverythingCatchesUpIncludingAfterAReset')]
    public function testTc34ACertificatePastItsExpiryReadsExpired(): void
    {
        $report = $this->step('expired');
        $this->assertGreaterThan(0, $report['facts']['expired']['advanced_seconds']);
    }
}
