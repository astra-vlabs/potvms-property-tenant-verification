<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Config;
use App\Core\Hasher;
use App\Core\Logger;
use App\Repositories\MailOutboxRepository;
use App\Services\Mail\ArrayTransport;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTransport;
use App\Services\Mailer;
use Tests\Support\FeatureTestCase;

/**
 * Outgoing mail (FR1 recovery, registration, §5.9 notices):
 * - reserved/test domains and phone numbers are never delivered to (demo accounts use .test);
 * - a real address goes through the transport (SMTP in production, in-memory in tests);
 * - delivery failures are reported as "failed" and logged without the recipient in clear;
 * - the mail log holds recipients and undelivered bodies only in 'local'/'testing'; anywhere
 *   else the recipient is a keyed hash and no body (so no working reset link) is written;
 * - a decoy (Mailer::queueDecoy) is an ordinary encrypted outbox row of about a real message's
 *   size, and never reaches the transport even if 'mail.suppress_domains' is misconfigured.
 */
final class MailerOutboxTest extends FeatureTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/potvms-mailer-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function mailer(string $env, MailTransport $transport): Mailer
    {
        $config = new Config([
            'app' => ['env' => $env],
            'mail' => ['log_path' => $this->dir . '/mail.log', 'suppress_domains' => ['test', 'example.com']],
        ]);

        return new Mailer(
            $config,
            $this->factory->hasher(),
            new Logger($this->dir),
            $transport,
            $this->factory->crypto(),
            new MailOutboxRepository($this->db),
        );
    }

    private function log(): string
    {
        return (string) @file_get_contents($this->dir . '/mail.log');
    }

    public function testReservedDomainsAndPhoneNumbersAreNeverDelivered(): void
    {
        $transport = new ArrayTransport();
        $mailer = $this->mailer('production', $transport);
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $mailer->send('farai@kopje.test', 'Hi', 'x'));
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $mailer->send('someone@mail.example.com', 'Hi', 'x'));
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $mailer->send('+263 77 123 4567', 'Hi', 'x'));
        $this->assertSame([], $transport->delivered);
        $this->assertCount(3, $mailer->sent());
    }

    public function testRealAddressesAreDeliveredThroughTheTransport(): void
    {
        $transport = new ArrayTransport();
        $status = $this->mailer('production', $transport)->send('tenant@gmail.com', 'Reset', 'Body text', '<p>Body</p>');
        $this->assertSame(Mailer::STATUS_SENT, $status);
        $this->assertCount(1, $transport->delivered);
        $this->assertSame('tenant@gmail.com', $transport->delivered[0]->to);
        $this->assertSame('<p>Body</p>', $transport->delivered[0]->html);
    }

    public function testDeliveryFailureIsReportedAndLoggedWithoutTheRecipient(): void
    {
        $failing = new class () implements MailTransport {
            public function name(): string
            {
                return 'smtp';
            }

            public function deliver(MailMessage $message): void
            {
                // SMTP errors can quote the recipient; the log must not.
                throw new \RuntimeException('SMTP Error: The following recipients failed: ' . $message->to);
            }
        };
        $this->assertSame(Mailer::STATUS_FAILED, $this->mailer('production', $failing)->send('tenant@gmail.com', 'Reset', 'x'));
        $errors = (string) file_get_contents((string) glob($this->dir . '/app-*.log')[0]);
        $this->assertStringContainsString('Mail delivery failed', $errors);
        $this->assertStringNotContainsString('tenant@gmail.com', $errors);
    }

    public function testProductionLogHashesTheRecipientAndNeverWritesBodies(): void
    {
        foreach (['production', 'staging'] as $env) {
            $this->mailer($env, new ArrayTransport())->send(
                'Farai@Kopje.test',
                'Reset your POTVMS password',
                "Open this link:\nhttps://potvms.test/recover/AbC-123_xyz789TOKEN",
            );
            $log = $this->log();
            $this->assertStringNotContainsString('AbC-123_xyz789TOKEN', $log, $env);
            $this->assertStringNotContainsStringIgnoringCase('farai@kopje.test', $log, $env);
            $this->assertStringContainsString($this->factory->hasher()->lookup('farai@kopje.test', Hasher::KIND_IDENTIFIER), $log, $env);
            $this->assertStringContainsString('status=suppressed', $log, $env);
            unlink($this->dir . '/mail.log');
        }
    }

    public function testLocalLogKeepsUndeliveredBodiesSoDemoLinksCanBeFollowed(): void
    {
        foreach (['local', 'testing'] as $env) {
            $this->mailer($env, new ArrayTransport())->send('farai@kopje.test', 'Reset', 'https://potvms.test/recover/AbC-123_xyz789TOKEN');
            $log = $this->log();
            $this->assertStringContainsString('https://potvms.test/recover/AbC-123_xyz789TOKEN', $log, $env);
            $this->assertStringContainsString('to=farai@kopje.test', $log, $env);
            unlink($this->dir . '/mail.log');
        }
    }

    public function testTemplateEscapesAndCarriesBothVersions(): void
    {
        $transport = new ArrayTransport();
        $this->mailer('production', $transport)->sendTemplate(
            'tenant@gmail.com',
            'Subject',
            'Hello <script>',
            ['Line with <b>tags</b> & ampersand'],
            'https://potvms.test/recover/abc',
            'Reset password',
        );
        $message = $transport->delivered[0];
        $this->assertStringContainsString('Hello &lt;script&gt;', (string) $message->html);
        $this->assertStringContainsString('&lt;b&gt;tags&lt;/b&gt; &amp; ampersand', (string) $message->html);
        $this->assertStringContainsString('Reset password: https://potvms.test/recover/abc', $message->text);
    }

    /**
     * Decoys (symmetric outcomes of the public forms) must never leave the server, even if
     * 'mail.suppress_domains' were misconfigured (here: empty): send() suppresses a message whose
     * outbox purpose is 'decoy' or whose recipient is the decoy address before any domain rule,
     * never hands it to the transport, and neither logs it nor lists it as sent mail.
     */
    public function testADecoyNeverReachesTheTransportEvenWithoutSuppressedDomains(): void
    {
        $transport = new ArrayTransport();
        $config = new Config([
            'app' => ['env' => 'production'],
            'mail' => ['log_path' => $this->dir . '/mail.log', 'suppress_domains' => []],
        ]);
        $mailer = new Mailer(
            $config,
            $this->factory->hasher(),
            new Logger($this->dir),
            $transport,
            $this->factory->crypto(),
            new MailOutboxRepository($this->db),
        );

        $decoy = Mailer::DECOY_PURPOSE;
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $mailer->send(Mailer::DECOY_RECIPIENT, 'POTVMS delivery check', 'x', null, $decoy));
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $mailer->send('someone@gmail.com', 'Any', 'x', null, $decoy), 'the purpose alone');
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $mailer->send(' DECOY@potvms.invalid ', 'Any', 'x'), 'the address alone');
        $this->assertSame([], $transport->delivered);
        $this->assertSame([], $mailer->sent());
        $this->assertSame('', $this->log());
        // Ordinary mail is unaffected by the guard.
        $this->assertSame(Mailer::STATUS_SENT, $mailer->send('someone@gmail.com', 'Real', 'x', null, 'auth.recovery'));
        $this->assertCount(1, $transport->delivered);
    }

    /**
     * A decoy costs the same queue work as a real message: one outbox INSERT with the recipient
     * and both bodies encrypted, of about a real message's size, due at once or after the same
     * delay a real second message would have.
     */
    public function testAQueuedDecoyIsAnOrdinaryEncryptedOutboxRowOfSimilarSize(): void
    {
        $mailer = $this->mailer('production', new ArrayTransport());
        $crypto = $this->factory->crypto();
        $real = $mailer->queue('auth.recovery', 'known.person@probe.home.arpa', 'Reset your POTVMS password', 'Reset your password', [
            'Hello Nyasha,',
            'Someone (hopefully you) asked to reset the password of your POTVMS account. Open the link below within 60 minutes '
            . 'to choose a new password. The link works once.',
            'Choosing a new password signs your account out everywhere else.',
            'If you did not ask for this, ignore this message: your password has not changed.',
        ], 'https://potvms.test/recover/' . str_repeat('x', 43), 'Choose a new password');
        $decoy = $mailer->queueDecoy();
        $later = $mailer->queueDecoy(600);

        $rows = [];
        foreach (['real' => $real, 'decoy' => $decoy, 'later' => $later] as $name => $id) {
            $rows[$name] = $this->db->fetchOne(
                'SELECT *, TIMESTAMPDIFF(SECOND, NOW(), available_at) AS due_in FROM mail_outbox WHERE id = ?',
                [$id],
            );
            $this->assertNotNull($rows[$name]);
            foreach (['recipient_encrypted', 'text_encrypted', 'html_encrypted'] as $column) {
                $this->assertStringStartsWith($crypto->currentPrefix(), (string) $rows[$name][$column], "{$name} {$column}");
            }
        }
        $this->assertSame([Mailer::DECOY_PURPOSE, 'queued'], [$rows['decoy']['purpose'], $rows['decoy']['status']]);
        $this->assertSame(Mailer::DECOY_RECIPIENT, $crypto->decrypt((string) $rows['decoy']['recipient_encrypted']));
        $this->assertLessThanOrEqual(0, (int) $rows['decoy']['due_in'], 'due at once');
        $this->assertEqualsWithDelta(600, (int) $rows['later']['due_in'], 5, 'due after the delay');
        foreach (['text_encrypted', 'html_encrypted'] as $column) {
            $size = strlen($crypto->decrypt((string) $rows['decoy'][$column]));
            $realSize = strlen($crypto->decrypt((string) $rows['real'][$column]));
            $this->assertEqualsWithDelta($realSize, $size, $realSize * 0.35, "{$column}: about a real message's size");
        }
        $this->assertSame([$real, $decoy, $later], $mailer->queuedIds());
    }

    public function testRedactCoversEveryTokenLink(): void
    {
        $this->assertSame(
            'a /recover/[redacted] b /register/verify/[redacted]',
            Mailer::redact('a /recover/Tok-1_x b /register/verify/Tok_2-y'),
        );
    }
}
