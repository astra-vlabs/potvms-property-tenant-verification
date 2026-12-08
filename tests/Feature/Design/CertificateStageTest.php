<?php

declare(strict_types=1);

namespace Tests\Feature\Design;

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\View;
use App\Services\Dashboards\TenantCertificatePageService;
use PHPUnit\Framework\TestCase;

/**
 * Contract of the shared certificate stage (app/Views/partials/certificate-stage.php; docs/design-system.md
 * §8): the landing's redacted sample and a tenant's own certificate share one composition. Real mode escapes
 * the holder's own data, the phone answers for the status with its glyph and word, a QR is drawn only from
 * validated module geometry, and the layout modes wrap (or not) as documented. CSP: no inline style.
 */
final class CertificateStageTest extends TestCase
{
    private const HOSTILE = '<script>alert("x")</script>" onmouseover="alert(1)';

    private View $view;

    protected function setUp(): void
    {
        $container = Bootstrap::createContainer(dirname(__DIR__, 3), new ArraySessionStore(bin2hex(random_bytes(8))));
        $this->view = $container->get(View::class);
    }

    /**
     * @param array<string, mixed> $stage
     */
    private function stage(array $stage): string
    {
        return $this->view->partial('partials/certificate-stage', ['stage' => $stage]);
    }

    public function testRedactedLandingModeDrawsBarsAndTheSampleCodeWithNoWrapper(): void
    {
        $html = $this->stage([
            'reference' => 'POR-2026-SAMPLE', 'issued' => '2026-09-25', 'validUntil' => '2026-12-24', 'redacted' => true, 'layout' => 'landing',
        ]);

        $this->assertStringStartsWith('<figure class="cert-scene is-valid is-redacted" data-reveal', trim($html), 'no wrapper on the landing');
        $this->assertStringContainsString(
            'role="img" aria-label="A certificate that has just been verified: a sample Proof of Residence Certificate',
            $html,
        );
        $this->assertStringContainsString('cert-doc-bar cert-doc-bar-name', $html);
        $this->assertStringContainsString('cert-doc-bar cert-doc-bar-address', $html);
        $this->assertStringNotContainsString('cert-doc-holder', $html);
        $this->assertStringContainsString('<path class="cert-doc-qr-code" d="M0 0h7v1h-7z', $html, 'the sample code');
        $this->assertStringContainsString('<p class="cert-phone-word">Valid</p>', $html);
        $this->assertStringContainsString('<dt>Valid until</dt><dd>24 Dec 2026</dd>', $html);
        $this->assertStringNotContainsString('cert-stage', $html);
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
    }

    public function testRealModeEscapesTheHoldersOwnDataAndDrawsTheirCode(): void
    {
        $qr = TenantCertificatePageService::qr('https://potvms.example/verify/abc');
        $html = $this->stage([
            'reference' => 'POR-2026-DEMO01', 'holder' => self::HOSTILE, 'address' => self::HOSTILE, 'city' => 'Harare',
            'issued' => '2026-09-20', 'validUntil' => '2026-12-19', 'qr' => $qr, 'panel' => true, 'id' => 'my-stage',
        ]);

        $this->assertStringStartsWith('<div class="cert-stage cert-stage-fluid cert-stage-ink">', trim($html));
        $this->assertStringContainsString('<figure class="cert-scene is-valid" id="my-stage"', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('" onmouseover="', $html);
        $this->assertStringContainsString('<span class="cert-doc-holder">&lt;script&gt;', $html);
        $this->assertStringContainsString(', Harare</span>', $html, 'the address line ends with the city, as the PDF prints it');
        $this->assertStringNotContainsString('cert-doc-bar', $html);
        $this->assertStringContainsString('<path class="cert-doc-qr-code" d="' . $qr['path'] . '"', $html);
        $this->assertStringContainsString('<g transform="scale(', $html, 'a real code is scaled into the frame');
        // The scene's description never carries the holder's name or address.
        preg_match('/<figure[^>]* aria-label="([^"]+)"/', $html, $label);
        $this->assertStringStartsWith(
            'Certificate POR-2026-DEMO01 drawn as the PDF shows it, issued 20 Sep 2026 and valid until 19 Dec 2026, with its QR code',
            $label[1],
        );
        $this->assertStringNotContainsString('script', $label[1]);
    }

    public function testThePhoneAnswersForEachStatusAndTheQrIsNeverTakenOnTrust(): void
    {
        $base = ['reference' => 'POR-2025-8QHM2A', 'holder' => 'Tendai Moyo', 'address' => null, 'city' => 'Harare',
            'issued' => '2026-04-28', 'validUntil' => '2026-07-27', 'qr' => null];

        $expired = $this->stage(['status' => 'expired'] + $base);
        $this->assertStringContainsString('<figure class="cert-scene is-expired"', $expired);
        $this->assertStringContainsString('<p class="cert-phone-word">Expired</p>', $expired);
        $this->assertStringContainsString('<dt>Expired on</dt><dd>27 Jul 2026</dd>', $expired);
        $this->assertStringContainsString('Address withheld at holder’s request', $expired);
        $this->assertStringContainsString('<rect class="cert-doc-qr-void"', $expired, 'no code while not valid');
        $this->assertStringNotContainsString('cert-doc-qr-beam', $expired);

        $revoked = $this->stage(['status' => 'revoked', 'statusDate' => '2026-09-22'] + $base);
        $this->assertStringContainsString('<p class="cert-phone-word">Revoked</p>', $revoked);
        $this->assertStringContainsString('<dt>Revoked on</dt><dd>22 Sep 2026</dd>', $revoked);
        $this->assertStringContainsString('<path d="M17 17l14 14M31 17L17 31"/>', $revoked, 'a cross, never colour alone');

        $unknown = $this->stage(['status' => 'bogus'] + $base);
        $this->assertStringContainsString('<figure class="cert-scene is-valid"', $unknown, 'an unknown status falls back to valid');

        $forged = $this->stage(['qr' => ['size' => 33, 'path' => 'M0 0h1"/><script>alert(1)</script>']] + $base);
        $this->assertStringNotContainsString('<script>', $forged);
        $this->assertStringContainsString('<rect class="cert-doc-qr-void"', $forged, 'geometry outside the run alphabet is refused');
    }
}
