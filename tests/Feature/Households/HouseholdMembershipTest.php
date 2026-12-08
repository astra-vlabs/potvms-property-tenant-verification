<?php

declare(strict_types=1);

namespace Tests\Feature\Households;

use App\Core\Hasher;
use App\Repositories\HouseholdRepository;
use App\Services\HouseholdService;
use Tests\Support\FeatureTestCase;
use Tests\Support\HouseholdFactory;

/**
 * Households: creation and membership rules (new-upgrade/IMPLEMENTATION-PLAN.md §3, §5).
 *
 * TC36 a household is created only by an identity-checked tenant with a current tenancy
 * TC37 an identity active in one household cannot join another (application and database), and the
 *      refusal names neither the household nor its head
 * TC38 after delisting, the identity can join another household and the history is kept
 * TC39 at most one active spouse
 * TC40 the head cannot be delisted; the household is dissolved only after every other member left
 */
final class HouseholdMembershipTest extends FeatureTestCase
{
    private HouseholdFactory $households;

    protected function setUp(): void
    {
        parent::setUp();
        $this->households = new HouseholdFactory($this->factory);
    }

    private function members(string $householdId, ?string $status = null): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM household_members WHERE household_id = ? AND (? IS NULL OR status = ?) ORDER BY registered_at, id',
            [$householdId, $status, $status],
        );
    }

    private function memberByHash(string $householdId, string $number): ?array
    {
        $hash = $this->factory->hasher()->lookup($number, Hasher::KIND_NATIONAL_ID);

        return $this->db->fetchOne('SELECT * FROM household_members WHERE household_id = ? AND identity_hash = ?', [$householdId, $hash]);
    }

    // ------------------------------------------------------------------ TC36

    public function testTc36IdentityCheckedTenantCreatesAHouseholdInTheirCurrentTenancy(): void
    {
        $head = $this->households->head(null);
        $tenant = $head['scenario']['tenant'];

        $this->actingAs($tenant['user_id'])->post('/tenant/household', ['tenancy_id' => $head['scenario']['tenancy_id']])
            ->assertRedirect('/tenant/household');

        $household = $this->db->fetchOne('SELECT * FROM households WHERE head_tenant_profile_id = ?', [$tenant['profile_id']]);
        $this->assertNotNull($household);
        $this->assertSame('pending_verification', $household['status']);
        $this->assertMatchesRegularExpression('/^HH-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $household['reference']);
        $members = $this->members($household['id']);
        $this->assertCount(1, $members);
        $this->assertSame('head_of_household', $members[0]['relationship']);
        $this->assertSame(1, (int) $this->db
            ->fetchValue('SELECT COUNT(*) FROM household_active_identities WHERE household_id = ?', [$household['id']]));
        $this->assertAudited('household.create', 'success', $household['id']);

        $this->actingAs($tenant['user_id'])->get('/tenant/household')->assertOk()->assertSee($household['reference'])
            ->assertSee('Waiting for verification');
    }

    public function testTc36PendingIdentityOrNoCurrentTenancyCannotCreateAHousehold(): void
    {
        // Identity not checked yet.
        $scenario = $this->factory->activeTenancyScenario();
        $this->db->run('UPDATE tenant_profiles SET trust_tier = \'pending\' WHERE id = ?', [$scenario['tenant']['profile_id']]);
        $this->actingAs($scenario['tenant']['user_id'])->post('/tenant/household', ['tenancy_id' => $scenario['tenancy_id']])
            ->assertRedirect('/tenant/household')->follow()->assertSee('must check your identity');

        // A tenancy that starts in the future is upcoming, not current.
        $upcoming = $this->households->head(null)['scenario'];
        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [date('Y-m-d', strtotime('+10 days')), $upcoming['tenancy_id']]);
        $this->actingAs($upcoming['tenant']['user_id'])->post('/tenant/household', ['tenancy_id' => $upcoming['tenancy_id']])
            ->follow()->assertSee('Choose a tenancy you live in now.');

        // An ended tenancy, and somebody else's current tenancy.
        $ended = $this->households->head(null)['scenario'];
        $this->db->run('UPDATE tenancies SET status = \'ended\', ended_at = NOW() WHERE id = ?', [$ended['tenancy_id']]);
        $this->actingAs($ended['tenant']['user_id'])->post('/tenant/household', ['tenancy_id' => $ended['tenancy_id']])
            ->follow()->assertSee('Choose a tenancy you live in now.');
        $this->actingAs($ended['tenant']['user_id'])->post('/tenant/household', ['tenancy_id' => $upcoming['tenancy_id']])
            ->follow()->assertSee('Choose a tenancy you live in now.');

        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM households WHERE head_tenant_profile_id IN (?, ?, ?)',
            [$scenario['tenant']['profile_id'], $upcoming['tenant']['profile_id'], $ended['tenant']['profile_id']],
        ));
    }

    public function testTc36OneHouseholdPerHead(): void
    {
        $head = $this->households->head('active');
        $this->actingAs($head['scenario']['tenant']['user_id'])
            ->post('/tenant/household', ['tenancy_id' => $head['scenario']['tenancy_id']])
            ->follow()->assertSee('You already head a household.');
        $this->assertSame(1, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM households WHERE head_tenant_profile_id = ?',
            [$head['scenario']['tenant']['profile_id']],
        ));
    }

    // ------------------------------------------------------------------ TC37

    public function testTc37APersonActiveInOneHouseholdCannotJoinAnotherAndIsNotToldWhere(): void
    {
        $a = $this->households->head('active');
        $b = $this->households->head('active');
        $form = HouseholdFactory::memberForm('child', ['full_name' => 'Tariro Unique Child']);

        $this->actingAs($a['scenario']['tenant']['user_id'])->post('/tenant/household/' . $a['household_id'] . '/members', $form)
            ->assertRedirect('/tenant/household');
        $this->assertNotNull($this->memberByHash($a['household_id'], $form['identity_number']));

        $reference = (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$a['household_id']]);
        $page = $this->actingAs($b['scenario']['tenant']['user_id'])
            ->post('/tenant/household/' . $b['household_id'] . '/members', ['full_name' => 'Someone Else'] + $form)
            ->assertRedirect('/tenant/household')->follow();
        $page->assertSee('DUPLICATE_ACTIVE_TENANCY')->assertDontSee($reference)->assertDontSee('Tariro Unique Child');
        $this->assertNull($this->memberByHash($b['household_id'], $form['identity_number']));

        // The refusal is committed in the audit log with the identity only as a keyed digest.
        $this->assertAudited('household.member.duplicate_attempt', 'failed', $b['household_id']);
        $entry = $this->auditEntries('household.member.duplicate_attempt')[0];
        $hash = $this->factory->hasher()->lookup($form['identity_number'], Hasher::KIND_NATIONAL_ID);
        $this->assertSame($this->factory->hasher()->digest(['identity_hash' => $hash]), $entry['query_digest']);
        $this->assertStringNotContainsString(Hasher::normalise($form['identity_number'], Hasher::KIND_NATIONAL_ID), (string) $entry['context']);

        // The head's own identity cannot be added anywhere else either (the head is a member too).
        $this->actingAs($b['scenario']['tenant']['user_id'])
            ->post('/tenant/household/' . $b['household_id'] . '/members', HouseholdFactory::memberForm('spouse', [
                'identity_number' => $a['scenario']['tenant']['national_id'],
            ]))
            ->follow()->assertSee('DUPLICATE_ACTIVE_TENANCY');
    }

    public function testTc37TheDatabaseRefusesASecondActiveMembershipOfOneIdentity(): void
    {
        $a = $this->households->head('active');
        $b = $this->households->head('active');
        $repository = $this->container()->get(HouseholdRepository::class);
        $headHash = (string) $this->db->fetchValue('SELECT identity_hash FROM household_members WHERE id = ?', [$a['head_member_id']]);

        // Reserving the same identity for another household's member is refused by the primary key.
        $this->assertFalse($repository->reserveIdentity($headHash, $b['household_id'], $b['head_member_id']));

        $this->expectException(\PDOException::class);
        $this->db->insert('household_active_identities', [
            'identity_hash' => $headHash,
            'household_id' => $b['household_id'],
            'member_id' => $b['head_member_id'],
        ]);
    }

    // ------------------------------------------------------------------ TC38

    public function testTc38DelistingFreesTheIdentityAndKeepsTheHistory(): void
    {
        $a = $this->households->head('active');
        $b = $this->households->head('active');
        $headA = $a['scenario']['tenant']['user_id'];
        $form = HouseholdFactory::memberForm('extended_family');
        $this->actingAs($headA)->post('/tenant/household/' . $a['household_id'] . '/members', $form);
        $member = $this->memberByHash($a['household_id'], $form['identity_number']);

        $this->actingAs($headA)->post('/tenant/household/' . $a['household_id'] . '/members/' . $member['id'] . '/delist', [
            'reason' => 'Moved to Gweru for work',
            'outcome' => 'transferred',
        ])->assertRedirect('/tenant/household');

        $ended = $this->db->fetchOne('SELECT * FROM household_members WHERE id = ?', [$member['id']]);
        $this->assertSame('transferred', $ended['status']);
        $this->assertNotNull($ended['delisted_at']);
        $this->assertSame($headA, $ended['delisted_by']);
        $this->assertStringNotContainsString('Gweru', (string) $ended['delisting_reason_encrypted']);
        $this->assertSame('Moved to Gweru for work', $this->factory->crypto()->decrypt((string) $ended['delisting_reason_encrypted']));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM household_active_identities WHERE member_id = ?', [$member['id']]));
        $entry = $this->auditEntries('household.member.delist')[0];
        $context = (array) json_decode((string) $entry['context'], true);
        $this->assertSame(23, $context['reason_length']);
        $this->assertStringNotContainsString('Gweru', (string) $entry['context']);

        // The same identity joins household B.
        $this->actingAs($b['scenario']['tenant']['user_id'])->post('/tenant/household/' . $b['household_id'] . '/members', $form)
            ->assertRedirect('/tenant/household');
        $this->assertSame('active', $this->memberByHash($b['household_id'], $form['identity_number'])['status']);

        // Both memberships remain: the history is never overwritten.
        $hash = $this->factory->hasher()->lookup($form['identity_number'], Hasher::KIND_NATIONAL_ID);
        $history = $this->container()->get(HouseholdRepository::class)->historyByIdentity($hash);
        $this->assertSame(['active', 'transferred'], array_column($history, 'status'));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM household_persons WHERE id_hash = ?', [$hash]));

        // A trigger keeps an ended membership ended, and memberships are never deleted.
        try {
            $this->db->run('UPDATE household_members SET status = \'active\', delisted_at = NULL WHERE id = ?', [$member['id']]);
            $this->fail('An ended membership came back to active.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('never changes status again', $e->getMessage());
        }
        $this->expectException(\PDOException::class);
        $this->db->run('DELETE FROM household_members WHERE id = ?', [$member['id']]);
    }

    // ------------------------------------------------------------------ TC39

    public function testTc39AtMostOneActiveSpouse(): void
    {
        $a = $this->households->head('active');
        $user = $a['scenario']['tenant']['user_id'];
        $url = '/tenant/household/' . $a['household_id'] . '/members';
        $this->actingAs($user)->post($url, HouseholdFactory::memberForm('spouse'))->assertRedirect('/tenant/household');

        $second = HouseholdFactory::memberForm('spouse');
        $this->actingAs($user)->post($url, $second)->follow()->assertSee('SPOUSE_ALREADY_REGISTERED');
        $this->assertSame(1, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM household_members WHERE household_id = ? AND relationship = \'spouse\' AND status = \'active\'',
            [$a['household_id']],
        ));

        // After the first spouse is delisted, a new spouse can be registered.
        $spouse = $this->db
            ->fetchValue('SELECT id FROM household_members WHERE household_id = ? AND relationship = \'spouse\'', [$a['household_id']]);
        $this->actingAs($user)->post($url . '/' . $spouse . '/delist', ['reason' => 'Divorce finalised', 'outcome' => 'delisted']);
        $this->actingAs($user)->post($url, $second)->assertRedirect('/tenant/household');
        $this->assertNotNull($this->memberByHash($a['household_id'], $second['identity_number']));
    }

    public function testMemberValidationUsesTheSpecErrorCodes(): void
    {
        $a = $this->households->head('active');
        $user = $a['scenario']['tenant']['user_id'];
        $url = '/tenant/household/' . $a['household_id'] . '/members';
        $this->actingAs($user)->post($url, HouseholdFactory::memberForm('child', ['identity_number' => '12']))
            ->follow()->assertSee('INVALID_NATIONAL_ID');
        $this->actingAs($user)->post($url, HouseholdFactory::memberForm('landlord'))->follow()->assertSee('INVALID_RELATIONSHIP');
        // A child with only a birth certificate is accepted.
        $this->actingAs($user)
            ->post($url, HouseholdFactory::memberForm('child', ['id_type' => 'birth_certificate', 'identity_number' => 'BC 2017/99231']))
            ->assertRedirect('/tenant/household');
        $this->assertSame(1, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM household_members WHERE household_id = ? AND identity_kind = \'birth_certificate\'',
            [$a['household_id']],
        ));
        $this->assertAudited('household.member.add', 'success', $a['household_id']);
    }

    // ------------------------------------------------------------------ TC40

    public function testTc40TheHeadCannotBeDelistedAndDissolvingWaitsForEveryoneElse(): void
    {
        $a = $this->households->head('active');
        $user = $a['scenario']['tenant']['user_id'];
        $base = '/tenant/household/' . $a['household_id'];
        $this->actingAs($user)->post($base . '/members', HouseholdFactory::memberForm('child'));
        $child = $this->db->fetchValue('SELECT id FROM household_members WHERE household_id = ? AND relationship = \'child\'', [$a['household_id']]);

        $this->actingAs($user)->post($base . '/members/' . $a['head_member_id'] . '/delist', ['reason' => 'Leaving', 'outcome' => 'delisted'])
            ->follow()->assertSee('CANNOT_DELIST_HOH');
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM household_members WHERE id = ?', [$a['head_member_id']]));

        $this->actingAs($user)->post($base . '/dissolve')->follow()->assertSee('Delist every other member');
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM households WHERE id = ?', [$a['household_id']]));

        $this->actingAs($user)->post($base . '/members/' . $child . '/delist', ['reason' => 'Moved out', 'outcome' => 'delisted']);
        $this->actingAs($user)->post($base . '/dissolve')->assertRedirect('/tenant/household');

        $household = $this->db->fetchOne('SELECT * FROM households WHERE id = ?', [$a['household_id']]);
        $this->assertSame('dissolved', $household['status']);
        $this->assertNotNull($household['dissolved_at']);
        $this->assertSame('delisted', $this->db->fetchValue('SELECT status FROM household_members WHERE id = ?', [$a['head_member_id']]));
        $this->assertSame(0, (int) $this->db
            ->fetchValue('SELECT COUNT(*) FROM household_active_identities WHERE household_id = ?', [$a['household_id']]));
        $this->assertAudited('household.dissolve', 'success', $a['household_id']);

        // A dissolved household is final, and its head is free to register a new one.
        $this->actingAs($user)->post('/tenant/household', ['tenancy_id' => $a['scenario']['tenancy_id']])->assertRedirect('/tenant/household');
        $this->assertSame(2, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM households WHERE head_tenant_profile_id = ?',
            [$a['scenario']['tenant']['profile_id']],
        ));
    }

    public function testDuplicateMessageNeverNamesAHousehold(): void
    {
        $this->assertStringNotContainsString('HH-', HouseholdService::DUPLICATE_MESSAGE);
        $this->assertStringContainsString('DUPLICATE_ACTIVE_TENANCY', HouseholdService::DUPLICATE_MESSAGE);
    }
}
