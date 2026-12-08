<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;

/**
 * The administrator's account list (FR2, §5.2): role chips are the one role filter, stat tiles count
 * the accounts of the role in view by status, and only an account that is not active carries a pill.
 * The shared test database holds rows committed by other runs, so counts are checked as the change a
 * test makes, never as absolute totals.
 */
final class AdminAccountsPageTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    public function testRoleChipsAreTheOnlyRoleFilterAndTheSearchKeepsTheRole(): void
    {
        $body = $this->actingAs($this->admin)->get('/admin/users', ['role' => 'landlord'])->assertOk()->body();

        $this->assertStringContainsString('aria-label="Show accounts of one role"', $body);
        $this->assertStringNotContainsString('<select id="role"', $body, 'no second role filter');
        $this->assertStringContainsString('<input type="hidden" name="role" value="landlord">', $body);
        $this->assertStringContainsString('<select id="status" name="status">', $body);
        $this->assertAudited('account.list', 'success');
    }

    public function testStatTilesCountTheRoleInViewByStatus(): void
    {
        $before = $this->actingAs($this->admin)->get('/admin/users', ['role' => 'landlord'])->body();

        $this->factory->user('landlord', ['status' => 'suspended']);
        $this->factory->user('landlord', ['status' => 'deactivated']);
        $this->factory->user('landlord', ['review_flagged_at' => date('Y-m-d H:i:s')]);
        // Another role: not counted on the landlord tiles.
        $this->factory->user('tenant', ['status' => 'suspended']);

        $after = $this->actingAs($this->admin)->get('/admin/users', ['role' => 'landlord'])->assertOk()->body();

        $this->assertSame($this->tile($before, 'Active landlords') + 1, $this->tile($after, 'Active landlords'));
        $this->assertSame($this->tile($before, 'Suspended') + 1, $this->tile($after, 'Suspended'));
        $this->assertSame($this->tile($before, 'Deactivated') + 1, $this->tile($after, 'Deactivated'));
        $this->assertSame($this->tile($before, 'Flagged for access review') + 1, $this->tile($after, 'Flagged for access review'));
        $this->assertMatchesRegularExpression('#<a href="[^"]*/admin/users/review">Flagged for access review</a>#', $after);
    }

    public function testOnlyAccountsThatAreNotActiveCarryAStatusPill(): void
    {
        $active = $this->factory->user('landlord', ['display_name' => 'Pill Check Active']);
        $suspended = $this->factory->user('landlord', ['display_name' => 'Pill Check Suspended', 'status' => 'suspended']);

        $body = $this->actingAs($this->admin)->get('/admin/users', ['q' => 'Pill Check'])->assertOk()->body();

        $this->assertMatchesRegularExpression('#/admin/users/' . $active . '">Pill Check Active</a>.*?<span class="muted">Active</span>#s', $body);
        $this->assertMatchesRegularExpression(
            '#/admin/users/' . $suspended . '">Pill Check Suspended</a>.*?class="badge[^"]*"[^>]*>.*?Suspended#s',
            $body,
        );
    }

    public function testOnlyTheAdministratorSeesTheAccountList(): void
    {
        foreach (['landlord', 'tenant', 'institution.verifier', 'institution.auditor'] as $role) {
            $this->actingAs($this->factory->user($role))->get('/admin/users')->assertForbidden();
        }
    }

    private function tile(string $body, string $label): int
    {
        $pattern = '#<span>' . preg_quote($label, '#') . '</span>.*?<data value="(\d+)">#s';
        if (!str_contains($body, '<span>' . $label . '</span>')) {
            // A tile with a link carries its label inside the anchor.
            $pattern = '#>' . preg_quote($label, '#') . '<.*?<data value="(\d+)">#s';
        }
        $this->assertMatchesRegularExpression($pattern, $body, $label . ' tile');
        preg_match($pattern, $body, $m);

        return (int) $m[1];
    }
}
