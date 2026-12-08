<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FeatureTestCase;

/**
 * The composition rules every role's home follows (docs/design-system.md §8; TC15): exactly one
 * focal block (a .focus-panel, or a .record-hero for a single key record), at most one ink
 * "attention" stat tile, no "Quick links" card repeating the sidebar, and a clean render for a
 * brand-new account with no data at all (empty states, never an empty axis).
 */
final class DashboardCompositionTest extends FeatureTestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function homes(): array
    {
        return [
            'platform administrator' => ['platform_admin', '/admin'],
            'landlord' => ['landlord', '/landlord'],
            'tenant' => ['tenant', '/tenant'],
            'institution verifier' => ['institution.verifier', '/institution'],
            'ZRP officer' => ['institution.officer', '/zrp'],
            'ZRP supervisor' => ['institution.supervisor', '/zrp'],
        ];
    }

    #[DataProvider('homes')]
    public function testEveryRoleHomeHasOneFocalBlockAndRendersWithoutData(string $role, string $path): void
    {
        $userId = $role === 'tenant' ? $this->factory->tenant('pending')['user_id'] : $this->factory->user($role);

        $body = $this->actingAs($userId)->get($path)->assertOk()->body();

        $focal = preg_match_all('/class="(?:focus-panel|record-hero)[ "]/', $body);
        $this->assertSame(1, $focal, $path . ' has exactly one focal block');
        $this->assertLessThanOrEqual(1, preg_match_all('/class="stat is-attention[ "]/', $body), $path . ' highlights at most one tile');
        $this->assertStringNotContainsStringIgnoringCase('quick links', $body);
        if ($role !== 'platform_admin') {
            // A new account in a new institution has nothing to chart: empty states, never a bare axis.
            // (The administrator's figures are platform-wide, so they always include some accounts.)
            $this->assertStringNotContainsString('class="chart-grid', $body);
            $this->assertStringNotContainsString('class="chart-baseline', $body);
        }
    }

    public function testLandlordActivityShowsReadableActionNamesBesideTheCodes(): void
    {
        $landlord = $this->factory->user('landlord');
        $this->actingAs($landlord)->get('/landlord')->assertOk();

        $this->get('/landlord/activity')->assertOk()
            ->assertSeeRaw('<strong class="ws-ll-action">')
            ->assertSee('landlord.dashboard');
    }
}
