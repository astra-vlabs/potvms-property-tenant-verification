<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\ChainEventDescriber;
use App\Services\Chain\ReasonCodes;
use PHPUnit\Framework\TestCase;

/**
 * The block explorer's words (prompt "Embedded Block Explorer"): a wallet named by its role and POTVMS account ("Tenant A
 * (Tendai Moyo)"), an event as "who did what to which record", and the honest labels: an imported pre-chain record
 * (§2 C10), a demo re-enactment by a published development key (§15 F1), a transaction POTVMS never prepared.
 */
final class ChainEventDescriberTest extends TestCase
{
    private const TENANT = '0xd03ea8624c8c5987235048901fb614fdca89b117';
    private const LANDLORD = '0x22d491bde2303f2f43325b2108d26f1eaba1e32b';
    private const SYSTEM = '0x90f8bf6a479f320ead074411a4b0e7944ea8c9c1';
    private const STRANGER = '0x1111111111111111111111111111111111111111';

    protected function setUp(): void
    {
        // The app's zone (config app.timezone): on-chain times are read as Africa/Harare (§4).
        date_default_timezone_set('Africa/Harare');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function actors(): array
    {
        return [
            self::TENANT => ChainEventDescriber::actor(self::TENANT, [
                'display_name' => 'Tendai Moyo', 'institution_name' => null, 'source' => 'demo_seed', 'chain_role' => 5,
            ], 'Tenant A', 5, false),
            self::LANDLORD => ChainEventDescriber::actor(self::LANDLORD, [
                'display_name' => 'Farai Ncube', 'institution_name' => 'Kopje Property Managers', 'source' => 'signature', 'chain_role' => 4,
            ], 'Landlord A (Kopje Property Managers)', 4, false),
            self::SYSTEM => ChainEventDescriber::actor(self::SYSTEM, [
                'display_name' => 'Platform Administrator', 'institution_name' => null, 'source' => 'demo_seed', 'chain_role' => 1,
            ], 'Platform admin (deployer, registry owner, system issuer)', 1, true),
            self::STRANGER => ChainEventDescriber::actor(self::STRANGER, null, null, null, false),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $anchor
     * @return array<string, mixed>
     */
    private static function event(string $contract, string $name, array $args, ?string $from, array $anchor = []): array
    {
        return [
            'contract_name' => $contract,
            'event_name' => $name,
            'args' => $args,
            'tx_from' => $from,
            'anchor_id' => $anchor['id'] ?? null,
            'anchor_record_type' => $anchor['type'] ?? null,
            'anchor_record_id' => $anchor['record'] ?? null,
            'anchor_path' => $anchor['path'] ?? null,
        ];
    }

    public function testAWalletIsNamedByItsDemoLabelOrRoleAndItsAccount(): void
    {
        $actors = self::actors();
        $this->assertSame('Tenant A (Tendai Moyo)', $actors[self::TENANT]['text']);
        $this->assertSame('TENANT', $actors[self::TENANT]['role']);
        $this->assertSame('Landlord A (Farai Ncube)', $actors[self::LANDLORD]['text'], 'the demo label up to its bracket, then the person');
        $this->assertSame('Kopje Property Managers', $actors[self::LANDLORD]['org']);
        $this->assertSame('POTVMS system', $actors[self::SYSTEM]['text']);
        $this->assertTrue($actors[self::SYSTEM]['system']);
        $this->assertSame('Unlinked wallet 0x1111…1111', $actors[self::STRANGER]['text']);
        $this->assertNull($actors[self::STRANGER]['binding']);

        // Without a demo label a linked wallet is named by its role on chain; an individual landlord's "institution"
        // that repeats the name is not said twice.
        $plain = ChainEventDescriber::actor(self::LANDLORD, [
            'display_name' => 'Chipo Mutasa', 'institution_name' => 'Chipo Mutasa (individual landlord)', 'source' => 'signature', 'chain_role' => 4,
        ], null, ReasonCodes::ROLE_LANDLORD, false);
        $this->assertSame('Landlord (Chipo Mutasa)', $plain['text']);
        $this->assertNull($plain['org']);
    }

    public function testAnEventReadsAsWhoDidWhatToWhichRecord(): void
    {
        $tenancy = ['id' => 'a1', 'type' => 'tenancy', 'record' => 't1', 'path' => 'A'];
        $refs = ['tenancy:t1' => 'TN-DEMO-0001'];
        $confirmed = ChainEventDescriber::describe(self::event('TenancyAttestation', 'TenancyConfirmed', [
            'key' => '0x' . str_repeat('ab', 32), 'tenant' => self::TENANT, 'contentHash' => '0x' . str_repeat('cd', 32),
        ], self::TENANT, $tenancy), self::actors(), $refs);
        $this->assertSame('Tenant A (Tendai Moyo) confirmed tenancy TN-DEMO-0001', $confirmed['text']);
        $this->assertSame('Tenant A (Tendai Moyo)', $confirmed['who']);
        $this->assertSame('TN-DEMO-0001', $confirmed['ref']);
        $this->assertSame('good', $confirmed['tone']);
        $this->assertTrue($confirmed['flags']['demo'], 'a demo-seed wallet attested it: a demo re-enactment');
        $this->assertFalse($confirmed['flags']['unprepared']);

        $proposed = ChainEventDescriber::describe(self::event('TenancyAttestation', 'TenancyProposed', [
            'key' => '0x' . str_repeat('ab', 32), 'landlord' => self::LANDLORD, 'tenant' => self::TENANT,
            'startDate' => '1748728800', 'endDate' => '0',
        ], self::LANDLORD, $tenancy), self::actors(), $refs);
        $this->assertSame('Landlord A (Farai Ncube) proposed tenancy TN-DEMO-0001 to Tenant A (Tendai Moyo)', $proposed['text']);
        $this->assertFalse($proposed['flags']['demo'], 'a wallet linked by its own signature');
        $facts = array_column($proposed['facts'], null, 'name');
        $this->assertSame(['name' => 'Tenant', 'value' => self::TENANT, 'kind' => 'address', 'who' => 'Tenant A (Tendai Moyo)'], $facts['Tenant']);
        $this->assertSame('1 Jun 2025', $facts['Start date']['value'], 'a DATE on chain (00:00 Africa/Harare) reads as a day');
        $this->assertSame('None', $facts['End date']['value'], 'an open end');
        $this->assertSame('hash', $facts['Key']['kind']);
    }

    public function testSystemWritesImportsBatchesAndTheAdministratorsOwnSteps(): void
    {
        $actors = self::actors();
        $batch = ChainEventDescriber::describe(self::event('AuditAnchor', 'BatchAnchored', [
            'root' => '0x' . str_repeat('11', 32), 'index' => '3', 'fromSeq' => '2853', 'toSeq' => '3452', 'count' => '600',
        ], self::SYSTEM, ['id' => 'b', 'type' => 'audit_batch', 'record' => 'x', 'path' => 'B']), $actors, []);
        $this->assertSame("POTVMS system anchored audit batch entries 2,853\u{2013}3,452 (600)", $batch['text']);
        $this->assertFalse($batch['flags']['demo'], 'the system\'s own writes are not attestations');

        $imported = ChainEventDescriber::describe(self::event('CertificateRegistry', 'CertificateImported', [
            'key' => '0x' . str_repeat('22', 32), 'revokedAt' => '1790000000',
        ], self::SYSTEM, ['id' => 'c', 'type' => 'certificate', 'record' => 'c1', 'path' => 'B']), $actors, ['certificate:c1' => 'POR-2026-AB12CD']);
        $this->assertSame('POTVMS system imported certificate POR-2026-AB12CD as revoked (pre-chain)', $imported['text']);
        $this->assertTrue($imported['flags']['imported']);

        $revoked = ChainEventDescriber::describe(self::event('CertificateRegistry', 'CertificateRevoked', [
            'key' => '0x' . str_repeat('22', 32), 'reasonCode' => '3', 'by' => self::SYSTEM,
        ], self::SYSTEM, ['id' => 'd', 'type' => 'certificate', 'record' => 'c1', 'path' => 'B']), $actors, ['certificate:c1' => 'POR-2026-AB12CD']);
        $this->assertSame('POTVMS system revoked certificate POR-2026-AB12CD (admin revoked)', $revoked['text']);
        $this->assertSame('bad', $revoked['tone']);

        // The deployer wallet signing a Path A step is the administrator acting, not the system.
        $recommit = ChainEventDescriber::describe(self::event('PropertyAnchor', 'PropertyRecommitted', [
            'key' => '0x' . str_repeat('33', 32), 'endorsementReset' => true,
        ], self::SYSTEM, ['id' => 'e', 'type' => 'property', 'record' => 'p1', 'path' => 'A']), $actors, ['property:p1' => 'STAND 204']);
        $this->assertSame('Platform admin (Platform Administrator) re-committed property STAND 204 and reset its endorsement', $recommit['text']);

        $grant = ChainEventDescriber::describe(self::event('POTVMSRegistry', 'RoleGranted', [
            'account' => self::TENANT, 'role' => '5', 'institutionKey' => '0x' . str_repeat('00', 32), 'accessLevel' => '0',
        ], self::SYSTEM, ['id' => 'f', 'type' => 'account', 'record' => 'bind-1', 'path' => 'B']), $actors, [], [
            'bind-1' => 'Tenant A (Tendai Moyo)',
        ]);
        $this->assertSame('POTVMS system granted the tenant role to Tenant A (Tendai Moyo)', $grant['text']);
        $this->assertSame('TENANT', array_column($grant['facts'], 'value', 'name')['Role']);
    }

    public function testATransactionPotvmsNeverPreparedIsAnAnomalyExceptTheDeploymentAndHousekeeping(): void
    {
        $actors = self::actors();
        $stray = ChainEventDescriber::describe(self::event('PropertyAnchor', 'PropertyAnchored', [
            'key' => '0x' . str_repeat('44', 32), 'manager' => self::STRANGER,
        ], self::STRANGER), $actors, []);
        $this->assertTrue($stray['flags']['unprepared']);
        $this->assertSame('Unlinked wallet 0x1111…1111 anchored property', $stray['text']);

        $deployment = ChainEventDescriber::describe(self::event('POTVMSRegistry', 'AdminTransferred', [
            'previousAdmin' => '0x' . str_repeat('0', 40), 'newAdmin' => self::SYSTEM,
        ], self::SYSTEM), $actors, []);
        $this->assertFalse($deployment['flags']['unprepared'], 'the deployment\'s own event');

        $expiry = ChainEventDescriber::describe(self::event('InvestigativeAccess', 'AccessExpired', [
            'key' => '0x' . str_repeat('55', 32), 'expiresAt' => '1790000000',
        ], self::STRANGER), $actors, []);
        $this->assertFalse($expiry['flags']['unprepared'], 'the permissionless expiry housekeeping (§2 C13)');

        $scope = ChainEventDescriber::facts(['scopeMask' => '5'], $actors);
        $this->assertSame('5 (identity summary, tenancy history)', $scope[0]['value']);
        $this->assertSame('Tenancy confirmed', ChainEventDescriber::actionLabel('confirm_tenancy'));
        $this->assertSame('Something new', ChainEventDescriber::actionLabel('something_new'));
        $this->assertSame("0xd03e\u{2026}b117", ChainEventDescriber::short(self::TENANT));
    }
}
