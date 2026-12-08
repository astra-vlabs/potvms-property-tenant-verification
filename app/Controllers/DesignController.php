<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Dashboards\TenantCertificatePageService;

/**
 * Development-only design gallery (/_design; config/routes/99_design.php registers it only
 * outside production). Shows every component state, the colour tokens, the type scale, the
 * icon sprite, the workspace patterns, the certificate stage, the illustrations and the chart kit, so
 * design work can be checked by eye. ?only=<section id> renders a single section (handy for tall phone
 * captures). The stage sample's QR code is built here from a made-up link, as the tenant's page builds
 * its own (TenantCertificatePageService::qr), so the view never calls a service.
 */
final class DesignController
{
    public function __construct(private readonly View $view)
    {
    }

    public function index(Request $request): Response
    {
        $sprite = dirname(__DIR__, 2) . '/public/assets/icons.svg';
        $icons = [];
        if (is_file($sprite) && preg_match_all('/<symbol id="i-([a-z0-9-]+)"/', (string) file_get_contents($sprite), $m) > 0) {
            $icons = $m[1];
        }

        $only = $request->query('only');
        $only = is_string($only) && preg_match('/^[a-z-]{1,32}$/', $only) === 1 ? $only : null;

        $stageQr = TenantCertificatePageService::qr('https://potvms.example/verify/SAMPLE-DEMO01-NOT-A-REAL-TOKEN');

        return $this->view->render('design/index', ['icons' => $icons, 'only' => $only, 'stageQr' => $stageQr], 'Design system');
    }
}
