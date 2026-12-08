<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\AdminSettingsService;
use App\Services\Dashboards\AdminSettingsLayout;

/**
 * Platform settings and reference data: business limits and verification purposes (§5.14, §5.7).
 */
final class SettingsController
{
    public function __construct(
        private readonly AdminSettingsService $settings,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /admin/settings — the limits in their cards (with when each was last changed, if ever), then
     * the purposes: one form, one save bar.
     */
    public function index(Request $request): Response
    {
        $data = $this->settings->all($request->user());

        return $this->view->render('admin/settings/index', [
            'groups' => AdminSettingsLayout::groups($data['settings']),
            'history' => AdminSettingsLayout::history($data['settings']),
            'purposes' => $data['purposes'],
            'otherPurpose' => AdminSettingsService::OTHER_PURPOSE,
        ], 'Settings');
    }

    /**
     * PUT /admin/settings/purposes — verification purpose labels and active flags on their own
     * (§5.7, §5.14). The settings page saves them with the limits through update().
     */
    public function updatePurposes(Request $request): Response
    {
        $changed = $this->settings->updatePurposes($request->user(), $request->input('purposes', []));
        $this->session->flash('success', $changed === []
            ? 'No verification purposes were changed.'
            : 'Saved ' . count($changed) . ' verification purpose(s): ' . implode(', ', $changed) . '.');

        return Response::redirect('/admin/settings');
    }

    /**
     * PUT /admin/settings — the limits and, when the form carries them, the verification purposes,
     * saved together; the service validates every value and writes nothing unless all pass.
     */
    public function update(Request $request): Response
    {
        $values = $request->only(array_keys(AdminSettingsService::RANGES));
        $changed = $this->settings->save($request->user(), $values, $request->input('purposes'));
        $this->session->flash('success', AdminSettingsLayout::savedMessage($changed));

        return Response::redirect('/admin/settings');
    }
}
