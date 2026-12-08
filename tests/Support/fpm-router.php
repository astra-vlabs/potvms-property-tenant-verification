<?php

declare(strict_types=1);

/*
 * Router for the built-in server started by HttpServer(fpmShim: true): defines
 * fastcgi_finish_request() (fpm-shim.php) and then runs public/index.php, which therefore takes
 * its PHP-FPM branch. (php -S does not apply auto_prepend_file to its router script.)
 */

require_once __DIR__ . '/fpm-shim.php';

return require __DIR__ . '/../../public/index.php';
