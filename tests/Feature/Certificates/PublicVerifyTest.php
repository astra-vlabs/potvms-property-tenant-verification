<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use App\Core\Hasher;

/**
 * TC22, O3, O4 (§5.8): public certificate verification by QR code or link, without login.
 * Shows only Valid / Expired / Revoked / Not found, the reference and the dates — never the
 * holder's name, address or national ID. Status is live; revocation shows on the next scan;
 * every lookup is audited anonymously with a digest of the token hash; rate-limited.
 */
final class PublicVerifyTest extends CertificateTestCase
{
    public function testFormRendersForGuests(): void
    {
        $this->get('/verify')->assertOk()->assertSee('Verify a certificate')->assertSee('Verification link or code');
    }

    public function testValidCertificateShowsStatusReferenceAndDatesButNoPersonalData(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $profile = $this->db->fetchOne('SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?', [$s['tenant']['profile_id']]);
        $name = $this->factory->crypto()->decrypt((string) $profile['full_name_encrypted']);
        $stand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$s['property_id']]);
        $tenancyReference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]);

        $response = $this->get('/verify/' . $certificate['token'])
            ->assertOk()
            ->assertSee('Valid')
            ->assertSee($certificate['reference'])
            ->assertSee(format_date(date('Y-m-d', strtotime('-2 days'))))
            ->assertSee(format_date(date('Y-m-d', strtotime('+88 days'))));

        // TC22: nothing that identifies the holder or the property.
        $personal = [$name, $s['tenant']['national_id'], $s['tenant']['tvms_reference'], $stand, $tenancyReference];
        $personal[] = '14 King George Road';
        $personal[] = 'Avondale';
        foreach ($personal as $pii) {
            $response->assertDontSee($pii);
        }
        $this->assertStringNotContainsString('Harare', strip_tags($response->body()));
    }

    public function testLookupIsAuditedAnonymouslyWithADigestOfTheTokenHash(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->actingAs($s['tenant']['user_id']); // even a signed-in visitor is recorded anonymously on the public page

        $this->get('/verify/' . $certificate['token'])->assertOk();

        $entry = $this->auditEntries('public_verify.lookup')[0];
        $hasher = $this->factory->hasher();
        $this->assertSame('success', $entry['outcome']);
        $this->assertSame('anonymous', $entry['actor_role']);
        $this->assertNull($entry['actor_user_id']);
        $this->assertSame($certificate['id'], $entry['subject_id']);
        $this->assertSame($hasher->digest($hasher->lookup($certificate['token'], Hasher::KIND_TOKEN)), $entry['query_digest']);
        $this->assertStringNotContainsString($certificate['token'], (string) $entry['context']);
        $this->assertStringNotContainsString($certificate['token'], (string) $entry['query_digest']);
    }

    /**
     * Review finding [LOW] §5.8 "public verification is logged with the hashed token only and no
     * requester identity": the audit entry stores no IP address and no user agent, whether the
     * token matches or not (Audit::record anonymous: true; migration 009 made both nullable).
     */
    public function testLookupAuditEntryCarriesNoIpAddressOrUserAgent(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);

        $this->get('/verify/' . $certificate['token'])->assertOk()->assertSee('Valid');
        $this->get('/verify/' . Hasher::randomToken(32))->assertOk()->assertSee('Not found');

        $entries = $this->auditEntries('public_verify.lookup');
        $this->assertCount(2, $entries);
        $this->assertSame(['success', 'no_match'], array_column($entries, 'outcome'));
        foreach ($entries as $entry) {
            $this->assertNull($entry['ip_address']);
            $this->assertNull($entry['user_agent']);
            $this->assertNull($entry['actor_user_id']);
            $this->assertSame(64, strlen((string) $entry['query_digest']));
        }
    }

    /**
     * The answer is the page: each status has its own stage (tint, glyph and word), the word is the
     * page's h1, and not found offers the check form again so a mistyped code can be retried.
     */
    public function testEachStatusGetsItsOwnAnswerStage(): void
    {
        $s = $this->certs->scenario();
        $valid = $this->certs->certificate($s);
        $body = $this->get('/verify/' . $valid['token'])->assertOk()->body();
        $this->assertStringContainsString('class="pub-result pub-result-valid"', $body);
        $this->assertMatchesRegularExpression('#<h1 class="pub-answer-word" id="result-word">Valid</h1>#', $body);
        $this->assertStringNotContainsString('style="', $body);

        $expired = $this->certs->certificate($this->certs->scenario(), [
            'issued_at' => date('Y-m-d H:i:s', strtotime('-91 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute')),
        ]);
        $this->get('/verify/' . $expired['token'])->assertOk()->assertSeeRaw('pub-result-expired')->assertSee('Expired on');

        $body = $this->get('/verify/' . Hasher::randomToken(32))->assertOk()->assertSeeRaw('pub-result-not_found')->body();
        $verifyAction = preg_quote(e(url('/verify')), '#');
        $this->assertMatchesRegularExpression('#<form class="pub-answer-retry" method="get" action="' . $verifyAction . '"#', $body);
        $this->assertStringContainsString('name="code"', $body);
    }

    public function testUnknownTokenIsNotFoundAndAuditedAsNoMatch(): void
    {
        $this->get('/verify/' . Hasher::randomToken(32))->assertOk()->assertSee('Not found')->assertDontSee('Certificate reference');
        $this->assertAudited('public_verify.lookup', 'no_match');
        $this->assertNull($this->auditEntries('public_verify.lookup')[0]['subject_id']);
    }

    public function testPastExpiryShowsExpiredEvenBeforeTheJobRuns(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s, [
            'issued_at' => date('Y-m-d H:i:s', strtotime('-91 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute')),
        ]);
        $this->get('/verify/' . $certificate['token'])->assertOk()->assertSee('Expired')->assertSee($certificate['reference']);
        $this->assertSame('valid', $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]));
        $this->assertStringContainsString('"status":"expired"', (string) $this->auditEntries('public_verify.lookup')[0]['context']);
    }

    public function testRevocationShowsOnTheNextScan(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->get('/verify/' . $certificate['token'])->assertSee('This certificate is genuine and currently valid.');

        // The tenancy ends: Module C calls the certificate contract.
        $container = $this->container();
        $container->get(\App\Core\RequestContext::class)->setCli('test');
        $container->get(\App\Services\CertificateService::class)->revokeForTenancy($s['tenancy_id'], 'Tenancy ended');

        $this->get('/verify/' . $certificate['token'])->assertOk()->assertSee('Revoked')->assertDontSee('currently valid');
    }

    public function testPastedLinkOrCodeInTheFormIsResolved(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);

        $this->get('/verify', ['code' => 'http://localhost:8000/verify/' . $certificate['token']])->assertOk()->assertSee($certificate['reference']);
        $this->get('/verify', ['code' => '  ' . $certificate['token'] . '  '])->assertOk()->assertSee($certificate['reference']);
        $this->get('/verify', ['code' => 'nonsense'])->assertOk()->assertSee('Not found');
        $this->get('/verify', ['code' => str_repeat('x', 301)])->assertRedirect('/verify');
        $this->assertSame(3, $this->auditCount('public_verify.lookup'));
    }

    public function testCertificateReferenceIsNotAPublicLookupKey(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->get('/verify', ['code' => $certificate['reference']])->assertOk()->assertSee('Not found');
    }

    public function testPublicVerifyIsRateLimited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->get('/verify/' . Hasher::randomToken(8))->assertOk();
        }
        $this->get('/verify/' . Hasher::randomToken(8))->assertStatus(429);
        $this->assertAudited('security.throttled', 'denied');
    }
}
