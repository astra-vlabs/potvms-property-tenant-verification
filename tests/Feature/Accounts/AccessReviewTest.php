<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\RequestContext;
use App\Jobs\FlagInactiveAccountsJob;
use Tests\Support\Factory;
use Tests\Support\FeatureTestCase;

/**
 * Periodic access review — FR2 (§5.2 "flag accounts inactive for a configurable period"),
 * §8.5 scheduled job, audited per flag; the administrator confirms or removes access.
 */
final class AccessReviewTest extends FeatureTestCase
{
    private function runJob(): string
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('flag-inactive-accounts');

        return $container->get(FlagInactiveAccountsJob::class)->run();
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    public function testJobFlagsOnlyActiveAccountsInactiveBeyondTheSetting(): void
    {
        $dormant = $this->factory->user('landlord', ['last_login_at' => $this->daysAgo(200)]);
        $neverSignedIn = $this->factory->user('institution.verifier', ['created_at' => $this->daysAgo(120)]);
        $recent = $this->factory->user('landlord', ['last_login_at' => $this->daysAgo(3)]);
        $suspended = $this->factory->user('landlord', ['last_login_at' => $this->daysAgo(200), 'status' => 'suspended']);

        $summary = $this->runJob();

        $this->assertStringContainsString('inactive for 90+ days', $summary);
        $flagged = fn (string $id) => $this->db->fetchValue('SELECT review_flagged_at FROM users WHERE id = ?', [$id]);
        $this->assertNotNull($flagged($dormant));
        $this->assertNotNull($flagged($neverSignedIn));
        $this->assertNull($flagged($recent));
        $this->assertNull($flagged($suspended));
        $this->assertAudited('account.flagged_for_review', 'success', $dormant);
        $entry = array_values(array_filter(
            $this->auditEntries('account.flagged_for_review'),
            static fn (array $e): bool => $e['subject_id'] === $dormant,
        ))[0];
        $this->assertSame('system', $entry['actor_role']);

        // Already flagged accounts are not flagged (or audited) again.
        $before = $this->auditCount('account.flagged_for_review');
        $this->runJob();
        $this->assertSame($before, $this->auditCount('account.flagged_for_review'));
    }

    public function testTheThresholdComesFromTheSettingsTable(): void
    {
        $this->db->run("UPDATE settings SET value = '7' WHERE `key` = 'inactive_account_days'");
        $user = $this->factory->user('tenant', ['last_login_at' => $this->daysAgo(10)]);
        $this->assertStringContainsString('7+ days', $this->runJob());
        $this->assertNotNull($this->db->fetchValue('SELECT review_flagged_at FROM users WHERE id = ?', [$user]));
    }

    public function testAdministratorConfirmsAccessAndTheFlagIsCleared(): void
    {
        $admin = $this->factory->user('platform_admin');
        $flagged = $this->factory->user('landlord', [
            'display_name' => 'Dormant Landlord',
            'review_flagged_at' => '2001-01-01 09:00:00',
            'last_login_at' => $this->daysAgo(400),
        ]);
        $this->actingAs($admin);
        $this->get('/admin/users/review')->assertOk()->assertSee('Dormant Landlord')->assertSee('Confirm still needed');
        $this->assertAudited('account.review_list', 'success');

        $this->post('/admin/users/' . $flagged . '/confirm-access', ['reason' => 'Seasonal lettings, still needed'])
            ->assertRedirect('/admin/users/review');
        $this->assertNull($this->db->fetchValue('SELECT review_flagged_at FROM users WHERE id = ?', [$flagged]));
        $this->assertAudited('account.access_confirmed', 'success', $flagged);
        // Free text never enters the audit context (review finding: admin reasons in audit_logs).
        $context = json_decode((string) $this->auditEntries('account.access_confirmed')[0]['context'], true);
        $this->assertStringNotContainsString('Seasonal lettings', json_encode($context, JSON_THROW_ON_ERROR));
        $this->assertSame(mb_strlen('Seasonal lettings, still needed'), $context['reason_length']);

        $this->post('/admin/users/' . $flagged . '/confirm-access', ['reason' => 'Once more'])
            ->assertRedirect('/admin/users/review')->follow()->assertSee('not flagged for review');
        $this->post('/admin/users/' . $flagged . '/confirm-access', ['reason' => ''])->assertRedirect('/admin/users/review');
        $this->assertSame(1, $this->auditCount('account.access_confirmed'));
    }

    public function testAFlaggedAccountCanBeDeactivatedInstead(): void
    {
        $admin = $this->factory->user('platform_admin');
        $flagged = $this->factory->user('institution.verifier', ['review_flagged_at' => $this->daysAgo(1)]);
        $this->actingAs($admin);
        $this->get('/admin/users/' . $flagged)->assertOk()->assertSee('Flagged for access review');
        $this->post('/admin/users/' . $flagged . '/deactivate', ['reason' => 'No longer at the bank'])->assertRedirect();
        $this->assertSame('deactivated', $this->db->fetchValue('SELECT status FROM users WHERE id = ?', [$flagged]));
    }

    public function testSigningInClearsTheFlag(): void
    {
        $this->factory->user('tenant', ['identifier' => 'returning@test.local', 'review_flagged_at' => $this->daysAgo(2)]);
        $this->post('/login', ['identifier' => 'returning@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'])
            ->assertRedirect('/tenant');
        $this->assertNull($this->db->fetchValue("SELECT review_flagged_at FROM users WHERE identifier = 'returning@test.local'"));
    }
}
