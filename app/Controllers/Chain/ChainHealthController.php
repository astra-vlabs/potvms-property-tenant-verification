<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Chain\ChainHealthService;

/**
 * The chain health dashboard (prompt "Chain Health Dashboard", "Integrity Heartbeat"):
 *
 *   GET /admin/chain    the node, the indexer and its lag, the bridge, the anchor queue, gas per anchor type with the
 *                       register's indicative cost, transactions per hour and the integrity heartbeat
 *                       (the platform admin; read-only an oversight auditor: ChainOpsGuard)
 */
final class ChainHealthController
{
    public function __construct(private readonly ChainHealthService $health, private readonly View $view)
    {
    }

    public function index(Request $request): Response
    {
        return $this->view->render('chain/health/index', $this->health->overview($request->user()), 'Chain health');
    }
}
