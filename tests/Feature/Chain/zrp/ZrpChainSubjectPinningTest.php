<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Core\Hasher;
use App\Repositories\ChainRecordRepository;
use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\IntegrityChecker;
use App\Services\Chain\RecordCanonicaliser;

/**
 * Review finding (high, "ZRP gating"): a subject added after the on-chain approval was released on a MySQL-only
 * decision, while the gate still passed and the view was logged as chain_verified. The chain never attested
 * which people a grant covers. CHAIN-ARCHITECTURE.md §18 fixes it:
 *  - a zrp_request commitment (schema v2) includes the subjects the officer asked about, so the docketHash the
 *    officer signs, and the digest the supervisor's decision pins, cover who the grant is about;
 *  - with the layer on, no one can be added to a grant (the officer's addition and the supervisor's approval are
 *    refused and audited; a denial still works): a new person needs a new request, signed and decided on chain;
 *  - the gate recomputes the stored request, subjects included, against the anchored commitment and the grant's
 *    docketHash read live, and releases only the subject rows that commitment covers ('record_changed' otherwise);
 *  - a subject is resolved from its committed identifier, never from the stored lookup hash alone;
 *  - an on-chain approval is applied only while the request still recomputes to what the officer signed.
 */
final class ZrpChainSubjectPinningTest extends ZrpChainTestCase
{
    /** @var array{user_id: string, profile_id: string, national_id: string, tvms_reference: string} */
    private array $alpha;

    /** @var array{user_id: string, profile_id: string, national_id: string, tvms_reference: string} */
    private array $bravo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alpha = $this->factory->tenant('identity_checked', [], '45-678901 D 23');
        $this->bravo = $this->factory->tenant('identity_checked', [], '63-112233 K 07');
    }

    private function grantForAlpha(): string
    {
        return $this->grantOnChain([['national_id' => $this->alpha['national_id'], 'label' => 'Person Alpha']]);
    }

    /**
     * @return array<string, mixed> the last zrp.access.denied_by_chain context
     */
    private function lastRefusal(): array
    {
        $entries = $this->auditEntries('zrp.access.denied_by_chain');
        $this->assertNotSame([], $entries);

        return (array) json_decode((string) $entries[count($entries) - 1]['context'], true);
    }

    public function testTheRequestCommitmentCoversThePeopleItIsAbout(): void
    {
        $id = $this->grantForAlpha();
        $anchor = $this->latestAnchor($id, ChainActions::REQUEST_ACCESS);

        $this->assertSame(2, (int) $anchor['schema_version'], 'zrp_request is schema version 2');
        $canonical = json_decode($this->factory->crypto()->decrypt((string) $anchor['canonical_encrypted']), true);
        $this->assertSame(2, $canonical['v']);
        $this->assertSame(['national_id:' . Hasher::normalise($this->alpha['national_id'], Hasher::KIND_NATIONAL_ID)], $canonical['subjects']);
        $this->assertSame(strtolower((string) $anchor['content_hash']), RecordCanonicaliser::hashRecord($canonical));
        // Nothing about the person reaches the calldata or the audit context: only the salted commitment.
        $normalised = Hasher::normalise($this->alpha['national_id'], Hasher::KIND_NATIONAL_ID);
        $this->assertStringNotContainsString(bin2hex($normalised), (string) $anchor['calldata']);
        foreach ($this->auditEntries('chain.anchor.prepare') as $entry) {
            $this->assertStringNotContainsString($normalised, (string) $entry['context']);
        }
    }

    public function testNoOneCanBeAddedToAGrantWhileTheChainLayerIsOn(): void
    {
        $id = $this->grantForAlpha();
        $subjectsBefore = count($this->db->fetchAll('SELECT id FROM investigative_access_subjects WHERE request_id = ?', [$id]));

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee('no one can be added to it')->assertDontSee('Request subject');
        $this->actingAs($this->team['officer_id'])->post('/zrp/cases/' . $id . '/subjects', [
            'subject_type' => 'national_id', 'subject_identifier' => $this->bravo['national_id'], 'subject_label' => 'Person Bravo',
        ])->assertRedirect('/zrp/cases/' . $id);

        $this->assertCount($subjectsBefore, $this->db->fetchAll('SELECT id FROM investigative_access_subjects WHERE request_id = ?', [$id]));
        $denied = $this->auditEntries('zrp.subject.request');
        $this->assertCount(1, $denied);
        $this->assertSame('denied', $denied[0]['outcome']);
        $this->assertSame('chain_subjects_fixed', json_decode((string) $denied[0]['context'], true)['reason']);
    }

    /**
     * The probe of the review: a pending addition (made before the layer was switched on, or by any other path) is
     * approved by a supervisor without a wallet. It is refused, nothing reaches the chain, and nobody new is shown.
     */
    public function testAPendingAdditionCannotBeApprovedOnAMysqlOnlyDecisionButCanBeDenied(): void
    {
        $id = $this->grantForAlpha();
        $subjectId = $this->zrp->subject($id, $this->team['officer_id'], ['national_id' => $this->bravo['national_id'], 'label' => 'Person Bravo']);
        $anchorsBefore = count($this->anchorsOf($id));

        $this->actingAs($this->team['supervisor2_id'])->get('/zrp/approvals')->assertOk()
            ->assertSee('an addition can only be denied')->assertDontSee('>Approve</button>', false);
        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/approvals/subjects/' . $subjectId, ['decision' => 'approve'])
            ->assertRedirect('/zrp/approvals');
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE id = ?', [$subjectId]));
        $this->assertCount($anchorsBefore, $this->anchorsOf($id), 'no chain step and no MySQL-only widening');
        $refused = $this->auditEntries('zrp.subject.decide');
        $this->assertSame('denied', $refused[count($refused) - 1]['outcome']);

        // The case, as the officer sees it, still covers Alpha only (the pending row is not part of the commitment,
        // so the gate withholds the whole case until it is denied).
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)->assertDontSee($this->bravo['tvms_reference']);
        $this->assertSame('record_changed', $this->lastRefusal()['reason']);

        // A denial grants nothing and is recorded as usual; the pending row stays part of the request, so the case
        // is still withheld: the request POTVMS holds is not the one the officer signed.
        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/approvals/subjects/' . $subjectId, ['decision' => 'deny'])
            ->assertRedirect('/zrp/approvals');
        $this->assertSame('denied', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE id = ?', [$subjectId]));
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)->assertDontSee($this->bravo['tvms_reference']);
        $this->assertSame(0, $this->viewsOf($this->bravo['profile_id']), 'Bravo was never released');
    }

    public function testAnApprovedSubjectInsertedBehindPotvmsBackIsNeverReleased(): void
    {
        $id = $this->grantForAlpha();
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()->assertSee($this->alpha['tvms_reference']);
        $viewsBefore = $this->auditCount('zrp.access.view');

        // Raw SQL: an approved subject row the chain never saw.
        $this->zrp->subject($id, $this->team['officer_id'], [
            'national_id' => $this->bravo['national_id'], 'label' => 'Person Bravo', 'status' => 'approved',
            'decided_by' => $this->team['supervisor2_id'],
        ]);

        $page = $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)
            ->assertSee('including the people it covers');
        $page->assertDontSee($this->bravo['tvms_reference'])->assertDontSee('Person Bravo')->assertDontSee($this->alpha['tvms_reference']);
        $refusal = $this->lastRefusal();
        $this->assertSame(
            ['reason' => 'record_changed', 'record_key' => ChainKeys::zrpRequestKey($id), 'required_scope' => 7, 'chain_status' => 'APPROVED'],
            $refusal,
        );
        $this->assertSame($viewsBefore, $this->auditCount('zrp.access.view'), 'no data released, no chain_verified view');
        $this->assertSame(0, $this->viewsOf($this->bravo['profile_id']));
    }

    public function testTheGrantOnChainMustHoldTheCommitmentPotvmsAnchored(): void
    {
        $id = $this->grantForAlpha();
        // An anchor row whose commitment was rewritten in MySQL (with a salt to match) no longer equals what the
        // chain holds: the live docketHash decides.
        $this->chain->onView('InvestigativeAccess', 'grantOf', function (array $args): array {
            $grant = $this->grantAsIndexed($args);
            $grant[0][0] = '0x' . str_repeat('ab', 32);

            return $grant;
        });

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)->assertDontSee($this->alpha['tvms_reference']);
        $this->assertSame('record_changed', $this->lastRefusal()['reason']);
    }

    public function testASubjectIsResolvedFromItsCommittedIdentifierNotFromTheStoredLookupHash(): void
    {
        $id = $this->grantForAlpha();
        // Raw SQL: the lookup hash of Alpha's row is repointed at Bravo; the committed identifier is untouched.
        $bravoHash = $this->factory->hasher()->lookup($this->bravo['national_id'], Hasher::KIND_NATIONAL_ID);
        $this->db->run('UPDATE investigative_access_subjects SET subject_national_id_hash = ? WHERE request_id = ?', [$bravoHash, $id]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee($this->alpha['tvms_reference'])->assertDontSee($this->bravo['tvms_reference']);
        $this->assertSame(0, $this->viewsOf($this->bravo['profile_id']));
        $this->assertSame(1, $this->viewsOf($this->alpha['profile_id']));
    }

    public function testAnOnChainApprovalIsNotAppliedToARequestWhoseSubjectsChangedSinceTheOfficerSigned(): void
    {
        $id = $this->requestOnChain([], [['national_id' => $this->alpha['national_id'], 'label' => 'Person Alpha']]);
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'approve', 'approve_identity_summary' => '1', 'approve_current_residence' => '1', 'approve_tenancy_history' => '1',
        ])->assertRedirect('/zrp/review/' . $id);
        $decision = $this->latestAnchor($id, ChainActions::DECIDE_ACCESS);

        // Between the supervisor's signature and its application, a pending subject appears in MySQL.
        $bravoRow = $this->zrp->subject($id, $this->team['officer_id'], ['national_id' => $this->bravo['national_id']]);
        $this->confirmDecision((string) $decision['id']);
        $this->sync();

        $anchor = (array) $this->db->fetchOne('SELECT applied_at, apply_error FROM chain_anchors WHERE id = ?', [$decision['id']]);
        $this->assertNull($anchor['applied_at']);
        $this->assertSame('record_changed', $anchor['apply_error']);
        $this->assertSame('pending', $this->requestRow($id)['status'], 'the chain decided another request: nothing is approved');
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE id = ?', [$bravoRow]));
    }

    public function testTheIntegrityDiffOfAZrpRequestNamesFieldsButNeverShowsTheAdministratorTheirValues(): void
    {
        $id = $this->grantForAlpha();
        $this->zrp->subject($id, $this->team['officer_id'], ['national_id' => $this->bravo['national_id'], 'status' => 'approved']);
        $admin = $this->factory->user('platform_admin');

        $page = $this->actingAs($admin)->get('/admin/chain/integrity/zrp_request/' . $id)->assertOk()
            ->assertSee('subjects')->assertSee('Withheld: an investigative record');
        foreach ([$this->alpha['national_id'], $this->bravo['national_id']] as $nationalId) {
            $page->assertDontSee(Hasher::normalise($nationalId, Hasher::KIND_NATIONAL_ID));
        }
        $inspect = $this->auditEntries('chain.integrity.inspect');
        $this->assertSame(['subjects'], json_decode((string) $inspect[count($inspect) - 1]['context'], true)['fields']);
    }

    /**
     * A request committed before §18 (schema v1: no subjects) carries no statement of who it covers, so its grant
     * releases nothing, a supervisor cannot pin it any more, and the integrity checker re-checks it as v1 (what
     * it did commit) instead of calling the grown schema tampering.
     */
    public function testARequestCommittedUnderSchemaV1ReleasesNobodyAndIsNeverCalledTampered(): void
    {
        $id = $this->grantForAlpha();
        $request = $this->latestAnchor($id, ChainActions::REQUEST_ACCESS);
        $row = (array) $this->app()->get(ChainRecordRepository::class)->zrpRequest($id);
        $v1 = $this->app()->get(ChainRecordBuilder::class)->zrpRequestV1Commitment($row, (string) $request['salt']);
        $this->assertNotSame(strtolower((string) $request['content_hash']), $v1, 'v1 and v2 commit differently');
        // The anchor as it was made before the schema grew: v1, its commitment without the people.
        $this->db->run('UPDATE chain_anchors SET schema_version = 1, content_hash = ? WHERE id = ?', [$v1, $request['id']]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)
            ->assertSee('before POTVMS pinned the people a request covers')->assertDontSee($this->alpha['tvms_reference']);
        $this->assertSame('subjects_unpinned', $this->lastRefusal()['reason']);

        $supervisor = $this->user($this->team['supervisor_id']);
        try {
            $this->app()->get(AnchorService::class)->prepare(ChainActions::DECIDE_ACCESS, ['id' => $id], $supervisor, ['approved' => false]);
            $this->fail('a v1 commitment cannot be pinned by a decision any more');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('schema_superseded', $e->reason);
        }

        $checked = $this->app()->get(IntegrityChecker::class)->inspect('zrp_request', $id, false);
        $this->assertNotNull($checked);
        $this->assertSame(IntegrityChecker::MATCH, $checked['state'], 'recomputed as v1: what it committed still matches');
        $this->assertSame([['code' => 'older_schema', 'schema_version' => 1]], $checked['findings']);
        $this->assertSame([], $checked['diff'], 'no field of v1 changed; subjects were never part of it');
    }

    /**
     * How many zrp.access.view entries named this tenant profile.
     */
    private function viewsOf(string $profileId): int
    {
        $count = 0;
        foreach ($this->auditEntries('zrp.access.view') as $entry) {
            $context = (array) json_decode((string) $entry['context'], true);
            if (($context['tenant_profile_id'] ?? null) === $profileId) {
                $count++;
            }
        }

        return $count;
    }
}
