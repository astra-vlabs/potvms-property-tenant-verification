<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Request;
use PHPUnit\Framework\TestCase;

/**
 * Request::userAgent() hands on valid UTF-8 only (see tests/Feature/HostileUserAgentAuditTest.php).
 */
final class RequestUserAgentTest extends TestCase
{
    private function userAgent(?string $header): string
    {
        return (new Request('GET', '/', [], [], $header === null ? [] : ['HTTP_USER_AGENT' => $header]))->userAgent();
    }

    public function testBytesThatAreNotUtf8BecomeQuestionMarks(): void
    {
        $this->assertSame('Mozilla/5.0 ??? probe', $this->userAgent("Mozilla/5.0 \xED\xA0\x80 probe"));
        $this->assertSame('a?b', $this->userAgent("a\xFFb"));
        $this->assertSame('??', $this->userAgent("\xC0\xAF"));
        $this->assertSame('????', $this->userAgent("\xF4\x90\x80\x80"));
    }

    public function testValidUserAgentsAreUnchangedAndCappedAt255Characters(): void
    {
        $this->assertSame('', $this->userAgent(null));
        $valid = "Mozilla/5.0 (Windows NT 10.0) Mùtasa \u{1D413}";
        $this->assertSame($valid, $this->userAgent($valid));
        $long = str_repeat('ù', 300);
        $this->assertSame(str_repeat('ù', 255), $this->userAgent($long));
        $this->assertSame(1, preg_match('//u', $this->userAgent(str_repeat('ù', 254) . "\xED\xA0\x80")));
    }
}
