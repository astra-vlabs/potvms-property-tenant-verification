<?php

declare(strict_types=1);

namespace Tests\Feature\Households;

use App\Core\Hasher;
use App\Services\KeyRotationService;
use Tests\Feature\KeyRotation\RotatesKeys;
use Tests\Support\FeatureTestCase;
use Tests\Support\HouseholdFactory;

/**
 * TC45: identity numbers, names and dates of birth of household members are encrypted at rest
 * (no plaintext anywhere in the household tables), and key rotation covers the new columns: a key
 * rotation re-encrypts them, a pepper rotation recomputes every household lookup hash by its
 * document type (and re-copies the one-active-household guarantee), so lookups keep working.
 */
final class HouseholdEncryptionTest extends FeatureTestCase
{
    use RotatesKeys;

    private HouseholdFactory $households;

    protected function setUp(): void
    {
        parent::setUp();
        $this->households = new HouseholdFactory($this->factory);
    }

    /**
     * @return array{head: array<string, mixed>, form: array<string, string>, child: array<string, string>}
     */
    private function household(): array
    {
        $head = $this->households->head('active');
        $user = $head['scenario']['tenant']['user_id'];
        $form = HouseholdFactory::memberForm('spouse', ['full_name' => 'Plaintext Probe Spouse', 'date_of_birth' => '1991-07-23']);
        $child = HouseholdFactory::memberForm('child', ['id_type' => 'birth_certificate', 'identity_number' => 'BC 2018/55120']);
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/members', $form)->assertRedirect('/tenant/household');
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/members', $child)->assertRedirect('/tenant/household');

        return ['head' => $head, 'form' => $form, 'child' => $child];
    }

    public function testTc45HouseholdIdentityDataIsEncryptedAtRest(): void
    {
        ['head' => $head, 'form' => $form] = $this->household();
        $plain = [Hasher::normalise($form['identity_number'], Hasher::KIND_NATIONAL_ID), 'Plaintext Probe', '1991-07-23', 'BC201855120'];
        foreach (['household_members', 'household_persons'] as $table) {
            foreach ($this->db->fetchAll("SELECT * FROM {$table}") as $row) {
                $dump = json_encode($row);
                foreach ($plain as $value) {
                    $this->assertStringNotContainsString($value, (string) $dump, "{$value} in {$table}");
                }
            }
        }
        $member = $this->db->fetchOne(
            'SELECT * FROM household_members WHERE household_id = ? AND relationship = \'spouse\'',
            [$head['household_id']],
        );
        $this->assertStringStartsWith('v2:', (string) $member['identity_number_encrypted']);
        $this->assertSame($plain[0], $this->factory->crypto()->decrypt((string) $member['identity_number_encrypted']));
        $this->assertSame($this->factory->hasher()->lookup($form['identity_number'], Hasher::KIND_NATIONAL_ID), $member['identity_hash']);
        // Audit entries of the registration carry no name or number.
        foreach ($this->auditEntries('household.member.add') as $entry) {
            foreach ($plain as $value) {
                $this->assertStringNotContainsString($value, (string) $entry['context']);
            }
        }
    }

    public function testTc45KeyRotationCoversTheHouseholdColumns(): void
    {
        $this->assertArrayHasKey('household_members.identity_hash', KeyRotationService::SELECTED_HASH_SOURCES);
        $this->assertArrayHasKey('household_persons.id_hash', KeyRotationService::SELECTED_HASH_SOURCES);
        $this->assertArrayHasKey('household_active_identities.identity_hash', KeyRotationService::COPIED_HASHES);

        ['head' => $head, 'form' => $form, 'child' => $child] = $this->household();
        $user = $head['scenario']['tenant']['user_id'];
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/proofs')->assertRedirect('/tenant/household');
        $legacy = $this->rotationService()->legacyHashes();
        if ($legacy !== []) {
            $this->markTestSkipped('The shared test database holds committed legacy hashes.');
        }

        [$newKeyring] = $this->freshKeyring();
        $newHasher = new Hasher(Hasher::generatePepper());
        $report = $this->rotationService()->rotate($this->installedKeyring(), $newKeyring, $this->installedHasher(), $newHasher);

        foreach (
            ['household_members.identity_number_encrypted', 'household_members.full_name_encrypted', 'household_persons.id_number_encrypted',
            'household_por.member_snapshot_encrypted', 'household_por.token_encrypted'] as $column
        ) {
            $this->assertGreaterThan(0, $report['re_encrypted'][$column] ?? 0, $column . ' re-encrypted');
        }
        $this->assertGreaterThan(0, $report['rehashed']['household_members.identity_hash'] ?? 0);
        $this->assertGreaterThan(0, $report['rehashed']['household_persons.id_hash'] ?? 0);

        $spouseHash = $newHasher->lookup($form['identity_number'], Hasher::KIND_NATIONAL_ID);
        $childHash = $newHasher->lookup($child['identity_number'], Hasher::KIND_BIRTH_CERTIFICATE);
        foreach ([$spouseHash, $childHash] as $hash) {
            $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM household_members WHERE identity_hash = ?', [$hash]));
            $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM household_persons WHERE id_hash = ?', [$hash]));
            $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM household_active_identities WHERE identity_hash = ?', [$hash]));
        }
        $member = $this->db->fetchOne('SELECT * FROM household_members WHERE identity_hash = ?', [$spouseHash]);
        $this->assertTrue($newKeyring->isCurrent((string) $member['identity_number_encrypted']));
        $this->assertSame('Plaintext Probe Spouse', $newKeyring->decrypt((string) $member['full_name_encrypted']));

        // After the rotation the application, with the new keys, still refuses a duplicate.
        $this->useKeys($newKeyring, $newHasher);
        $other = $this->households->head(null);
        $this->db->run(
            'UPDATE tenant_profiles SET national_id_hash = ? WHERE id = ?',
            [$newHasher->lookup($other['scenario']['tenant']['national_id'], Hasher::KIND_NATIONAL_ID), $other['scenario']['tenant']['profile_id']],
        );
        $this->actingAs($other['scenario']['tenant']['user_id'])->post('/tenant/household', ['tenancy_id' => $other['scenario']['tenancy_id']]);
        $otherHousehold = (string) $this->db
            ->fetchValue('SELECT id FROM households WHERE head_tenant_profile_id = ?', [$other['scenario']['tenant']['profile_id']]);
        $this->assertNotSame('', $otherHousehold);
        $this->actingAs($other['scenario']['tenant']['user_id'])->post('/tenant/household/' . $otherHousehold . '/members', $form)
            ->follow()->assertSee('DUPLICATE_ACTIVE_TENANCY');
    }
}
