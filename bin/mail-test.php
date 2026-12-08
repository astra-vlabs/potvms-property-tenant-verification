<?php

declare(strict_types=1);

/*
 * Check the outgoing mail configuration.
 *
 *   php bin/mail-test.php --check              connect + authenticate to the SMTP server, send nothing
 *   php bin/mail-test.php --to=you@domain.com  send one test message to that address
 *
 * Credentials come from config/env.php (MAIL_*). Nothing secret is printed.
 */

use App\Core\Bootstrap;
use App\Core\Config;
use App\Services\Mailer;
use PHPMailer\PHPMailer\PHPMailer;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$container = Bootstrap::createContainer($basePath);
$config = $container->get(Config::class);
$mail = (array) $config->get('mail');
$options = getopt('', ['check', 'to:']);

printf(
    "driver=%s host=%s port=%d encryption=%s username=%s from=\"%s\" <%s> reply-to=%s\n",
    $mail['driver'],
    $mail['host'],
    $mail['port'],
    $mail['encryption'],
    $mail['username'],
    $mail['from_name'],
    $mail['from_address'],
    $mail['reply_to'] !== '' ? $mail['reply_to'] : '-',
);

if (isset($options['check'])) {
    $smtp = new PHPMailer(true);
    $smtp->isSMTP();
    $smtp->Host = (string) $mail['host'];
    $smtp->Port = (int) $mail['port'];
    $smtp->SMTPAuth = true;
    $smtp->Username = (string) $mail['username'];
    $smtp->Password = (string) $mail['password'];
    $smtp->SMTPSecure = strtolower((string) $mail['encryption']) === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : PHPMailer::ENCRYPTION_SMTPS;
    $smtp->Timeout = (int) $mail['timeout'];
    try {
        $ok = $smtp->smtpConnect();
        $smtp->smtpClose();
    } catch (\Throwable $e) {
        $ok = false;
    }
    echo $ok ? "SMTP connection and authentication OK (nothing sent).\n" : "SMTP check FAILED: {$smtp->ErrorInfo}\n";
    exit($ok ? 0 : 1);
}

if (isset($options['to'])) {
    $status = $container->get(Mailer::class)->sendTemplate(
        (string) $options['to'],
        'POTVMS test message',
        'Mail delivery works',
        ['This is a test message from the POTVMS mail configuration check (bin/mail-test.php).'],
    );
    echo "Status: {$status}\n";
    exit($status === Mailer::STATUS_SENT ? 0 : 1);
}

fwrite(STDERR, "Usage: php bin/mail-test.php --check | --to=address\n");
exit(1);
