<?php

declare(strict_types=1);

use App\Controllers\DesignController;
use App\Core\App;
use App\Core\Router;

/*
 * Development-only design gallery: every component state, the icon set, the illustrations and
 * the chart kit on one page (/_design), for visual QA. Never registered in production.
 */

return static function (Router $router): void {
    try {
        $env = (string) App::config('app.env', 'production');
    } catch (\LogicException) {
        // Route table loaded without a booted container (e.g. a unit test): fall back to the process env.
        $env = (string) (getenv('APP_ENV') ?: 'production');
    }
    if ($env === 'production') {
        return;
    }

    $router->get('/_design', [DesignController::class, 'index']);
};
