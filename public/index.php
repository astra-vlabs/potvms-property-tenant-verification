<?php

declare(strict_types=1);

/*
 * Front controller: the only PHP file the web server exposes. Everything else — app/,
 * config/, storage/, database/ — lives above the document root.
 */

use App\Core\Bootstrap;
use App\Core\Kernel;
use App\Core\Logger;
use App\Core\Request;
use App\Services\DeferredActions;
use App\Services\Mail\OutboxDispatcher;
use App\Services\Mailer;

$basePath = dirname(__DIR__);

// PHP built-in dev server: let it serve real static files under public/ directly.
if (PHP_SAPI === 'cli-server') {
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($path !== '/' && is_file(__DIR__ . $path) && !str_ends_with($path, '.php')) {
        return false;
    }
}

require $basePath . '/vendor/autoload.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $basePath . '/storage/logs/php-errors.log');
error_reporting(E_ALL);

$container = Bootstrap::createContainer($basePath);
$response = (new Kernel($container))->handle(Request::fromGlobals());

// Response::send() always states Content-Length, so the client knows the response is complete
// without waiting for the connection to close.
$response->send();

// Work a public form deferred (DeferredActions: password recovery, registration, registration
// link resends) and the mail it queued (Mailer::queue: a link, a registration's messages, a
// decoy) are handled here only on PHP-FPM, where fastcgi_finish_request() really releases the
// client. On Apache mod_php and the built-in server the process would keep the connection —
// and so the client's next request on it — busy while it ran, which would reveal that an
// account exists: there nothing runs after the response and bin/worker.php (or the cron jobs)
// picks the actions and the mail up.
// Here, only this request's own actions run (each in the configured processing slot), and then
// only the mail THIS process queued is delivered — Mailer::queuedIds(), in queue order, in this
// process: each FPM request is its own process, so no other request's email waits for this
// one's SMTP session (the worker gets the same isolation with one child per message). A message
// queued with a delay (a registration's second message, 5–30 minutes later) is not due yet and
// is left to the worker or the cron job.
if (function_exists('fastcgi_finish_request')) {
    $deferred = $container->has(DeferredActions::class) ? $container->get(DeferredActions::class)->enqueuedIds() : [];
    // Mailer is autowired: has() is true only if the request used it.
    $queued = $container->has(Mailer::class) ? $container->get(Mailer::class)->queuedIds() : [];
    if ($deferred !== [] || $queued !== []) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close(); // do not hold the session lock while the handlers run
        }
        fastcgi_finish_request();
        try {
            if ($deferred !== []) {
                $container->get(DeferredActions::class)->process($deferred);
            }
            $container->get(OutboxDispatcher::class)->dispatch($container->get(Mailer::class)->queuedIds());
        } catch (\Throwable $e) {
            // Whatever did not complete stays queued for the worker / cron job.
            $container->get(Logger::class)->error('Processing deferred actions after the response failed', [
                'exception' => $e::class,
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
        }
    }
}
