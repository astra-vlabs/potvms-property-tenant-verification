<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Chain\RecordCanonicaliser;
use Tests\Support\FeatureTestCase;

/**
 * A User-Agent header is attacker-controlled bytes, and it goes into the append-only audit_logs. Bytes
 * that are not UTF-8 must neither suppress the audit entry of a rejected request (MariaDB's utf8mb4
 * refuses 0xFF, so the insert failed and the 419 went unrecorded) nor be stored as-is (it keeps CESU
 * surrogates such as ED A0 80 verbatim). Request::userAgent() now hands on valid UTF-8 only.
 *
 * Found by the chain-layer review (finding 1): such a row could never become a Merkle leaf of RCS-1 v1
 * (CHAIN-ARCHITECTURE.md §8). The canonicaliser now commits stored bytes losslessly as well
 * ({"bytes": hex}), so older rows stay anchorable; this test covers the boundary.
 */
final class HostileUserAgentAuditTest extends FeatureTestCase
{
    public function testCsrfRejectionWithAHostileUserAgentIsStillAuditedAsValidUtf8(): void
    {
        $this->userAgent = "Mozilla/5.0 \xED\xA0\x80 probe-8841 \xFF";

        $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'x'], withCsrf: false)->assertStatus(419);

        $entries = $this->auditEntries('security.csrf_rejected');
        $this->assertCount(1, $entries, 'the rejection is audited despite the header');
        $this->assertSame('Mozilla/5.0 ??? probe-8841 ?', $entries[0]['user_agent']);

        $record = RecordCanonicaliser::forAuditEntry(array_intersect_key($entries[0], array_flip(RecordCanonicaliser::fields('audit_entry'))));
        $this->assertIsString($record['user_agent'], 'committed as plain text, not as stored bytes');
    }
}
