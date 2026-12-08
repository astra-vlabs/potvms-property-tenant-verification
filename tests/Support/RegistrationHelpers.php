<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Crypto;
use App\Core\Hasher;
use App\Services\Mailer;
use App\Services\RegistrationService;

/**
 * Helpers for FeatureTestCase subclasses that drive tenant self-registration through the real
 * form (RegistrationService): submit, read the one email the registration queued for the typed
 * address (the request only queues a deferred action; FeatureTestCase runs it right after the
 * response and delivers its mail, as on PHP-FPM — nothing is sent, or queued, inside the
 * request), follow its link, inspect the queued mail (mail_outbox, decrypted): the
 * registrant's message due at once and the second message (holder alert or decoy) due 5–30
 * minutes later. Mail only ever goes to ArrayTransport.
 *
 * Each registration uses its own client IP (TEST-NET-2 addresses), so the per-IP 'register_ip'
 * bucket never gets in the way of a test that registers several people.
 */
trait RegistrationHelpers
{
    protected string $registrationPassword = 'Register-Pass-2026';

    private int $registrationIpCounter = 0;

    /**
     * The registration form as a browser posts it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function registrationForm(string $email, string $number, string $idType = 'national_id', array $overrides = []): array
    {
        return $overrides + [
            'display_name' => 'Rudo',
            'identifier' => $email,
            'password' => $this->registrationPassword,
            'password_confirmation' => $this->registrationPassword,
            'full_name' => 'Rudo Tariro Chikore',
            'id_type' => $idType,
            'national_id' => $idType === 'national_id' ? $number : '',
            'passport' => $idType === 'passport' ? $number : '',
            'consent' => '1',
        ];
    }

    /**
     * POST /register as a guest from a fresh client IP.
     *
     * @param array<string, mixed> $overrides
     */
    protected function submitRegistration(string $email, string $number, string $idType = 'national_id', array $overrides = []): TestResponse
    {
        $this->asGuest();
        $this->ip = '198.51.100.' . (++$this->registrationIpCounter % 250 + 1);

        return $this->post('/register', $this->registrationForm($email, $number, $idType, $overrides));
    }

    /**
     * Messages the last request's Mailer handled: registration mail is only queued, by the
     * deferred action, so these are the messages the outbox delivered right after the response
     * (FeatureTestCase, as public/index.php on PHP-FPM) — the registrant's own; the second
     * message is not due yet, and decoys are never listed. What was sent INSIDE the request is
     * $this->lastRequestSends (always empty for registration).
     *
     * @return list<array{to: string, subject: string, body: string, html: string|null, channel: string, status: string, sent_at: string}>
     */
    protected function lastRequestMail(): array
    {
        $this->assertNotNull($this->lastContainer);

        return $this->lastContainer->get(Mailer::class)->sent();
    }

    /**
     * The messages delivered for the last request to one address.
     *
     * @return list<array{to: string, subject: string, body: string, html: string|null, channel: string, status: string, sent_at: string}>
     */
    protected function lastRequestMailTo(string $address): array
    {
        return array_values(array_filter(
            $this->lastRequestMail(),
            static fn (array $message): bool => strtolower($message['to']) === strtolower($address),
        ));
    }

    /**
     * The mail_outbox rows the last request's process queued — in the request itself
     * (FeatureTestCase::$lastQueuedMail, nothing for the public forms) and in its deferred
     * actions ($lastDeferredMail) — decrypted, in queue order, each with 'due_in_seconds'
     * (from now; negative once due).
     *
     * @return list<array<string, mixed>> rows with 'to', 'text' and 'html' in clear
     */
    protected function lastQueuedRows(): array
    {
        $crypto = $this->factory->container->get(Crypto::class);
        $rows = [];
        foreach ([...$this->lastQueuedMail, ...$this->lastDeferredMail] as $id) {
            $row = $this->db->fetchOne(
                'SELECT *, TIMESTAMPDIFF(SECOND, NOW(), available_at) AS due_in_seconds FROM mail_outbox WHERE id = ?',
                [$id],
            );
            $this->assertNotNull($row, "queued mail {$id} exists");
            $rows[] = $row + [
                'to' => $crypto->decrypt((string) $row['recipient_encrypted']),
                'text' => $crypto->decrypt((string) $row['text_encrypted']),
                'html' => $row['html_encrypted'] !== null ? $crypto->decrypt((string) $row['html_encrypted']) : null,
            ];
        }

        return $rows;
    }

    /**
     * The symmetric-outcome rule for the last registration (RegistrationService): its deferred
     * action queued EXACTLY TWO messages and the request none — first the registrant's own
     * ($purpose, to $email), due at once and so already delivered after the response, then a
     * second one (a holder alert or a decoy: $secondPurpose) still waiting, due
     * SECOND_MESSAGE_MIN_SECONDS–SECOND_MESSAGE_MAX_SECONDS after it was queued.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the two decrypted rows
     */
    protected function assertTwoRegistrationMessages(string $email, string $purpose, string $secondPurpose, string $label = ''): array
    {
        $this->assertSame([], $this->lastQueuedMail, "{$label}: nothing queued inside the request");
        $rows = $this->lastQueuedRows();
        $this->assertCount(2, $rows, "{$label}: exactly two messages");
        [$own, $second] = $rows;
        $this->assertSame([$email, $purpose], [$own['to'], $own['purpose']], "{$label}: the registrant's own message first");
        $this->assertContains($own['status'], ['sent', 'suppressed'], "{$label}: due at once, delivered after the response");
        $this->assertSame([$secondPurpose, 'queued', 0], [$second['purpose'], $second['status'], (int) $second['attempts']], "{$label}: second");
        $dueIn = (int) $second['due_in_seconds'];
        $this->assertGreaterThanOrEqual(RegistrationService::SECOND_MESSAGE_MIN_SECONDS - 60, $dueIn, "{$label}: second message delay");
        $this->assertLessThanOrEqual(RegistrationService::SECOND_MESSAGE_MAX_SECONDS, $dueIn, "{$label}: second message delay");
        if ($secondPurpose === Mailer::DECOY_PURPOSE) {
            $this->assertSame(Mailer::DECOY_RECIPIENT, $second['to'], "{$label}: a decoy goes nowhere");
        }

        return [$own, $second];
    }

    /**
     * The verification token in a message, or null when it carries none.
     *
     * @param array{body: string} $message
     */
    protected function tokenIn(array $message): ?string
    {
        return preg_match('#/register/verify/([A-Za-z0-9_\-]+)#', $message['body'], $m) === 1 ? $m[1] : null;
    }

    /**
     * Register through the form and return the token of the one email the registration queued
     * for the typed address (nothing is sent or queued inside the request; the deferred action
     * queues it and it is delivered right after).
     */
    protected function registerForToken(string $email, string $number, string $idType = 'national_id'): string
    {
        $this->submitRegistration($email, $number, $idType)->assertRedirect('/register/check-email');
        $this->assertSame([], $this->lastRequestSends, 'nothing is sent inside the registration request');
        $this->assertSame([], $this->lastQueuedMail, 'nothing is queued inside the registration request');
        $mail = $this->lastRequestMailTo($email);
        $this->assertCount(1, $mail);
        $token = $this->tokenIn($mail[0]);
        $this->assertNotNull($token, 'the registration email carries a verification link');

        return $token;
    }

    /**
     * Register and confirm the email address (the account becomes active, trust tier pending).
     *
     * @return array{user_id: string, profile_id: string, tvms_reference: string}
     */
    protected function registeredTenant(string $email, string $number, string $idType = 'national_id'): array
    {
        $token = $this->registerForToken($email, $number, $idType);
        $this->asGuest()->get('/register/verify/' . $token)->assertRedirect('/login');

        return $this->registration($email);
    }

    /**
     * The account and profile a registration created.
     *
     * @return array{user_id: string, profile_id: string, tvms_reference: string}
     */
    protected function registration(string $email): array
    {
        $row = $this->db->fetchOne(
            'SELECT u.id AS user_id, p.id AS profile_id, p.tvms_reference
               FROM users u JOIN tenant_profiles p ON p.user_id = u.id WHERE u.identifier = ?',
            [$email],
        );
        $this->assertNotNull($row, "no registration for {$email}");

        return [
            'user_id' => (string) $row['user_id'],
            'profile_id' => (string) $row['profile_id'],
            'tvms_reference' => (string) $row['tvms_reference'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function profileRow(string $profileId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$profileId]);
        $this->assertNotNull($row);

        return $row;
    }

    protected function identityHash(string $number, string $idType = 'national_id'): string
    {
        return $this->factory->hasher()->lookup($number, $idType === 'passport' ? Hasher::KIND_PASSPORT : Hasher::KIND_NATIONAL_ID);
    }

    /**
     * Queued mail (mail_outbox), decrypted, oldest first; optionally only one purpose.
     *
     * @return list<array<string, mixed>> rows with 'to', 'text' and 'html' in clear
     */
    protected function queuedMail(?string $purpose = null): array
    {
        $crypto = $this->factory->container->get(Crypto::class);
        $rows = $this->db->fetchAll(
            'SELECT * FROM mail_outbox WHERE (? IS NULL OR purpose = ?) ORDER BY created_at, id',
            [$purpose, $purpose],
        );

        return array_map(static fn (array $row): array => $row + [
            'to' => $crypto->decrypt((string) $row['recipient_encrypted']),
            'text' => $crypto->decrypt((string) $row['text_encrypted']),
            'html' => $row['html_encrypted'] !== null ? $crypto->decrypt((string) $row['html_encrypted']) : null,
        ], $rows);
    }

    /**
     * Queued mail addressed to one recipient.
     *
     * @return list<array<string, mixed>>
     */
    protected function queuedMailTo(string $recipient): array
    {
        return array_values(array_filter($this->queuedMail(), static fn (array $row): bool => $row['to'] === $recipient));
    }
}
