<?php

declare(strict_types=1);

/*
 * Test shim, loaded by fpm-router.php into the built-in server started by
 * HttpServer(fpmShim: true): defines fastcgi_finish_request() so public/index.php takes its
 * PHP-FPM branch (run the request's deferred actions right after the response). It only
 * flushes the response the way the built-in server can; the real function releases the
 * client, which only PHP-FPM can do.
 */

function fastcgi_finish_request(): bool
{
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();

    return true;
}
