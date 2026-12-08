<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

/**
 * Liveness check for monitoring and the smoke test. Reveals nothing beyond up/down.
 */
final class HealthController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function show(Request $request): Response
    {
        try {
            $this->db->fetchValue('SELECT 1');
            $database = 'ok';
        } catch (\Throwable) {
            $database = 'unavailable';
        }

        return Response::json(
            ['status' => $database === 'ok' ? 'ok' : 'degraded', 'database' => $database],
            $database === 'ok' ? 200 : 503,
        );
    }
}
