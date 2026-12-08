<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * The public landing page (/): guests get the POTVMS story (problem → solution → process →
 * result, who it is for, safeguards) with calls to action to /register and /verify; signed-in
 * users go straight to their workspace. The page holds no personal data (§5.8 minimum
 * disclosure, §1.3) and quotes the live platform limits (§5.6 certificate validity, §5.9 ZRP
 * grant length) rather than fixed numbers.
 */
final class HomePageTest extends FeatureTestCase
{
    public function testGuestSeesTheStoryWithItsCallsToAction(): void
    {
        $page = $this->get('/')->assertOk()
            ->assertSeeRaw('class="is-public is-guest"')
            ->assertSeeRaw('Proof of residence you can verify in')
            ->assertSee('The problem')
            ->assertSee('The solution')
            ->assertSee('How it works')
            ->assertSee('The result')
            ->assertSee('Who it is for')
            ->assertSee('Privacy by design')
            ->assertSee('Register as a tenant')
            ->assertSee('Verify a certificate');
        $body = $page->body();

        // The calls to action lead to registration, the public check and sign-in.
        $this->assertGreaterThanOrEqual(2, substr_count($body, 'href="' . e(url('/register')) . '"'));
        $this->assertGreaterThanOrEqual(2, substr_count($body, 'href="' . e(url('/verify')) . '"'));
        $this->assertStringContainsString('href="' . e(url('/login')) . '"', $body);

        // The inline check submits exactly like the /verify form: a GET with the "code" field.
        $verifyAction = preg_quote(e(url('/verify')), '#');
        $this->assertMatchesRegularExpression('#<form class="home-check" method="get" action="' . $verifyAction . '"#', $body);
        $this->assertStringContainsString('name="code"', $body);

        // The story is told with the illustration family, one drawing per beat: the hero, the
        // problem, the solution and the result stage (a sample certificate and the phone that
        // checked it, described once as one image).
        $beats = [
            'A home, its digital certificate',
            'A paper affidavit',
            'A landlord and a tenant linked by one record',
            'A certificate that has just been verified',
        ];
        foreach ($beats as $beat) {
            $this->assertStringContainsString('role="img" aria-label="' . $beat, $body);
        }
        $this->assertSame(1, substr_count($body, 'il il-hero'), 'one hero drawing');
        $this->assertGreaterThanOrEqual(10, substr_count($body, 'il il-spot'), 'story, roles and safeguards');
        // How it works is one continuous drawing in four frames, one per step.
        $this->assertSame(4, substr_count($body, 'il il-journey'), 'four journey frames');

        // The sample certificate is an obvious sample: a made-up reference, no holder details.
        $this->assertStringContainsString('POR-2026-SAMPLE', $body);

        // CSP: no inline styles or scripts on the page.
        $this->assertStringNotContainsString('style="', $body);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\ssrc=)#', $body);
    }

    public function testSignedInUsersGoToTheirWorkspace(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id'])->get('/')->assertRedirect('/dashboard')->follow()->assertRedirect('/tenant');

        $this->actingAs($this->factory->user('platform_admin'))->get('/')->assertRedirect('/dashboard');
    }

    public function testThePageShowsNoPersonalData(): void
    {
        $tenant = $this->factory->tenant();
        $this->db->run(
            "UPDATE users SET display_name = 'Nyasha Landing', identifier = 'nyasha.landing@test.local' WHERE id = ?",
            [$tenant['user_id']],
        );

        $response = $this->asGuest()->get('/')->assertOk();
        foreach (['Nyasha Landing', 'nyasha.landing@test.local', $tenant['national_id'], $tenant['tvms_reference']] as $pii) {
            $response->assertDontSee($pii);
        }
        $this->assertSame(0, $this->auditCount('public_verify.lookup'), 'showing the page checks no certificate');
    }

    public function testQuotedLimitsAreTheLivePlatformSettings(): void
    {
        $this->get('/')->assertOk()->assertSee('Valid for 90 days at most')->assertSee('an expiry of 30 days at most');

        $this->db->run("UPDATE settings SET value = '60' WHERE `key` = 'certificate_validity_days'");
        $this->db->run("UPDATE settings SET value = '14' WHERE `key` = 'zrp_max_access_days'");
        $this->get('/')->assertOk()->assertSee('Valid for 60 days at most')->assertSee('an expiry of 14 days at most');
    }
}
