<?php

declare(strict_types=1);

use App\Core\Router;

/*
 * Route table. Each module owns one file in config/routes/ that returns
 * `function (Router $router): void`. Files load in name order.
 *
 * Middleware per route (the kernel always applies them in this order and adds CSRF to every
 * state-changing request automatically):
 *   throttle:<bucket>   rate limit (buckets in config.php `throttle`)
 *   guest               signed-out users only
 *   auth                signed-in and active (ActiveAccount runs implicitly)
 *   role:<key>[,<key>]  tenant | landlord | platform_admin | institution | institution.<verifier|officer|supervisor|auditor>
 */

return static function (Router $router): void {
    foreach (glob(__DIR__ . '/routes/*.php') ?: [] as $file) {
        (require $file)($router);
    }
};
