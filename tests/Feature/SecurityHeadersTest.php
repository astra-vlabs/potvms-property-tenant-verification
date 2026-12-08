<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

final class SecurityHeadersTest extends FeatureTestCase
{
    public function testEveryResponseCarriesSecurityHeaders(): void
    {
        foreach (['/login', '/health', '/does-not-exist'] as $path) {
            $response = $this->get($path);
            $response->assertHeader('X-Frame-Options', 'DENY');
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Referrer-Policy', 'same-origin');
            $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->response->header('Content-Security-Policy'));
            $this->assertStringContainsString("script-src 'self'", (string) $response->response->header('Content-Security-Policy'));
            $this->assertStringContainsString('no-store', (string) $response->response->header('Cache-Control'));
        }
    }

    public function testUnknownPathIs404WithoutLeakingDetails(): void
    {
        $body = $this->get('/app/Core/Router.php')->assertNotFound()->body();
        $this->assertStringNotContainsString('namespace', $body);
        $this->assertStringNotContainsString('<?php', $body);
    }

    public function testHealthEndpointRevealsNothingSensitive(): void
    {
        $json = $this->get('/health')->assertOk()->json();
        $this->assertSame(['status' => 'ok', 'database' => 'ok'], $json);
    }
}
