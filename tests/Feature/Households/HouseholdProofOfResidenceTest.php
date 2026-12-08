<?php

declare(strict_types=1);

namespace Tests\Feature\Households;

use App\Core\Hasher;
use App\Jobs\JobRunner;
use App\Services\HouseholdPorService;
use Tests\Support\FeatureTestCase;
use Tests\Support\HouseholdFactory;

/**
 * Household proof of residence (new-upgrade/IMPLEMENTATION-PLAN.md §3 rules 4–5, §1 A8).
 *
 * TC41 a proof is an immutable snapshot: later member changes never alter it; every download is
 *      counted and audited
 * TC42 a proof is generated only for an active (verified) household; when the head's tenancy ends
 *      the household is suspended (tenancy end hook and daily job) and its proofs read as expired
 * TC43 the public household check shows no personal data and is audited anonymously
 */
final class HouseholdProofOfResidenceTest extends FeatureTestCase
{
    private HouseholdFactory $households;

    protected function setUp(): void
    {
        parent::setUp();
        $this->households = new HouseholdFactory($this->factory);
    }

    /**
     * An active household with one child, and a generated proof.
     *
     * @return array{head: array<string, mixed>, user: string, proof: array<string, mixed>, child: array<string, string>}
     */
    private function withProof(): array
    {
        $head = $this->households->head('active');
        $user = $head['scenario']['tenant']['user_id'];
        $child = HouseholdFactory::memberForm('child', ['full_name' => 'Rumbidzai Snapshot']);
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/members', $child)->assertRedirect('/tenant/household');
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/proofs')->assertRedirect('/tenant/household');
        $proof = $this->db->fetchOne('SELECT * FROM household_por WHERE household_id = ?', [$head['household_id']]);
        $this->assertNotNull($proof);

        return ['head' => $head, 'user' => $user, 'proof' => $proof, 'child' => $child];
    }

    private function token(array $proof): string
    {
        return $this->factory->crypto()->decrypt((string) $proof['token_encrypted']);
    }

    // ------------------------------------------------------------------ TC41

    public function testTc41AProofIsAnImmutableSnapshotAndDownloadsAreCountedAndAudited(): void
    {
        ['head' => $head, 'user' => $user, 'proof' => $proof, 'child' => $child] = $this->withProof();

        $this->assertMatchesRegularExpression('/^HPOR-\d{4}-[A-Z2-9]{6}$/', $proof['reference']);
        $this->assertSame(2, (int) $proof['member_count']);
        $this->assertSame(date('Y-m-d', strtotime('+180 days')), $proof['valid_to'], 'household_por_validity_days default');
        $this->assertSame(64, strlen((string) $proof['document_sha256']));
        $this->assertAudited('household.por.generate', 'success', $proof['id']);

        $service = $this->container()->get(HouseholdPorService::class);
        $snapshot = $service->snapshot($proof);
        $names = array_column($snapshot['members'], 'name');
        $this->assertContains('Rumbidzai Snapshot', $names);
        $plainChild = Hasher::normalise($child['identity_number'], Hasher::KIND_NATIONAL_ID);
        $this->assertStringNotContainsString($plainChild, json_encode($snapshot), 'Only masked numbers are frozen.');
        $this->assertStringNotContainsString('Rumbidzai', (string) $proof['member_snapshot_encrypted']);

        // Later changes: another member joins, the child is delisted. The proof does not change.
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/members', HouseholdFactory::memberForm('spouse'));
        $childId = $this->db
            ->fetchValue('SELECT id FROM household_members WHERE household_id = ? AND relationship = \'child\'', [$head['household_id']]);
        $this->actingAs($user)
            ->post('/tenant/household/' . $head['household_id'] . '/members/' . $childId
                . '/delist', ['reason' => 'Moved away', 'outcome' => 'delisted']);
        $after = $this->db->fetchOne('SELECT * FROM household_por WHERE id = ?', [$proof['id']]);
        $this->assertSame($proof['member_snapshot_encrypted'], $after['member_snapshot_encrypted']);
        $this->assertSame(2, (int) $after['member_count']);
        $this->assertContains('Rumbidzai Snapshot', array_column($service->snapshot($after)['members'], 'name'));

        // The database refuses to rewrite what a proof certifies.
        try {
            $this->db->run('UPDATE household_por SET member_count = 9 WHERE id = ?', [$proof['id']]);
            $this->fail('A proof was rewritten.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('immutable snapshot', $e->getMessage());
        }

        // Downloads: each one counted and audited.
        foreach ([1, 2] as $n) {
            $response = $this->actingAs($user)->get('/tenant/household/proofs/' . $proof['id'] . '/download')->assertOk();
            $this->assertSame('application/pdf', $response->response->header('Content-Type'));
            $this->assertSame($n, (int) $this->db->fetchValue('SELECT download_count FROM household_por WHERE id = ?', [$proof['id']]));
        }
        $this->assertNotNull($this->db->fetchValue('SELECT last_downloaded_at FROM household_por WHERE id = ?', [$proof['id']]));
        $this->assertSame(2, $this->auditCount('household.por.download'));

        // Each generation is a new document with a new reference and token.
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/proofs');
        $proofs = $this->db->fetchAll('SELECT reference, token_hash FROM household_por WHERE household_id = ?', [$head['household_id']]);
        $this->assertCount(2, $proofs);
        $this->assertNotSame($proofs[0]['reference'], $proofs[1]['reference']);
        $this->assertNotSame($proofs[0]['token_hash'], $proofs[1]['token_hash']);
    }

    public function testTc41TheValidityNeverOutlivesTheTenancy(): void
    {
        $head = $this->households->head('active');
        $end = date('Y-m-d', strtotime('+20 days'));
        $this->db->run('UPDATE tenancies SET end_date = ? WHERE id = ?', [$end, $head['scenario']['tenancy_id']]);
        $user = $head['scenario']['tenant']['user_id'];
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/members', HouseholdFactory::memberForm('child'));
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/proofs');
        $this->assertSame($end, $this->db->fetchValue('SELECT valid_to FROM household_por WHERE household_id = ?', [$head['household_id']]));
    }

    // ------------------------------------------------------------------ TC42

    public function testTc42OnlyAnActiveHouseholdWithMembersGetsAProof(): void
    {
        $pending = $this->households->head('pending_verification');
        $user = $pending['scenario']['tenant']['user_id'];
        $this->actingAs($user)->post('/tenant/household/' . $pending['household_id'] . '/members', HouseholdFactory::memberForm('child'));
        $this->actingAs($user)->post('/tenant/household/' . $pending['household_id'] . '/proofs')->follow()->assertSee('HOUSEHOLD_NOT_ACTIVE');

        $alone = $this->households->head('active');
        $this->actingAs($alone['scenario']['tenant']['user_id'])->post('/tenant/household/' . $alone['household_id'] . '/proofs')
            ->follow()->assertSee('at least one member besides yourself');

        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM household_por WHERE household_id IN (?, ?)',
            [$pending['household_id'], $alone['household_id']],
        ));
    }

    public function testTc42EndingTheHeadsTenancySuspendsTheHouseholdAndItsProofsReadExpired(): void
    {
        ['head' => $head, 'user' => $user, 'proof' => $proof] = $this->withProof();
        $token = $this->token($proof);

        $this->actingAs($head['scenario']['landlord_id'])->post('/landlord/tenancies/' . $head['scenario']['tenancy_id'] . '/terminate', [
            'terminate_reason' => 'Lease breached by agreement',
        ])->assertRedirect();
        $this->assertSame('terminated', $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$head['scenario']['tenancy_id']]));

        $household = $this->db->fetchOne('SELECT * FROM households WHERE id = ?', [$head['household_id']]);
        $this->assertSame('suspended', $household['status']);
        $this->assertSame('tenancy_ended', $household['suspension_reason']);
        $this->assertSame('archived', $this->db->fetchValue('SELECT status FROM household_por WHERE id = ?', [$proof['id']]));
        $this->assertAudited('household.suspend', 'success', $head['household_id']);

        $this->asGuest()->get('/verify/household/' . $token)->assertOk()->assertSee('Expired');
        $this->actingAs($user)->get('/tenant/household/proofs/' . $proof['id'] . '/download')->assertRedirect('/tenant/household');
        $this->assertAudited('household.por.download', 'failed', $proof['id']);
        $this->actingAs($user)->post('/tenant/household/' . $head['household_id'] . '/proofs')->follow()->assertSee('HOUSEHOLD_NOT_ACTIVE');
        $this->actingAs($user)->get('/tenant/household')->assertOk()->assertSee('This household is suspended');
    }

    public function testTc42TheDailyJobSuspendsHouseholdsWhoseTenancyEndedAnotherWay(): void
    {
        $ended = $this->households->head('active');
        $current = $this->households->head('active');
        $this->db->run('UPDATE tenancies SET status = \'ended\', ended_at = NOW() WHERE id = ?', [$ended['scenario']['tenancy_id']]);

        $container = $this->container();
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');
        $jobs = $runner->discover();
        $this->assertArrayHasKey('suspend-ended-households', $jobs);
        [$ok, $summary] = $runner->run($jobs['suspend-ended-households']);

        $this->assertTrue($ok, $summary);
        $this->assertSame('suspended', $this->db->fetchValue('SELECT status FROM households WHERE id = ?', [$ended['household_id']]));
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM households WHERE id = ?', [$current['household_id']]));
        $entry = array_values(array_filter($this
            ->auditEntries('household.suspend'), static fn (array $e): bool => $e['subject_id'] === $ended['household_id']))[0];
        $this->assertSame('system', $entry['actor_role']);
        [, $again] = $runner->run($jobs['suspend-ended-households']);
        $this->assertSame('suspended 0 household(s)', $again);
    }

    public function testASuspendedHouseholdMovesToTheHeadsNewTenancyAndWaitsForVerification(): void
    {
        $head = $this->households->head('active');
        $scenario = $head['scenario'];
        $this->db->run('UPDATE tenancies SET status = \'ended\', ended_at = NOW() WHERE id = ?', [$scenario['tenancy_id']]);
        $this->db->run('UPDATE households SET status = \'suspended\', suspended_at = NOW() WHERE id = ?', [$head['household_id']]);
        $property = $this->factory->property($scenario['institution_id'], $scenario['landlord_id']);
        $newTenancy = $this->factory->tenancy($property, $scenario['tenant']['profile_id']);

        $this->actingAs($scenario['tenant']['user_id'])->get('/tenant/household')->assertOk()->assertSee('Move the household');
        $this->actingAs($scenario['tenant']['user_id'])->post('/tenant/household/' . $head['household_id'] . '/relink', ['tenancy_id' => $newTenancy])
            ->assertRedirect('/tenant/household');
        $household = $this->db->fetchOne('SELECT * FROM households WHERE id = ?', [$head['household_id']]);
        $this->assertSame('pending_verification', $household['status']);
        $this->assertSame($newTenancy, $household['tenancy_id']);
        $this->assertNull($household['verified_at']);
        $this->assertAudited('household.relink', 'success', $head['household_id']);
    }

    // ------------------------------------------------------------------ TC43

    public function testTc43ThePublicCheckShowsNoPersonalData(): void
    {
        ['head' => $head, 'proof' => $proof, 'child' => $child] = $this->withProof();
        $token = $this->token($proof);
        $householdRef = (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$head['household_id']]);
        $headName = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$head['scenario']['tenant']['profile_id']],
        ));
        $masked = substr(Hasher::normalise($child['identity_number'], Hasher::KIND_NATIONAL_ID), -3);

        $page = $this->asGuest()->get('/verify/household/' . $token)->assertOk();
        $page->assertSee('Valid')->assertSee($proof['reference'])->assertSee($householdRef)->assertSee('Members listed');
        foreach ([$headName, 'Rumbidzai', '12 Test Avenue', '•••' . $masked, $head['scenario']['tenant']['national_id']] as $private) {
            $page->assertDontSee($private);
        }

        $entry = $this->auditEntries('household_verify.lookup')[0];
        $this->assertSame('success', $entry['outcome']);
        $this->assertNull($entry['actor_user_id']);
        $this->assertNull($entry['ip_address']);
        $this->assertStringNotContainsString($token, (string) $entry['query_digest'] . (string) $entry['context']);

        $this->asGuest()->get('/verify/household/not-a-real-token')->assertOk()->assertSee('Not found');
        $this->assertAudited('household_verify.lookup', 'no_match');
    }

    public function testThePdfListsMembersWithMaskedIdentityNumbersOnly(): void
    {
        ['proof' => $proof, 'child' => $child] = $this->withProof();
        $service = $this->container()->get(HouseholdPorService::class);
        $snapshot = $service->snapshot($proof);
        $html = $this->container()->get(\App\Services\HouseholdPorPdfBuilder::class)->html([
            'reference' => $proof['reference'],
            'household_reference' => $snapshot['household_reference'],
            'head_name' => $snapshot['head_name'],
            'address' => $snapshot['address'],
            'city' => $snapshot['city'],
            'members' => $snapshot['members'],
            'valid_from' => $proof['valid_from'],
            'valid_to' => $proof['valid_to'],
            'issued_at' => $proof['issued_at'],
            'verify_url' => $service->verifyUrl($this->token($proof)),
        ]);
        $this->assertStringContainsString('Rumbidzai Snapshot', $html);
        $this->assertStringContainsString('/verify/household/', $html);
        $this->assertStringNotContainsString(Hasher::normalise($child['identity_number'], Hasher::KIND_NATIONAL_ID), $html);
    }
}
