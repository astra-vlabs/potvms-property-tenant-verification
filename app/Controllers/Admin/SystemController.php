<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\SystemHealthService;

/**
 * System health view: database, migrations, encryption key, backups, scheduled jobs (§5.14).
 */
final class SystemController
{
    public function __construct(private readonly SystemHealthService $system, private readonly View $view)
    {
    }

    /**
     * GET /admin/system
     */
    public function index(Request $request): Response
    {
        return $this->view->render('admin/system/index', ['health' => $this->system->health($request->user())], 'System health');
    }
}
