<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;

/**
 * Review finding [LOW] "admin free text copied into audit_logs.context": reasons and notes an
 * administrator types (suspend / deactivate / reactivate / role change / confirm access /
 * reset link / institution suspend and reactivate / identity review notes) must never be
 * written to the audit context, which is append-only and shown to oversight auditors (§5.13,
 * house rule: no free text or PII in context). The text stays in its own column where one
 * exists; the audit entry records only reason_length and reason_digest
 * (Hasher::digest(['reason' => text])), so an auditor can still match the stored text.
 */
final class AdminFreeTextAuditTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    /**
     * The newest entry for the action carries only the length and keyed digest of the text.
     */
    private function assertReasonDigested(string $action, string $text): void
    {
        $entries = $this->auditEntries($action);
        $this->assertNotEmpty($entries, "Expected an audit entry for {$action}");
        $raw = (string) end($entries)['context'];
        $this->assertStringNotContainsString($text, $raw, "{$action} copied free text into the audit context");
        $context = json_decode($raw, true);
        $this->assertIsArray($context);
        $this->assertArrayNotHasKey('reason', $context);
        $this->assertArrayNotHasKey('note', $context);
        $this->assertSame(mb_strlen($text), $context['reason_length']);
        $this->assertSame($this->factory->hasher()->digest(['reason' => $text]), $context['reason_digest']);
    }

    public function testAccountStatusReasonsStayInTheirColumnOnly(): void
    {
        $target = $this->factory->user('landlord');
        $this->actingAs($this->admin);

        $suspend = 'Complaint from tenant Farai Chikore about deposit';
        $this->post('/admin/users/' . $target . '/suspend', ['reason' => $suspend])->assertRedirect('/admin/users/' . $target);
        $this->assertSame($suspend, $this->db->fetchValue('SELECT status_reason FROM users WHERE id = ?', [$target]));
        $this->assertReasonDigested('account.suspend', $suspend);

        $reactivate = 'Complaint withdrawn after mediation';
        $this->post('/admin/users/' . $target . '/reactivate', ['reason' => $reactivate])->assertRedirect('/admin/users/' . $target);
        $this->assertReasonDigested('account.reactivate', $reactivate);

        $deactivate = 'Agency closed its Harare branch';
        $this->post('/admin/users/' . $target . '/deactivate', ['reason' => $deactivate])->assertRedirect('/admin/users/' . $target);
        $this->assertReasonDigested('account.deactivate', $deactivate);

        // The administrator still reads the reason on the account page.
        $this->get('/admin/users/' . $target)->assertOk()->assertSee($deactivate);
    }

    public function testRoleChangeConfirmAccessAndResetLinkReasonsAreDigested(): void
    {
        $zrp = $this->factory->institution('zrp', 'investigative');
        $officer = $this->factory->user('institution.officer', ['institution_id' => $zrp]);
        $flagged = $this->factory->user('landlord', ['review_flagged_at' => date('Y-m-d H:i:s')]);
        $this->actingAs($this->admin);

        $role = 'Promoted after the Mbare station audit';
        $this->post('/admin/users/' . $officer . '/institution-role', ['institution_role' => 'supervisor', 'reason' => $role])
            ->assertRedirect('/admin/users/' . $officer);
        $this->assertReasonDigested('account.role_change', $role);

        $confirm = 'Still manages 14 Samora Machel Ave';
        $this->post('/admin/users/' . $flagged . '/confirm-access', ['reason' => $confirm])->assertRedirect('/admin/users/review');
        $this->assertReasonDigested('account.access_confirmed', $confirm);

        $reset = 'Phoned the help desk from 0772 123 456';
        $this->post('/admin/users/' . $flagged . '/reset-link', ['reason' => $reset])->assertOk();
        $this->assertReasonDigested('account.reset_link_issued', $reset);
    }

    public function testInstitutionStatusReasonsAreDigested(): void
    {
        $bank = $this->factory->institution('bank', 'confirmation');
        $this->actingAs($this->admin);

        $suspend = 'Compliance officer J. Moyo reported misuse';
        $this->post('/admin/institutions/' . $bank . '/suspend', ['reason' => $suspend])->assertRedirect('/admin/institutions/' . $bank);
        $this->assertSame($suspend, $this->db->fetchValue('SELECT status_reason FROM institutions WHERE id = ?', [$bank]));
        $this->assertReasonDigested('institution.suspend', $suspend);

        $reactivate = 'Misuse report investigated and closed';
        $this->post('/admin/institutions/' . $bank . '/reactivate', ['reason' => $reactivate])->assertRedirect('/admin/institutions/' . $bank);
        $this->assertReasonDigested('institution.reactivate', $reactivate);
    }

    public function testIdentityReviewNotesAreDigested(): void
    {
        $accounts = new AccountsFactory($this->factory);
        $pending = $this->factory->tenant('pending');
        $checked = $this->factory->tenant('identity_checked');
        $request = $accounts->changeRequest($checked['profile_id'], 'full_name', 'Nyasha Tariro Dube');
        $this->actingAs($this->admin);

        $note = 'The ID photo shows Nyasha Dube, not the registered name.';
        $this->post('/admin/identity/' . $pending['profile_id'] . '/reject', ['note' => $note])->assertRedirect('/admin/identity');
        $this->assertSame($note, $this->db->fetchValue('SELECT identity_review_note FROM tenant_profiles WHERE id = ?', [$pending['profile_id']]));
        $this->assertReasonDigested('identity.review.reject', $note);

        $changeNote = 'Upload the marriage certificate showing the new surname.';
        $this->post('/admin/identity/changes/' . $request . '/reject', ['note' => $changeNote])
            ->assertRedirect('/admin/identity/changes/' . $request);
        $this->assertSame($changeNote, $this->db->fetchValue('SELECT review_note FROM identity_change_requests WHERE id = ?', [$request]));
        $this->assertReasonDigested('identity.change.reject', $changeNote);
    }
}
