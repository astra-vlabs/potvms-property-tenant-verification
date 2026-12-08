<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\RequestContext;
use App\Core\Uuid;
use App\Services\Mail\OutboxDispatcher;
use App\Services\Mailer;
use Tests\Support\FeatureTestCase;
use Tests\Support\RegistrationHelpers;

/**
 * §9.3 data minimisation for the off-request queues:
 * - a registration's deferred action carries the identity number, full name and password hash
 *   only until it is handled: the finished row keeps an encrypted empty payload, so nothing
 *   personal outlives the unverified-registration purge in deferred_actions (or its backups);
 * - a decoy is never counted, audited or logged — even when it cannot be decrypted.
 */
final class DataMinimisationTest extends FeatureTestCase
{
    use RegistrationHelpers;

    public function testAHandledRegistrationActionKeepsNoPersonalData(): void
    {
        $this->submitRegistration('minimise.me@probe.home.arpa', '52-468024 R 71')->assertRedirect('/register/check-email');
        $this->assertCount(1, $this->lastDeferredActions);
        $row = $this->db->fetchOne('SELECT status, payload_encrypted FROM deferred_actions WHERE id = ?', [$this->lastDeferredActions[0]]);

        $this->assertSame('done', $row['status']);
        $payload = $this->factory->crypto()->decrypt((string) $row['payload_encrypted']);
        $this->assertSame('{}', $payload);
        foreach (['52468024R71', '468024', 'Rudo Tariro Chikore', 'minimise.me', '$2y$'] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }
        // The registration itself was created from it.
        $this->assertNotNull($this->db->fetchValue('SELECT id FROM users WHERE identifier = ?', ['minimise.me@probe.home.arpa']));
    }

    public function testAnUndecryptableDecoyIsNeitherCountedNorAudited(): void
    {
        $id = Uuid::v4();
        $this->db->insert('mail_outbox', [
            'id' => $id,
            'purpose' => Mailer::DECOY_PURPOSE,
            'recipient_encrypted' => 'not-a-ciphertext',
            'subject' => 'Notice',
            'text_encrypted' => 'not-a-ciphertext',
            'html_encrypted' => null,
            'status' => 'queued',
        ]);
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('send-queued-mail');

        $outcomes = $container->get(OutboxDispatcher::class)->dispatch([$id]);

        $this->assertSame(['sent' => 0, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0], $outcomes);
        $this->assertSame('suppressed', $this->db->fetchValue('SELECT status FROM mail_outbox WHERE id = ?', [$id]));
        $this->assertSame(0, $this->auditCount('mail.delivery_failed'));
    }
}
