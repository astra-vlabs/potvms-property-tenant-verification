<?php

declare(strict_types=1);

namespace Tests\Feature\Design;

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract of the SVG illustration system (docs/design-system.md §4): every named illustration
 * exists, renders one accessible <svg> of its size class, and takes its colours only from the
 * .il-* classes (no inline style, gradient or literal colour, so the CSP and the tokens hold).
 */
final class IllustrationsTest extends TestCase
{
    /** Names other views rely on. */
    private const NAMES = [
        'hero-verify', 'problem-affidavit', 'solution-certificate', 'step-register-property',
        'step-invite-tenant', 'step-issue-certificate', 'step-verify-scan', 'result-verified',
        'role-tenant', 'role-landlord', 'role-institution', 'role-police',
        'feature-privacy', 'feature-audit', 'feature-encryption', 'feature-notice',
        'security-mfa', 'email-sent', 'identity-check', 'chain-wallet', 'certificate-valid', 'certificate-expired', 'certificate-revoked',
        'id-upload', 'household', 'portfolio-occupancy', 'ledger-audit', 'controls-settings',
        'empty-inbox', 'empty-search', 'empty-documents', 'empty-chart',
        'error-404', 'error-403', 'error-generic',
    ];

    private const VIEW_BOXES = [
        'il-hero' => '0 0 640 480',
        'il-spot' => '0 0 320 240',
        'il-small' => '0 0 240 180',
    ];

    protected function setUp(): void
    {
        Bootstrap::createContainer(dirname(__DIR__, 3), new ArraySessionStore(bin2hex(random_bytes(8))));
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        foreach (self::NAMES as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('names')]
    public function testDecorativeByDefault(string $name): void
    {
        $svg = $this->load(illustration($name, ['class' => 'extra']));

        $this->assertSame('true', $svg->getAttribute('aria-hidden'));
        $this->assertFalse($svg->hasAttribute('role'));
        $this->assertSame(0, $svg->getElementsByTagName('title')->length);
        $this->assertMatchesRegularExpression('/^il il-(hero|spot|small) extra$/', $svg->getAttribute('class'));
    }

    #[DataProvider('names')]
    public function testTitledIllustrationIsAnAccessibleImage(string $name): void
    {
        $title = 'Proof of "residence" <verified> & signed';
        $svg = $this->load(illustration($name, ['title' => $title, 'animate' => false]));

        $this->assertSame('img', $svg->getAttribute('role'));
        $this->assertSame($title, $svg->getAttribute('aria-label'));
        $this->assertSame($title, $svg->getElementsByTagName('title')->item(0)?->textContent);
        $this->assertFalse($svg->hasAttribute('aria-hidden'));
        $this->assertStringContainsString('il-static', $svg->getAttribute('class'));
    }

    #[DataProvider('names')]
    public function testViewBoxMatchesTheSizeClass(string $name): void
    {
        $svg = $this->load(illustration($name));
        preg_match('/\bil-(hero|spot|small)\b/', $svg->getAttribute('class'), $size);

        $this->assertSame(self::VIEW_BOXES['il-' . ($size[1] ?? '')] ?? null, $svg->getAttribute('viewBox'));
    }

    #[DataProvider('names')]
    public function testColoursComeOnlyFromClasses(string $name): void
    {
        $markup = illustration($name);

        $this->assertSame(1, substr_count($markup, '<svg'));
        $this->assertDoesNotMatchRegularExpression('/style=|gradient|<script|#[0-9a-f]{3,8}\b|rgba?\(/i', $markup);
        $this->assertDoesNotMatchRegularExpression('/\s(fill|stroke)="/', $markup);
        foreach ($this->load($markup)->getElementsByTagName('*') as $element) {
            if (in_array($element->nodeName, ['g', 'title'], true)) {
                continue;
            }
            $this->assertMatchesRegularExpression('/\bil-/', $element->getAttribute('class'), $element->nodeName . ' in ' . $name);
            if (str_contains($element->getAttribute('class'), 'il-draw')) {
                $this->assertSame('1', $element->getAttribute('pathLength'), 'draw paths need pathLength="1" in ' . $name);
            }
        }
    }

    #[DataProvider('names')]
    public function testEveryDrawingStandsOnAGroundTileThatCanBeSwitched(string $name): void
    {
        $markup = illustration($name);
        $this->assertSame(1, substr_count($markup, 'class="il-canvas"'), 'one ground tile in ' . $name);
        $this->assertSame(1, substr_count($markup, 'class="il-grid"'), 'one paper grid in ' . $name);

        foreach (['grid', 'plain', 'none'] as $ground) {
            $class = $this->load(illustration($name, ['ground' => $ground, 'class' => 'extra']))->getAttribute('class');
            $this->assertStringContainsString('extra il-ground-' . $ground, $class);
        }
        $this->assertStringNotContainsString('il-ground', illustration($name, ['ground' => 'bogus']));
    }

    public function testRejectsUnsafeNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        illustration('../layouts/app');
    }

    public function testGalleryShowsEveryIllustration(): void
    {
        $html = \App\Core\App::container()->get(View::class)->partial('design/illustrations');

        $this->assertStringNotContainsString('style=', $html);
        // Every drawing once, plus the three surfaces and the three grounds.
        $this->assertSame(count(self::NAMES) + 6, substr_count($html, '<svg class="il '));
        foreach (self::NAMES as $name) {
            $this->assertStringContainsString($name, $html);
        }
    }

    public function testStylesheetUsesTokensOnly(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/illustrations.css');

        $this->assertDoesNotMatchRegularExpression('/gradient\(|#[0-9a-f]{3,8}\b|rgba?\(/i', $css);
        $this->assertStringContainsString('prefers-reduced-motion: no-preference', $css);
    }

    private function load(string $markup): \DOMElement
    {
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($markup), 'illustration markup must be well-formed XML');
        $this->assertNotNull($doc->documentElement);
        $this->assertSame('svg', $doc->documentElement->nodeName);

        return $doc->documentElement;
    }
}
