<?php

declare(strict_types=1);

namespace Tests\Feature\Households;

use App\Core\Hasher;
use App\Services\HouseholdMemberPorPdfBuilder;
use App\Services\HouseholdMemberPorService;
use App\Services\KeyRotationService;
use Tests\Support\FeatureTestCase;
use Tests\Support\HouseholdFactory;

/**
 * Individual (member) proof of residence (new-upgrade/IMPLEMENTATION-NOTES.md §8; migration 196).
 *
 * TC80 generation rights: the head for any active member (people without an account included) and
 *      for themself, the administrator for any member, a member with a linked account for themself
 *      only; other tenants, landlords and institution roles get 403
 * TC81 a proof is an immutable snapshot (member name, relationship, head, references, address, masked
 *      identity number); later changes never alter it; the database refuses to rewrite it
 * TC82 delisting (or an administrator's mandated delisting) revokes the member's proofs: the public
 *      check reads Revoked and the download is refused and audited
 * TC83 suspending the household archives the proofs (they read Expired); dissolving it revokes them
 * TC84 only an active (verified) household with a current tenancy gets a proof, only for an active member
 * TC85 the public member check shows status, references, dates and the relationship type, never a name,
 *      an address or an identity number; it is audited anonymously
 * TC86 every download (and inline print view) is counted and audited with no personal data in the context
 * TC87 identity numbers are masked on the document and in the snapshot; the token hash is in the key
 *      rotation map
 */
final class HouseholdMemberProofOfResidenceTest extends FeatureTestCase
{
    private HouseholdFactory $households;

    protected function setUp(): void
    {
        parent::setUp();
        $this->households = new HouseholdFactory($this->factory);
    }

    /**
     * An active household with a spouse (no account) and a child.
     *
     * @return array{head: array<string, mixed>, user: string, base: string, spouse: string, child: string,
     *     spouseForm: array<string, string>}
     */
    private function household(): array
    {
        $head = $this->households->head('active');
        $user = $head['scenario']['tenant']['user_id'];
        $base = '/tenant/household/' . $head['household_id'];
        $spouseForm = HouseholdFactory::memberForm('spouse', ['full_name' => 'Rudo Individual']);
        $this->actingAs($user)->post($base . '/members', $spouseForm)->assertRedirect('/tenant/household');
        $this->actingAs($user)->post($base . '/members', HouseholdFactory::memberForm('child', ['full_name' => 'Tino Individual']))
            ->assertRedirect('/tenant/household');
        $spouse = (string) $this->db->fetchValue(
            'SELECT id FROM household_members WHERE household_id = ? AND relationship = \'spouse\'',
            [$head['household_id']],
        );
        $child = (string) $this->db->fetchValue(
            'SELECT id FROM household_members WHERE household_id = ? AND relationship = \'child\'',
            [$head['household_id']],
        );

        return ['head' => $head, 'user' => $user, 'base' => $base, 'spouse' => $spouse, 'child' => $child, 'spouseForm' => $spouseForm];
    }

    /**
     * @return array<string, mixed>
     */
    private function proofOf(string $memberId): array
    {
        $proof = $this->db->fetchOne('SELECT * FROM household_member_por WHERE member_id = ? ORDER BY issued_at DESC, id LIMIT 1', [$memberId]);
        $this->assertNotNull($proof, 'No individual proof was stored.');

        return $proof;
    }

    private function token(array $proof): string
    {
        return $this->factory->crypto()->decrypt((string) $proof['token_encrypted']);
    }

    private function headName(array $head): string
    {
        return $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$head['scenario']['tenant']['profile_id']],
        ));
    }

    // ------------------------------------------------------------------ TC80

    public function testTc80TheHeadGeneratesForAnyMemberAndThemself(): void
    {
        ['head' => $head, 'user' => $user, 'base' => $base, 'spouse' => $spouse] = $this->household();

        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs')->assertRedirect('/tenant/household');
        $proof = $this->proofOf($spouse);
        $this->assertMatchesRegularExpression('/^MPOR-\d{4}-[A-Z2-9]{6}$/', $proof['reference']);
        $this->assertSame('spouse', $proof['relationship']);
        $this->assertSame('head', $proof['issued_by_role']);
        $this->assertSame(64, strlen((string) $proof['document_sha256']));
        $this->assertSame(date('Y-m-d', strtotime('+180 days')), $proof['valid_to'], 'household_por_validity_days default');
        $this->assertAudited('household.member_por.generate', 'success', $proof['id']);

        $this->actingAs($user)->post($base . '/members/' . $head['head_member_id'] . '/proofs')->assertRedirect();
        $this->assertSame('head_of_household', $this->proofOf((string) $head['head_member_id'])['relationship']);

        $page = $this->actingAs($user)->get('/tenant/household')->assertOk();
        $page->assertSee('Individual proofs of residence')->assertSee('Household proof of residence')->assertSee($proof['reference']);
    }

    public function testTc80OtherTenantsLandlordsAndInstitutionsCannotGenerateOrDownload(): void
    {
        ['user' => $user, 'base' => $base, 'spouse' => $spouse, 'head' => $head] = $this->household();
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $proof = $this->proofOf($spouse);

        $stranger = $this->factory->tenant()['user_id'];
        $this->actingAs($stranger)->post($base . '/members/' . $spouse . '/proofs')->assertForbidden();
        $this->actingAs($stranger)->get('/tenant/household/member-proofs/' . $proof['id'] . '/download')->assertForbidden();
        foreach (['landlord', 'institution.verifier', 'institution.officer', 'institution.auditor'] as $role) {
            $other = $this->factory->user($role);
            $this->actingAs($other)->post($base . '/members/' . $spouse . '/proofs')->assertForbidden();
            $this->actingAs($other)->get('/tenant/household/member-proofs/' . $proof['id'] . '/download')->assertForbidden();
            $this->actingAs($other)->post('/admin/households/' . $head['household_id'] . '/member-proofs', ['member' => $spouse])->assertForbidden();
            $this->actingAs($other)->get('/admin/households/member-proofs/' . $proof['id'] . '/download')->assertForbidden();
        }
        // The landlord of the tenancy too.
        $this->actingAs($head['scenario']['landlord_id'])->get('/tenant/household/member-proofs/' . $proof['id'] . '/download')
            ->assertForbidden();
        $count = $this->db->fetchValue('SELECT COUNT(*) FROM household_member_por WHERE household_id = ?', [$head['household_id']]);
        $this->assertSame(1, (int) $count);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT download_count FROM household_member_por WHERE id = ?', [$proof['id']]));
    }

    public function testTc80AMemberWithAnAccountGeneratesTheirOwnOnly(): void
    {
        $head = $this->households->head('active');
        $user = $head['scenario']['tenant']['user_id'];
        $base = '/tenant/household/' . $head['household_id'];
        $member = $this->factory->tenant('identity_checked');
        $this->actingAs($user)->post($base . '/members', HouseholdFactory::memberForm('spouse', [
            'full_name' => 'Spouse With Account',
            'identity_number' => $member['national_id'],
        ]))->assertRedirect('/tenant/household');
        $this->actingAs($user)->post($base . '/members', HouseholdFactory::memberForm('child'));
        $memberOf = fn (string $relationship): string => (string) $this->db->fetchValue(
            'SELECT id FROM household_members WHERE household_id = ? AND relationship = ?',
            [$head['household_id'], $relationship],
        );
        $spouse = $memberOf('spouse');
        $child = $memberOf('child');

        $this->actingAs($member['user_id'])->get('/tenant/household')->assertOk()
            ->assertSee('Your individual proof of residence')->assertSee('Generate my proof');
        $this->actingAs($member['user_id'])->post($base . '/members/' . $spouse . '/proofs')->assertRedirect('/tenant/household');
        $own = $this->proofOf($spouse);
        $this->assertSame('member', $own['issued_by_role']);
        $this->assertSame($member['user_id'], $own['issued_by']);
        $this->actingAs($member['user_id'])->get('/tenant/household/member-proofs/' . $own['id'] . '/download')->assertOk();
        $this->actingAs($member['user_id'])->get('/tenant/household')->assertOk()->assertSee($own['reference']);

        // Not for another member, and not another member's proof.
        $this->actingAs($member['user_id'])->post($base . '/members/' . $child . '/proofs')->assertForbidden();
        $this->actingAs($user)->post($base . '/members/' . $child . '/proofs');
        $childProof = $this->proofOf($child);
        $this->actingAs($member['user_id'])->get('/tenant/household/member-proofs/' . $childProof['id'] . '/download')->assertForbidden();
        $this->actingAs($member['user_id'])->post($base . '/members/' . $head['head_member_id'] . '/proofs')->assertForbidden();
    }

    public function testTc80TheAdministratorGeneratesAndDownloadsForAnyMember(): void
    {
        ['head' => $head, 'child' => $child] = $this->household();
        $admin = $this->factory->user('platform_admin');
        $back = '/admin/households/' . $head['household_id'];

        $this->actingAs($admin)->post($back . '/member-proofs', ['member' => $child])->assertRedirect($back);
        $proof = $this->proofOf($child);
        $this->assertSame('admin', $proof['issued_by_role']);
        $this->actingAs($admin)->get($back)->assertOk()->assertSee('Individual proofs of residence')->assertSee($proof['reference'])
            ->assertSee('Tino Individual');
        $this->actingAs($admin)->get('/admin/households/member-proofs/' . $proof['id'] . '/download')->assertOk();
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT download_count FROM household_member_por WHERE id = ?', [$proof['id']]));
        // The head's tenant routes stay the head's: the administrator uses the admin routes.
        $this->actingAs($admin)->post('/tenant/household/' . $head['household_id'] . '/members/' . $child . '/proofs')->assertForbidden();
    }

    // ------------------------------------------------------------------ TC81

    public function testTc81AProofIsAnImmutableSnapshot(): void
    {
        ['head' => $head, 'user' => $user, 'base' => $base, 'spouse' => $spouse, 'child' => $child] = $this->household();
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $proof = $this->proofOf($spouse);
        $service = $this->container()->get(HouseholdMemberPorService::class);
        $snapshot = $service->snapshot($proof);
        $householdRef = (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$head['household_id']]);
        $tenancyRef = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$head['scenario']['tenancy_id']]);

        $this->assertSame('Rudo Individual', $snapshot['name']);
        $this->assertSame('spouse', $snapshot['relationship']);
        $this->assertSame($this->headName($head), $snapshot['head_name']);
        $this->assertSame($householdRef, $snapshot['household_reference']);
        $this->assertSame($tenancyRef, $snapshot['tenancy_reference']);
        $this->assertStringContainsString('12 Test Avenue', $snapshot['address']);
        $this->assertStringNotContainsString('Rudo', (string) $proof['snapshot_encrypted']);

        // Later changes (a member leaves, the head's name changes) never alter the frozen proof.
        $this->actingAs($user)->post($base . '/members/' . $child . '/delist', ['reason' => 'Moved away', 'outcome' => 'delisted']);
        $this->db->run('UPDATE tenant_profiles SET full_name_encrypted = ? WHERE id = ?', [
            $this->factory->crypto()->encrypt('Renamed Head'),
            $head['scenario']['tenant']['profile_id'],
        ]);
        $after = $this->db->fetchOne('SELECT * FROM household_member_por WHERE id = ?', [$proof['id']]);
        $this->assertSame($proof['snapshot_encrypted'], $after['snapshot_encrypted']);
        $this->assertSame($snapshot, $service->snapshot($after));

        // The database refuses to rewrite what it certifies, and never deletes it.
        foreach (
            [
                'UPDATE household_member_por SET valid_to = \'2099-01-01\' WHERE id = ?' => 'immutable snapshot',
                'UPDATE household_member_por SET relationship = \'child\' WHERE id = ?' => 'immutable snapshot',
                'DELETE FROM household_member_por WHERE id = ?' => 'never deleted',
            ] as $sql => $message
        ) {
            try {
                $this->db->run($sql, [$proof['id']]);
                $this->fail('An individual proof was rewritten: ' . $sql);
            } catch (\PDOException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        // Each generation is a new document with a new reference and token.
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $rows = $this->db->fetchAll('SELECT reference, token_hash FROM household_member_por WHERE member_id = ?', [$spouse]);
        $this->assertCount(2, $rows);
        $this->assertNotSame($rows[0]['reference'], $rows[1]['reference']);
        $this->assertNotSame($rows[0]['token_hash'], $rows[1]['token_hash']);
    }

    // ------------------------------------------------------------------ TC82

    public function testTc82DelistingRevokesTheMembersProofs(): void
    {
        ['user' => $user, 'base' => $base, 'spouse' => $spouse, 'child' => $child, 'head' => $head] = $this->household();
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $this->actingAs($user)->post($base . '/members/' . $child . '/proofs');
        $spouseProof = $this->proofOf($spouse);
        $childProof = $this->proofOf($child);

        $this->actingAs($user)->post($base . '/members/' . $spouse . '/delist', ['reason' => 'Moved out', 'outcome' => 'transferred'])
            ->assertRedirect('/tenant/household');
        $row = $this->db->fetchOne('SELECT status, revocation_reason, revoked_at FROM household_member_por WHERE id = ?', [$spouseProof['id']]);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('member_transferred', $row['revocation_reason']);
        $this->assertNotNull($row['revoked_at']);
        $this->assertSame('generated', $this->db->fetchValue('SELECT status FROM household_member_por WHERE id = ?', [$childProof['id']]));
        $delist = array_values(array_filter(
            $this->auditEntries('household.member.delist'),
            static fn (array $e): bool => $e['subject_id'] === $head['household_id'],
        ))[0];
        $this->assertSame(1, json_decode((string) $delist['context'], true)['member_proofs_revoked']);

        $this->asGuest()->get('/verify/member/' . $this->token($spouseProof))->assertOk()->assertSee('Revoked');
        $this->actingAs($user)->get('/tenant/household/member-proofs/' . $spouseProof['id'] . '/download')->assertRedirect('/tenant/household');
        $this->assertAudited('household.member_por.download', 'failed', $spouseProof['id']);
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs')->follow()->assertSee('MEMBER_NOT_FOUND_IN_HOUSEHOLD');

        // A revoked proof stays revoked.
        try {
            $this->db->run(
                'UPDATE household_member_por SET status = \'generated\', revoked_at = NULL, revocation_reason = NULL WHERE id = ?',
                [$spouseProof['id']],
            );
            $this->fail('A revoked proof came back.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('never changes status again', $e->getMessage());
        }

        // The administrator's mandated delisting revokes too.
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->post('/admin/households/' . $head['household_id'] . '/members/' . $child . '/delist', [
            'reason' => 'Irregular membership found on review',
        ])->assertRedirect();
        $reason = $this->db->fetchValue('SELECT revocation_reason FROM household_member_por WHERE id = ?', [$childProof['id']]);
        $this->assertSame('member_delisted', $reason);
    }

    // ------------------------------------------------------------------ TC83

    public function testTc83SuspendingExpiresAndDissolvingRevokes(): void
    {
        ['head' => $head, 'user' => $user, 'base' => $base, 'spouse' => $spouse] = $this->household();
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $proof = $this->proofOf($spouse);

        $this->actingAs($head['scenario']['landlord_id'])->post('/landlord/tenancies/' . $head['scenario']['tenancy_id'] . '/terminate', [
            'terminate_reason' => 'Lease breached by agreement',
        ])->assertRedirect();
        $this->assertSame('suspended', $this->db->fetchValue('SELECT status FROM households WHERE id = ?', [$head['household_id']]));
        $this->assertSame('archived', $this->db->fetchValue('SELECT status FROM household_member_por WHERE id = ?', [$proof['id']]));
        $suspend = $this->auditEntries('household.suspend');
        $this->assertSame(1, json_decode((string) end($suspend)['context'], true)['member_proofs_archived']);
        $this->asGuest()->get('/verify/member/' . $this->token($proof))->assertOk()->assertSee('Expired');
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs')->follow()->assertSee('HOUSEHOLD_NOT_ACTIVE');

        // Dissolving: the head's own proof (still live) is revoked.
        $other = $this->household();
        $this->actingAs($other['user'])->post($other['base'] . '/members/' . $other['head']['head_member_id'] . '/proofs');
        $headProof = $this->proofOf((string) $other['head']['head_member_id']);
        foreach ([$other['spouse'], $other['child']] as $memberId) {
            $this->actingAs($other['user'])
                ->post($other['base'] . '/members/' . $memberId . '/delist', ['reason' => 'Moved', 'outcome' => 'delisted']);
        }
        $this->actingAs($other['user'])->post($other['base'] . '/dissolve')->assertRedirect('/tenant/household');
        $this->assertSame(
            ['status' => 'revoked', 'revocation_reason' => 'household_dissolved'],
            $this->db->fetchOne('SELECT status, revocation_reason FROM household_member_por WHERE id = ?', [$headProof['id']]),
        );
        $this->asGuest()->get('/verify/member/' . $this->token($headProof))->assertOk()->assertSee('Revoked');
    }

    // ------------------------------------------------------------------ TC84

    public function testTc84OnlyAnActiveHouseholdAndAnActiveMemberGetAProof(): void
    {
        $pending = $this->households->head('pending_verification');
        $user = $pending['scenario']['tenant']['user_id'];
        $this->actingAs($user)->post('/tenant/household/' . $pending['household_id'] . '/members/' . $pending['head_member_id'] . '/proofs')
            ->follow()->assertSee('HOUSEHOLD_NOT_ACTIVE');

        $active = $this->household();
        $other = $this->household();
        // A member of another household, posted to this household's path.
        $this->actingAs($active['user'])->post($active['base'] . '/members/' . $other['spouse'] . '/proofs')->assertNotFound();
        $this->actingAs($active['user'])->post($active['base'] . '/members/not-a-uuid/proofs')->assertNotFound();

        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM household_member_por WHERE household_id IN (?, ?, ?)',
            [$pending['household_id'], $active['head']['household_id'], $other['head']['household_id']],
        ));
    }

    public function testTc84TheValidityNeverOutlivesTheTenancy(): void
    {
        ['head' => $head, 'user' => $user, 'base' => $base, 'child' => $child] = $this->household();
        $end = date('Y-m-d', strtotime('+15 days'));
        $this->db->run('UPDATE tenancies SET end_date = ? WHERE id = ?', [$end, $head['scenario']['tenancy_id']]);
        $this->actingAs($user)->post($base . '/members/' . $child . '/proofs');
        $this->assertSame($end, $this->proofOf($child)['valid_to']);
    }

    // ------------------------------------------------------------------ TC85

    public function testTc85ThePublicCheckShowsNoPersonalData(): void
    {
        ['head' => $head, 'user' => $user, 'base' => $base, 'spouse' => $spouse, 'spouseForm' => $form] = $this->household();
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $proof = $this->proofOf($spouse);
        $token = $this->token($proof);
        $householdRef = (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$head['household_id']]);
        $masked = substr(Hasher::normalise($form['identity_number'], Hasher::KIND_NATIONAL_ID), -3);

        $page = $this->asGuest()->get('/verify/member/' . $token)->assertOk();
        $page->assertSee('Valid')->assertSee($proof['reference'])->assertSee($householdRef)->assertSee('Spouse')
            ->assertSee('Individual proof of residence check');
        $hidden = ['Rudo', $this->headName($head), '12 Test Avenue', '•••' . $masked, $form['identity_number'],
            $head['scenario']['tenant']['national_id']];
        foreach ($hidden as $private) {
            $page->assertDontSee($private);
        }

        $entry = $this->auditEntries('household_member_verify.lookup')[0];
        $this->assertSame('success', $entry['outcome']);
        $this->assertNull($entry['actor_user_id']);
        $this->assertNull($entry['ip_address']);
        $this->assertStringNotContainsString($token, (string) $entry['query_digest'] . (string) $entry['context']);

        $this->asGuest()->get('/verify/member/not-a-real-token')->assertOk()->assertSee('Not found');
        $this->assertAudited('household_member_verify.lookup', 'no_match');
        // A household proof's token is not a member proof's token, and the reverse.
        $this->asGuest()->get('/verify/household/' . $token)->assertOk()->assertSee('Not found');
    }

    // ------------------------------------------------------------------ TC86

    public function testTc86DownloadsAndPrintsAreCountedAndAuditedWithoutPersonalData(): void
    {
        ['user' => $user, 'base' => $base, 'spouse' => $spouse] = $this->household();
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $proof = $this->proofOf($spouse);
        $url = '/tenant/household/member-proofs/' . $proof['id'] . '/download';

        $download = $this->actingAs($user)->get($url)->assertOk();
        $this->assertSame('application/pdf', $download->response->header('Content-Type'));
        $this->assertStringStartsWith('attachment;', (string) $download->response->header('Content-Disposition'));
        $print = $this->actingAs($user)->get($url, ['print' => '1'])->assertOk();
        $this->assertStringStartsWith('inline;', (string) $print->response->header('Content-Disposition'));
        $this->assertStringContainsString($proof['reference'] . '.pdf', (string) $print->response->header('Content-Disposition'));

        $row = $this->db->fetchOne('SELECT download_count, last_downloaded_at FROM household_member_por WHERE id = ?', [$proof['id']]);
        $this->assertSame(2, (int) $row['download_count']);
        $this->assertNotNull($row['last_downloaded_at']);
        $entries = $this->auditEntries('household.member_por.download');
        $this->assertCount(2, $entries);
        $modes = array_map(static fn (array $e): string => json_decode((string) $e['context'], true)['mode'], $entries);
        $this->assertSame(['download', 'print'], $modes);
        foreach ([...$entries, ...$this->auditEntries('household.member_por.generate')] as $entry) {
            $this->assertStringNotContainsString('Rudo', (string) $entry['context']);
            $this->assertStringNotContainsString('Test Avenue', (string) $entry['context']);
        }

        // An altered stored file is re-rendered from the snapshot (audited), never served altered.
        $path = $this->container()->get(\App\Core\Storage::class)->path((string) $proof['pdf_path']);
        file_put_contents($path, 'tampered');
        $this->actingAs($user)->get($url)->assertOk();
        $this->assertAudited('household.member_por.pdf_regenerated', 'success', $proof['id']);
        $this->assertNotSame('tampered', file_get_contents($path));
    }

    // ------------------------------------------------------------------ TC87

    public function testTc87TheDocumentSaysWhoAndHowWithAMaskedNumberOnly(): void
    {
        ['head' => $head, 'user' => $user, 'base' => $base, 'spouse' => $spouse, 'spouseForm' => $form] = $this->household();
        $this->actingAs($user)->post($base . '/members/' . $spouse . '/proofs');
        $proof = $this->proofOf($spouse);
        $service = $this->container()->get(HouseholdMemberPorService::class);
        $snapshot = $service->snapshot($proof);
        $number = Hasher::normalise($form['identity_number'], Hasher::KIND_NATIONAL_ID);

        $this->assertStringEndsWith(substr($number, -3), $snapshot['id_masked']);
        $this->assertStringNotContainsString($number, json_encode($snapshot, JSON_UNESCAPED_UNICODE));
        $html = $this->container()->get(HouseholdMemberPorPdfBuilder::class)
            ->html($service->documentData($proof, $snapshot, $this->token($proof)));
        $this->assertStringContainsString('INDIVIDUAL PROOF OF RESIDENCE', $html);
        $this->assertStringContainsString('This is to certify that', $html);
        $this->assertStringContainsString('Rudo Individual', $html);
        $this->assertStringContainsString('the spouse of', $html);
        $this->assertStringContainsString(e($this->headName($head)), $html);
        $this->assertStringContainsString((string) $snapshot['household_reference'], $html);
        $this->assertStringContainsString((string) $snapshot['tenancy_reference'], $html);
        $this->assertStringContainsString('/verify/member/', $html);
        $this->assertStringNotContainsString($number, $html);
        $this->assertStringNotContainsString($form['identity_number'], $html);

        $this->assertSame(['token_hash' => Hasher::KIND_TOKEN], KeyRotationService::HASH_SOURCES['household_member_por.token_encrypted']);
        $this->assertSame(['token_hash' => Hasher::KIND_TOKEN], KeyRotationService::HASH_SOURCES['household_por.token_encrypted']);
    }
}
