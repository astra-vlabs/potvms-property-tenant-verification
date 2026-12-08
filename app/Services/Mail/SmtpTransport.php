<?php

declare(strict_types=1);

namespace App\Services\Mail;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * SMTP delivery through PHPMailer (config `mail.*`, secrets in config/env.php).
 *
 * The authenticated mailbox (MAIL_USERNAME) sends; recipients see the POTVMS From and
 * Reply-To addresses. Credentials are never logged: PHPMailer debug output is disabled and
 * exception messages are reduced to PHPMailer's ErrorInfo, which does not contain them.
 */
final class SmtpTransport implements MailTransport
{
    /**
     * @param array{host: string, port: int, username: string, password: string, encryption: string,
     *              from_address: string, from_name: string, reply_to: string, timeout: int} $config
     */
    public function __construct(private readonly array $config)
    {
        if ($config['host'] === '' || $config['username'] === '' || $config['password'] === '') {
            throw new \InvalidArgumentException('SMTP mail driver needs MAIL_HOST, MAIL_USERNAME and MAIL_PASSWORD in config/env.php.');
        }
    }

    public function name(): string
    {
        return 'smtp';
    }

    public function deliver(MailMessage $message): void
    {
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = $this->config['host'];
            $mail->Port = $this->config['port'];
            $mail->SMTPAuth = true;
            $mail->Username = $this->config['username'];
            $mail->Password = $this->config['password'];
            $mail->SMTPSecure = strtolower($this->config['encryption']) === 'tls'
                ? PHPMailer::ENCRYPTION_STARTTLS
                : PHPMailer::ENCRYPTION_SMTPS;
            $mail->SMTPAutoTLS = true;
            $mail->Timeout = $this->config['timeout'];
            $mail->SMTPDebug = 0;
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;

            $mail->setFrom($this->config['from_address'], $this->config['from_name'], false);
            if ($this->config['reply_to'] !== '') {
                $mail->addReplyTo($this->config['reply_to'], $this->config['from_name']);
            }
            $mail->addAddress($message->to);
            $mail->Subject = $message->subject;

            if ($message->html !== null) {
                $mail->isHTML(true);
                $mail->Body = $message->html;
                $mail->AltBody = $message->text;
            } else {
                $mail->isHTML(false);
                $mail->Body = $message->text;
            }

            $mail->send();
        } catch (MailerException $e) {
            throw new \RuntimeException('SMTP delivery failed: ' . $mail->ErrorInfo, 0);
        }
    }
}
