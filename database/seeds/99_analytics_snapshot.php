<?php

declare(strict_types=1);

use App\Core\Container;
use App\Services\Analytics\AnalyticsRefreshService;

/*
 * The last seed: compute today's analytics snapshot from the seeded data (the analytics-refresh job does the
 * same nightly), so the insight dashboards have figures straight after `php database/seed.php`. Idempotent:
 * a refresh replaces the whole day.
 */

return static function (Container $c): void {
    $result = $c->get(AnalyticsRefreshService::class)->refresh();
    echo '  analytics snapshot ' . $result['date'] . ': ' . $result['rows'] . ' figures over ' . $result['areas'] . " areas\n";
};
