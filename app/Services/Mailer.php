<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Hasher;
use App\Core\Logger;
use App\Core\Uuid;
use App\Repositories\MailOutboxRepository;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTransport;

/**
 * Outgoing messages: password recovery, registration verification, identity outcomes and
 * ZRP access notices.
 *
 * Delivery goes through the configured MailTransport (config `mail.driver`):
 *   smtp  — real email via PHPMailer (mail.spacemail.com with the syndicated.co.zw mailbox;
 *           From/Reply-To are POTVMS addresses; secrets only in git-ignored config/env.php)
 *   log   — development without a server: nothing is delivered
 *   array — tests (forced whenever APP_ENV=testing): in memory only, never the network
 *
 * Safety rules, whatever the driver:
 * - Reserved/test domains (config `mail.suppress_domains`: .test, .local, example.com, ...) are
 *   never delivered to — the demo accounts use them — and are logged as "suppressed".
 * - Phone-number recipients are suppressed: there is no SMS gateway yet.
 * - A delivery failure is logged (without credentials, the recipient only as a keyed hash and
 *   any address in the transport's error text replaced) and reported as "failed"; callers
 *   must never reveal it to the requester (recovery/registration answers stay neutral).
 * - The mail log (config `mail.log_path`, default storage/mail.log, git-ignored) records one
 *   line per message. Recipients are written in clear and the body of undelivered messages
 *   is included only in 'local'/'testing' (so a developer can follow a link sent to a demo
 *   address); elsewhere the recipient is a keyed hash and bodies are never written.
 *
 * Queued mail (queue()): a message that must not be sent inside the request is rendered at once
 * and stored in mail_outbox with the recipient and both bodies encrypted, due at once or after
 * a delay ($delaySeconds: a registration's second message). Nothing is delivered or logged at
 * that point; OutboxDispatcher (on PHP-FPM public/index.php right after the response;
 * bin/worker.php, the send-queued-mail and process-deferred-actions jobs) later delivers it
 * through send(), so every rule above still applies, records the outcome on the row and
 * retries a failed delivery.
 *
 * Mail a public form sends only in some cases (password recovery, registration link resends,
 * registration itself) is not sent from the request at all: the request queues a
 * DeferredActions entry, and its handler — outside any HTTP request — decides what to send and
 * queue()s it. It never sends itself: the worker delivers each queued message in its own process
 * (OutboxDispatcher::dispatchIsolated), so neither a response, nor its timing, nor when anyone
 * else's email arrives can reveal whether an account exists.
 *
 * Decoys (queueDecoy()). Those handlers queue the SAME number of messages, at the same times,
 * whatever they found: when an outcome has no real message to send (an unknown address, a
 * coalesced request, a registration whose number has no identity-checked holder), a decoy
 * takes its place. A decoy is an ordinary outbox row — purpose DECOY_PURPOSE, recipient
 * DECOY_RECIPIENT (the reserved '.invalid' domain), a fixed message of about the size of a real
 * one, the same three columns encrypted — so it costs the same queue work and goes through the
 * same delivery child, which ends 'suppressed' without any network. send() refuses to hand a
 * decoy to the transport even if 'mail.suppress_domains' were misconfigured, and a decoy is
 * neither logged in the mail log nor listed in sent(), nor counted in the delivery summaries
 * (OutboxDispatcher): it is not mail to anyone.
 */
final class Mailer
{
    public const STATUS_SENT = 'sent';
    public const STATUS_SUPPRESSED = 'suppressed';
    public const STATUS_FAILED = 'failed';

    /** mail_outbox purpose of a decoy (queueDecoy()). */
    public const DECOY_PURPOSE = 'decoy';

    /** Recipient of every decoy: a reserved domain (RFC 2606 '.invalid') that is never delivered to. */
    public const DECOY_RECIPIENT = 'decoy@potvms.invalid';

    /** Environments whose mail log may hold recipients and undelivered bodies (with working links). */
    public const FULL_OUTBOX_ENVIRONMENTS = ['local', 'testing'];

    /** @var list<array{to: string, subject: string, body: string, html: string|null, channel: string, status: string, sent_at: string}> */
    private array $sent = [];

    /** @var list<string> mail_outbox ids queued by this process */
    private array $queued = [];

    public function __construct(
        private readonly Config $config,
        private readonly Hasher $hasher,
        private readonly Logger $logger,
        private readonly MailTransport $transport,
        private readonly Crypto $crypto,
        private readonly MailOutboxRepository $outbox,
    ) {
    }

    /**
     * Send a message to an email address (or, once a gateway exists, a phone number).
     *
     * A decoy — $purpose DECOY_PURPOSE (OutboxDispatcher passes the row's purpose) or the
     * DECOY_RECIPIENT address — is suppressed here unconditionally, before the domain rules: it
     * never reaches the transport, whatever 'mail.suppress_domains' says, and it is neither
     * logged nor listed in sent().
     *
     * @param string|null $purpose the mail_outbox purpose of a queued message (null: direct mail)
     * @return string one of the STATUS_* constants
     */
    public function send(string $to, string $subject, string $body, ?string $html = null, ?string $purpose = null): string
    {
        if (self::isDecoy($purpose, $to)) {
            return self::STATUS_SUPPRESSED;
        }
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $message = new MailMessage(trim($to), $subject, $body, $html);
        $status = self::STATUS_SENT;

        if (!$message->isEmail() || $this->suppressed($message->domain())) {
            $status = self::STATUS_SUPPRESSED;
        } else {
            try {
                $this->transport->deliver($message);
            } catch (\Throwable $e) {
                $status = self::STATUS_FAILED;
                $this->logger->error('Mail delivery failed', [
                    'transport' => $this->transport->name(),
                    'recipient' => $this->hasher->lookup($message->to, Hasher::KIND_IDENTIFIER),
                    // SMTP errors may quote the recipient ("recipients failed: x@y"): never in clear.
                    'error' => (string) preg_replace('/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+/', '[address]', $e->getMessage()),
                ]);
            }
        }

        $this->sent[] = [
            'to' => $message->to,
            'subject' => $subject,
            'body' => $body,
            'html' => $html,
            'channel' => $message->isEmail() ? 'email' : 'sms',
            'status' => $status,
            'sent_at' => date('Y-m-d H:i:s'),
        ];
        $this->log($message, $status);

        return $status;
    }

    /**
     * Send a simple branded message: a heading, paragraphs and an optional call-to-action link.
     * Builds both the plain-text and the HTML version (all values escaped).
     *
     * @param list<string> $paragraphs plain text
     * @return string one of the STATUS_* constants
     */
    public function sendTemplate(
        string $to,
        string $subject,
        string $heading,
        array $paragraphs,
        ?string $actionUrl = null,
        ?string $actionLabel = null,
    ): string {
        [$text, $html] = self::render($heading, $paragraphs, $actionUrl, $actionLabel);

        return $this->send($to, $subject, $text, $html);
    }

    /**
     * Queue a branded message (the sendTemplate() template) for OutboxDispatcher instead of
     * sending it now. The recipient and the rendered bodies are stored encrypted; nothing is
     * delivered or logged here. Call it inside the transaction of the action it belongs to, so
     * the message exists only if that action commits.
     *
     * @param string $purpose short code stored on the outbox row, e.g. 'registration.holder_alert'
     * @param list<string> $paragraphs plain text
     * @param int $delaySeconds the message becomes due this many seconds from now (database time); 0 = at once
     * @return string the mail_outbox id
     */
    public function queue(
        string $purpose,
        string $to,
        string $subject,
        string $heading,
        array $paragraphs,
        ?string $actionUrl = null,
        ?string $actionLabel = null,
        int $delaySeconds = 0,
    ): string {
        [$text, $html] = self::render($heading, $paragraphs, $actionUrl, $actionLabel);
        $id = Uuid::v4();
        $this->outbox->insert([
            'id' => $id,
            'purpose' => mb_substr($purpose, 0, 40),
            'recipient_encrypted' => $this->crypto->encrypt(trim($to)),
            'subject' => mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 255),
            'text_encrypted' => $this->crypto->encrypt($text),
            'html_encrypted' => $this->crypto->encrypt($html),
            'status' => MailOutboxRepository::STATUS_QUEUED,
        ], max(0, $delaySeconds));
        $this->queued[] = $id;

        return $id;
    }

    /**
     * Queue a decoy in place of a real message (see the class docblock): the same queue() work
     * — one outbox INSERT, the recipient and both bodies encrypted — for a fixed message of
     * about a real one's size, to DECOY_RECIPIENT with purpose DECOY_PURPOSE. Its delivery child
     * ends 'suppressed' and nothing leaves the server. Call it where the real message would have
     * been queued, in the same transaction, with the same $delaySeconds.
     *
     * @return string the mail_outbox id
     */
    public function queueDecoy(int $delaySeconds = 0): string
    {
        return $this->queue(
            self::DECOY_PURPOSE,
            self::DECOY_RECIPIENT,
            'POTVMS delivery check',
            'Delivery check',
            [
                'This message is generated by POTVMS for its own delivery checks and is never sent to anyone. It keeps '
                . 'the work of every public form the same whatever the details typed into it were.',
                'It is stored like any other queued message, handed to a delivery process of its own and then '
                . 'suppressed there, because its address is on a reserved domain that never receives mail.',
                'Nothing needs to be done about it. Delivered, suppressed or failed rows are removed with the rest of '
                . 'the finished outbox after the retention period.',
            ],
            rtrim((string) $this->config->get('app.url', ''), '/') . '/login',
            'Sign in',
            $delaySeconds,
        );
    }

    /**
     * Whether a message is a decoy: its outbox purpose is DECOY_PURPOSE or its recipient is
     * DECOY_RECIPIENT (either suffices, so neither a purpose nor an address typo lets a decoy out).
     */
    public static function isDecoy(?string $purpose, string $to): bool
    {
        return $purpose === self::DECOY_PURPOSE || strcasecmp(trim($to), self::DECOY_RECIPIENT) === 0;
    }

    /**
     * mail_outbox ids this process queued, oldest first: what the request queued itself and
     * what its deferred actions queued (a registration's messages, a reset link, decoys). On
     * PHP-FPM public/index.php delivers exactly these, in this order, after the response; a
     * message queued with a delay is not due yet and is left to the worker. An id queued inside
     * a transaction that was then rolled back is listed too; delivering it finds no row and
     * skips it.
     *
     * @return list<string>
     */
    public function queuedIds(): array
    {
        return $this->queued;
    }

    /**
     * The plain-text and HTML versions of a branded message: a heading, paragraphs and an
     * optional call-to-action link (every value escaped in the HTML).
     *
     * @param list<string> $paragraphs plain text
     * @return array{0: string, 1: string} [text, html]
     */
    public static function render(string $heading, array $paragraphs, ?string $actionUrl = null, ?string $actionLabel = null): array
    {
        $footer = 'This message was sent by POTVMS, the Property Owners and Tenants Verification Management System. '
            . 'If you were not expecting it, you can ignore it or reply to let us know.';

        $text = $heading . "\n\n" . implode("\n\n", $paragraphs);
        if ($actionUrl !== null) {
            $text .= "\n\n" . ($actionLabel ?? 'Open') . ': ' . $actionUrl;
        }
        $text .= "\n\n-- \n" . $footer;

        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        // Email clients need inline styles and cannot read tokens.css: the values are the brand tokens
        // (--canvas, --ink, --line, --text-muted; pill buttons in ink), so a message looks like the site.
        $html = '<!DOCTYPE html><html lang="en"><body style="margin:0;padding:24px;background:#f6f6f4;'
            . 'font-family:Manrope,Segoe UI,Arial,sans-serif;color:#000000">'
            . '<div style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #e7e7e5;border-radius:8px;overflow:hidden">'
            . '<div style="background:#000000;color:#ffffff;padding:14px 20px;font-weight:700">POTVMS</div>'
            . '<div style="padding:20px"><h1 style="font-size:20px;margin:0 0 12px">' . $h($heading) . '</h1>';
        foreach ($paragraphs as $paragraph) {
            $html .= '<p style="margin:0 0 12px;line-height:1.5">' . nl2br($h($paragraph)) . '</p>';
        }
        if ($actionUrl !== null) {
            $html .= '<p style="margin:20px 0"><a href="' . $h($actionUrl) . '" style="background:#000000;color:#ffffff;'
                . 'padding:12px 22px;border-radius:999px;text-decoration:none;font-weight:600">'
                . $h($actionLabel ?? 'Open') . '</a></p>'
                . '<p style="font-size:13px;color:#6b6b6b;word-break:break-all">' . $h($actionUrl) . '</p>';
        }
        $html .= '</div><div style="padding:12px 20px;font-size:12px;color:#6b6b6b;border-top:1px solid #e7e7e5">'
            . $h($footer) . '</div></div></body></html>';

        return [$text, $html];
    }

    /**
     * Replace secret tokens in links: ".../recover/abc" and ".../register/verify/abc" → "[redacted]".
     */
    public static function redact(string $body): string
    {
        return (string) preg_replace('#/(recover|register/verify)/[A-Za-z0-9_\-]+#', '/$1/[redacted]', $body);
    }

    /**
     * Messages handled by this process, oldest first (tests follow links from here). Decoys are
     * not messages to anyone and are not listed.
     *
     * @return list<array{to: string, subject: string, body: string, html: string|null, channel: string, status: string, sent_at: string}>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    private function suppressed(string $domain): bool
    {
        foreach ((array) $this->config->get('mail.suppress_domains', []) as $reserved) {
            $reserved = strtolower((string) $reserved);
            if ($domain === $reserved || str_ends_with($domain, '.' . $reserved)) {
                return true;
            }
        }

        return false;
    }

    private function log(MailMessage $message, string $status): void
    {
        $full = in_array((string) $this->config->get('app.env', 'production'), self::FULL_OUTBOX_ENVIRONMENTS, true);
        $entry = sprintf(
            "[%s] driver=%s status=%s channel=%s to=%s subject=\"%s\"\n",
            date('Y-m-d H:i:s'),
            $this->transport->name(),
            $status,
            $message->isEmail() ? 'email' : 'sms',
            $full ? $message->to : 'recipient#' . $this->hasher->lookup($message->to, Hasher::KIND_IDENTIFIER),
            $message->subject,
        );
        if ($full && $status !== self::STATUS_SENT) {
            $entry .= rtrim($message->text) . "\n---\n";
        }

        $path = (string) $this->config->get('mail.log_path', dirname(__DIR__, 2) . '/storage/mail.log');
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0750, true);
        }
        @file_put_contents($path, $entry, FILE_APPEND | LOCK_EX);
    }
}
