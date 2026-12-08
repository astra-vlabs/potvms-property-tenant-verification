<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\Crypto;
use App\Core\Hasher;
use App\Core\Uuid;
use App\Repositories\ChainRecordRepository;
use App\Services\Chain\Abi;
use App\Services\Chain\ChainEncodingException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\RecordCanonicaliser;
use App\Services\Chain\StandHasher;
use Tests\Support\ChainFixtures;
use Tests\Support\FeatureTestCase;

/**
 * DB rows → RCS-1 records (CHAIN-ARCHITECTURE.md §3, §4, §12). The rows are written with exactly the
 * values of tests/fixtures/canonical/records.json (encrypted where the schema encrypts them), read back
 * through ChainRecordRepository and built with the fixture salt: the commitments must be byte-identical
 * to the fixtures that PHP and JS already agree on. Also: decryption under a rotated key, keys that
 * carry no personal data, and the §12 digests against ethers.
 */
final class ChainRecordBuilderTest extends FeatureTestCase
{
    /** @var array<string, list<\stdClass>> fixture cases by type */
    private array $cases = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (ChainFixtures::load('canonical/records.json')->cases as $case) {
            $this->cases[(string) $case->type][] = $case;
        }
    }

    public function testRowsWrittenWithTheFixtureValuesCommitExactlyLikeTheFixtures(): void
    {
        $this->insertFixtureRows();
        $records = $this->container()->get(ChainRecordRepository::class);
        $builder = $this->builder();
        $checked = 0;

        $plan = [
            'institution' => fn (string $id): ?array => $records->institution($id),
            'property' => fn (string $id): ?array => $records->property($id),
            'tenancy' => fn (string $id): ?array => $records->tenancy($id),
            'certificate' => fn (string $id): ?array => $records->certificate($id),
            'zrp_request' => fn (string $id): ?array => $records->zrpRequest($id),
        ];
        foreach ($plan as $type => $fetch) {
            foreach ($this->comparable($type) as $case) {
                $row = $fetch((string) $case->fields->id);
                $this->assertIsArray($row, $case->name);
                $record = match ($type) {
                    'institution' => $builder->institution($row, $case->salt),
                    'property' => $builder->property($row, $case->salt),
                    'tenancy' => $builder->tenancy($row, $case->salt),
                    'certificate' => $builder->certificate($row, $case->salt),
                    'zrp_request' => $builder->zrpRequest($row, $case->salt),
                };
                $commit = ChainRecordBuilder::commit($record);
                $this->assertSame($case->canonical, $commit['canonical'], $case->name);
                $this->assertSame($case->keccak256, $commit['content_hash'], $case->name);
                $checked++;
            }
        }
        foreach ($this->comparable('audit_entry') as $case) {
            $row = $records->auditLog((string) $case->fields->id);
            $this->assertIsArray($row, $case->name);
            $this->assertSame($case->keccak256, ChainRecordBuilder::commit($builder->auditEntry($row))['content_hash'], $case->name);
            $checked++;
        }
        $this->assertGreaterThanOrEqual(19, $checked);
    }

    public function testEncryptedColumnsAreDecryptedWhateverKeyEncryptedThem(): void
    {
        $oldKey = Crypto::generateConfigKey();
        $old = Crypto::fromConfig($oldKey);
        $rotated = Crypto::fromConfig(Crypto::generateConfigKey(), [$oldKey]);
        $case = $this->cases['property'][0];
        $fields = ChainFixtures::input($case->fields);
        $row = [
            'id' => $fields['id'], 'stand_number' => $fields['stand'], 'city' => $fields['city'], 'locality' => $fields['locality'],
            'property_type' => $fields['property_type'], 'occupancy_type' => $fields['occupancy_type'],
            'managed_by_institution_id' => $fields['managed_by'],
        ];

        $before = (new ChainRecordBuilder($old))->property($row + ['address_encrypted' => $old->encrypt($fields['address'])], $case->salt);
        $after = (new ChainRecordBuilder($rotated))->property($row + ['address_encrypted' => $old->encrypt($fields['address'])], $case->salt);
        $newRow = $row + ['address_encrypted' => $rotated->encrypt($fields['address'])];
        $reencrypted = (new ChainRecordBuilder($rotated))->property($newRow, $case->salt);

        $this->assertSame($case->keccak256, RecordCanonicaliser::hashRecord($before));
        $this->assertSame($case->keccak256, RecordCanonicaliser::hashRecord($after), 'a key rotation never changes a commitment');
        $this->assertSame($case->keccak256, RecordCanonicaliser::hashRecord($reencrypted));
        $this->assertSame($fields['address'], $before['address']);
    }

    public function testStatusColumnsAreNotCommittedAndTheSaltHidesTheContent(): void
    {
        $scenario = $this->factory->activeTenancyScenario();
        $row = (array) $this->container()->get(ChainRecordRepository::class)->tenancy($scenario['tenancy_id']);
        $builder = $this->builder();
        $salt = RecordCanonicaliser::newSalt();

        $active = RecordCanonicaliser::hashRecord($builder->tenancy($row, $salt));
        $ended = RecordCanonicaliser::hashRecord($builder->tenancy(['status' => 'ended', 'ended_at' => '2026-01-01 10:00:00'] + $row, $salt));
        $this->assertSame($active, $ended, 'status is contract state, not content');
        $this->assertNotSame($active, RecordCanonicaliser::hashRecord($builder->tenancy($row, RecordCanonicaliser::newSalt())));

        $this->expectException(ChainEncodingException::class);
        $builder->tenancy($row, 'not-a-salt');
    }

    public function testRowsThatBreakASchemaRuleAreRefusedNotCoerced(): void
    {
        $scenario = $this->factory->activeTenancyScenario();
        $row = (array) $this->container()->get(ChainRecordRepository::class)->tenancy($scenario['tenancy_id']);
        $builder = $this->builder();
        try {
            $builder->tenancy(['id' => strtoupper((string) $row['id'])] + $row, RecordCanonicaliser::newSalt());
            $this->fail('an upper-case id was committed');
        } catch (ChainEncodingException $e) {
            $this->assertSame('field_type', $e->reason, 'RCS-1 rule 10: lowercase UUIDs only');
        }
        $this->expectException(ChainEncodingException::class);
        unset($row['end_date']);
        $builder->tenancy($row, RecordCanonicaliser::newSalt());
    }

    public function testKeysComeFromIdsAndTokensAndCarryNoPersonalData(): void
    {
        $scenario = $this->factory->activeTenancyScenario();
        $admin = $this->factory->user('platform_admin');
        $token = Hasher::randomToken(32);
        $certificateId = $this->insertCertificate($scenario['tenancy_id'], $scenario['tenant']['profile_id'], $admin, [
            'token_encrypted' => $this->factory->crypto()->encrypt($token),
            'holder_name_encrypted' => $this->factory->crypto()->encrypt('Chiedza Private-Holder'),
            'certified_address_encrypted' => $this->factory->crypto()->encrypt('12 Test Avenue, Avondale'),
        ]);
        $records = $this->container()->get(ChainRecordRepository::class);
        $builder = $this->builder();
        $tenancy = (array) $records->tenancy($scenario['tenancy_id']);
        $property = (array) $records->property($scenario['property_id']);
        $certificate = (array) $records->certificate($certificateId);

        $this->assertSame(ChainKeys::hashText('potvms:certificate:' . $token), $builder->certificateKey($certificate), 'C2: from the QR token');
        $this->assertSame(ChainKeys::hashText('potvms:space:' . $scenario['property_id'] . ':whole'), ChainRecordBuilder::spaceKey($tenancy));
        // §18: the stand hash on chain is blinded with the installation's secret (never the invertible C4 hash).
        $stands = $this->container()->get(StandHasher::class);
        $secret = $stands->secret();
        $this->assertSame(ChainKeys::hashText('potvms:stand:v2:' . $secret . ':' . $property['stand_number']), $stands->forRow($property));
        $this->assertNotSame(ChainKeys::standHash((string) $property['stand_number']), $stands->forRow($property));
        $this->assertSame($secret, $stands->secret(), 'one secret per installation, created once');

        $commit = ChainRecordBuilder::commit($builder->certificate($certificate, RecordCanonicaliser::newSalt()));
        $this->assertSame('Chiedza Private-Holder', $commit['record']['holder_name']);
        $onChain = strtolower(implode('', [
            $builder->certificateKey($certificate), ChainKeys::tenancyKey($scenario['tenancy_id']), ChainRecordBuilder::spaceKey($tenancy),
            $stands->forRow($property), $commit['content_hash'],
            Abi::encodeCall('issueCertificate(bytes32,bytes32,bytes32,uint64,uint64)', [
                $builder->certificateKey($certificate), ChainKeys::tenancyKey($scenario['tenancy_id']), $commit['content_hash'],
                ...ChainRecordBuilder::certificateWindow($certificate),
            ]),
        ]));
        foreach (['Chiedza Private-Holder', '12 Test Avenue, Avondale', $scenario['tenant']['national_id']] as $secret) {
            $this->assertStringNotContainsString(strtolower($secret), $onChain);
            $this->assertStringNotContainsString(bin2hex($secret), $onChain);
        }
        $this->assertStringNotContainsString(strtolower($token), $onChain, 'the key is a hash of the token, never the token');
        $this->assertStringContainsString('Chiedza', $builder->decryptCanonical($builder->encryptCanonical($commit['canonical'])));
        $this->assertStringNotContainsString('Chiedza', $builder->encryptCanonical($commit['canonical']));
    }

    public function testAttestationDigestsMatchEthersAndTheRowHelpers(): void
    {
        $digests = ChainFixtures::load('abi/digests.json');
        foreach ($digests->proposal as $p) {
            $this->assertSame($p->digest, ChainRecordBuilder::proposalDigest(
                $p->propertyKey,
                $p->spaceKey,
                $p->tenant,
                $p->contentHash,
                (int) $p->startDate,
                (int) $p->endDate,
            ));
        }
        foreach ($digests->request as $r) {
            $this->assertSame($r->digest, ChainRecordBuilder::requestDigest($r->officer, $r->docketHash, (int) $r->scopeMask, (int) $r->expiresAt));
        }

        $tenancy = [
            'property_id' => '9de60864-9dd5-4b07-8e3e-e32c1e188c74', 'unit_id' => '416ba31e-f9b6-4f84-be19-73db57623a0f',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ];
        $content = '0x' . str_repeat('ab', 32);
        $tenant = '0xd03ea8624c8c5987235048901fb614fdca89b117';
        $this->assertSame([1767218400, 1798668000], ChainRecordBuilder::tenancyDates($tenancy));
        $this->assertSame(
            ChainRecordBuilder::proposalDigest(
                ChainKeys::propertyKey($tenancy['property_id']),
                ChainKeys::spaceKey($tenancy['property_id'], $tenancy['unit_id']),
                $tenant,
                $content,
                1767218400,
                1798668000,
            ),
            ChainRecordBuilder::tenancyProposalDigest($tenancy, $tenant, $content),
        );
        $request = ['requested_scope' => 'tenancy_history,current_residence', 'requested_expires_at' => '2026-10-10 17:00:00'];
        $this->assertSame(
            ChainRecordBuilder::requestDigest($tenant, $content, 6, ChainKeys::datetimeToChain('2026-10-10 17:00:00')),
            ChainRecordBuilder::zrpRequestDigest($request, $tenant, $content),
        );
    }

    // ------------------------------------------------------------------ fixture rows

    /**
     * Fixture cases that are stored values (a DB row can hold them): the third certificate reuses the
     * first one's id, and the last audit case passes an already-encoded {"bytes"} value.
     *
     * @return list<\stdClass>
     */
    private function comparable(string $type): array
    {
        $cases = $this->cases[$type];

        return match ($type) {
            'certificate' => array_slice($cases, 0, 2),
            'audit_entry' => array_values(array_filter(
                $cases,
                static fn (\stdClass $c): bool => !str_contains((string) $c->name, 'already-encoded'),
            )),
            default => $cases,
        };
    }

    private function insertFixtureRows(): void
    {
        $f = $this->factory;
        $crypto = $f->crypto();
        $db = $this->db;

        foreach ($this->cases['institution'] as $case) {
            $f->institution((string) $case->fields->type, (string) $case->fields->access_level, [
                'id' => $case->fields->id, 'code' => $case->fields->code, 'name' => 'Fixture ' . $case->fields->code,
            ]);
        }
        $managing = '848628b4-8199-44c4-9166-618ff6b1c0c3';
        $f->institution('managing_agency', 'none', ['id' => $managing, 'code' => 'FX-' . substr(Uuid::v4(), 0, 8)]);
        $landlords = [];
        foreach ($this->cases['property'] as $case) {
            $fields = ChainFixtures::input($case->fields);
            $landlords[$fields['managed_by']] ??= $f->user('landlord', ['institution_id' => $fields['managed_by']]);
            // Stored as PropertyService stores it: the stand number normalised, the address encrypted.
            $db->insert('properties', [
                'id' => $fields['id'],
                'stand_number' => ChainKeys::normaliseStand($fields['stand']),
                'address_encrypted' => $crypto->encrypt($fields['address']),
                'city' => $fields['city'],
                'locality' => $fields['locality'],
                'property_type' => $fields['property_type'],
                'occupancy_type' => $fields['occupancy_type'],
                'endorsement_status' => 'endorsed',
                'managed_by_institution_id' => $fields['managed_by'],
                'created_by' => $landlords[$fields['managed_by']],
            ]);
        }
        $db->insert('units', [
            'id' => '416ba31e-f9b6-4f84-be19-73db57623a0f', 'property_id' => '716e5dd7-3792-4092-ad9f-2c88f2f46131', 'label' => 'Flat 2',
            'occupancy_type' => 'single', 'status' => 'active', 'created_by' => $landlords[$managing],
        ]);
        $tenantUsers = [];
        foreach (['6b0bc1b7-c37c-4abc-bf6b-2940595aa2f5', '9808f5e6-1c21-4b91-b242-e2cd09ddb3cc'] as $profileId) {
            $f->tenant('tenancy_confirmed', ['id' => $profileId]);
            $tenantUsers[$profileId] = (string) $db->fetchValue('SELECT user_id FROM tenant_profiles WHERE id = ?', [$profileId]);
        }
        foreach ($this->cases['tenancy'] as $case) {
            $fields = ChainFixtures::input($case->fields);
            $f->tenancy($fields['property_id'], (string) $fields['tenant_profile_id'], [
                'id' => $fields['id'],
                'reference' => $fields['reference'],
                'unit_id' => $fields['unit_id'],
                'tenant_profile_id' => $fields['tenant_profile_id'],
                'invited_national_id_hash' => $fields['tenant_profile_id'] === null
                    ? $f->hasher()->lookup('45-678901 D 23', Hasher::KIND_NATIONAL_ID) : null,
                'landlord_institution_id' => $fields['landlord_institution_id'],
                'start_date' => $fields['start_date'],
                'end_date' => $fields['end_date'],
                'status' => $fields['tenant_profile_id'] === null ? 'awaiting_tenant_confirmation' : 'active',
            ]);
        }
        $admin = $f->user('platform_admin');
        foreach ($this->comparable('certificate') as $case) {
            $fields = ChainFixtures::input($case->fields);
            $this->insertCertificate($fields['tenancy_id'], $fields['tenant_profile_id'], $admin, [
                'id' => $fields['id'],
                'reference' => $fields['reference'],
                'holder_name_encrypted' => $crypto->encryptNullable($fields['holder_name']),
                'certified_address_encrypted' => $crypto->encryptNullable($fields['certified_address']),
                'certified_city' => $fields['certified_city'],
                'certified_unit_label' => $fields['certified_unit_label'],
                'disclose_address' => (int) (bool) $fields['disclose_address'],
                'issued_at' => $fields['issued_at'],
                'expires_at' => $fields['expires_at'],
            ]);
        }
        $officer = '79e67cb3-0cba-4732-92a0-2cb94ed1e33f';
        $f->user('institution.officer', ['id' => $officer, 'institution_id' => 'a974619a-dd13-491e-a889-34bfb4c10142']);
        foreach ($this->cases['zrp_request'] as $case) {
            $fields = ChainFixtures::input($case->fields);
            $db->insert('investigative_access_requests', [
                'id' => $fields['id'],
                'reference' => $fields['reference'],
                'officer_user_id' => $fields['officer_user_id'],
                'institution_id' => $fields['institution_id'],
                'docket_reference_encrypted' => $crypto->encrypt($fields['docket_reference']),
                'docket_reference_hash' => $f->hasher()->lookup($fields['docket_reference'], Hasher::KIND_DOCKET),
                'lawful_purpose_encrypted' => $crypto->encrypt($fields['lawful_purpose']),
                'authorisation_basis_encrypted' => $crypto->encrypt('Fixture basis'),
                'requested_scope' => is_array($fields['requested_scope']) ? implode(',', $fields['requested_scope']) : $fields['requested_scope'],
                'requested_expires_at' => $fields['requested_expires_at'],
                'status' => 'pending',
            ]);
            // zrp_request v2 (§18): the people the request covers, as "<kind>:<normalised identifier>".
            foreach ($fields['subjects'] as $subject) {
                [$kind, $identifier] = explode(':', (string) $subject, 2);
                $national = $kind === 'national_id';
                $db->insert('investigative_access_subjects', [
                    'id' => Uuid::v4(),
                    'request_id' => $fields['id'],
                    'subject_national_id_hash' => $national ? $f->hasher()->lookup($identifier, Hasher::KIND_NATIONAL_ID) : null,
                    'subject_passport_hash' => $national ? null : $f->hasher()->lookup($identifier, Hasher::KIND_PASSPORT),
                    'subject_identifier_encrypted' => $crypto->encrypt($identifier),
                    'status' => 'pending',
                    'added_by' => $officer,
                ]);
            }
        }
        foreach ($this->comparable('audit_entry') as $case) {
            $db->insert('audit_logs', ChainFixtures::input($case->fields));
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertCertificate(string $tenancyId, string $profileId, string $adminId, array $overrides): string
    {
        $userId = (string) $this->db->fetchValue('SELECT user_id FROM tenant_profiles WHERE id = ?', [$profileId]);
        $requestId = Uuid::v4();
        $this->db->insert('verification_requests', [
            'id' => $requestId, 'reference' => 'VR-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4), 'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId, 'requested_by' => $userId, 'status' => 'approved', 'decided_by' => $adminId,
        ]);
        $token = Hasher::randomToken(32);
        $id = (string) ($overrides['id'] ?? Uuid::v4());
        $this->db->insert('certificates', $overrides + [
            'id' => $id,
            'reference' => 'POR-2026-' . Hasher::randomCode(6),
            'verification_request_id' => $requestId,
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'token_encrypted' => $this->factory->crypto()->encrypt($token),
            'token_hash' => $this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN),
            'certified_city' => 'Harare',
            'disclose_address' => 1,
            'issued_by' => $adminId,
            'issued_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+89 days')),
            'status' => 'valid',
        ]);

        return $id;
    }

    private function builder(): ChainRecordBuilder
    {
        return $this->container()->get(ChainRecordBuilder::class);
    }
}
