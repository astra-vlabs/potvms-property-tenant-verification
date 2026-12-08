<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\TenantProfileService;

/**
 * The tenant's own identity profile and identity change requests (FR5, §5.4).
 */
final class ProfileController
{
    public function __construct(
        private readonly TenantProfileService $profiles,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /tenant/profile — name, TVMS reference, masked identity numbers, trust tier, requests.
     */
    public function show(Request $request): Response
    {
        $data = $this->profiles->ownProfile($request->user());

        return $this->view->render('tenant/profile/show', $data + [
            'tiers' => TenantProfileService::TIERS,
            'fields' => TenantProfileService::CHANGE_FIELDS,
        ], 'My profile');
    }

    /**
     * POST /tenant/profile/change-requests — ask for an identity field to be changed.
     */
    public function requestChange(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'field' => 'required|in:' . implode(',', array_keys(TenantProfileService::CHANGE_FIELDS)),
            'new_value' => 'required|string|max:150',
            'reason' => 'required|string|min:10|max:255',
        ], ['field' => 'detail to change', 'new_value' => 'new value'], '/tenant/profile');

        $result = $this->profiles->requestChange(
            $request->user(),
            (string) $data['field'],
            (string) $data['new_value'],
            (string) $data['reason'],
        );
        $this->session->flash('success', sprintf(
            'Change request for your %s submitted on %s (profile %s). An administrator will review it; your profile is unchanged until then.',
            mb_strtolower(TenantProfileService::CHANGE_FIELDS[$result['field']]),
            format_date($result['submitted_at'], true),
            $result['tvms_reference'],
        ));

        return Response::redirect('/tenant/profile');
    }

    /**
     * GET /tenant/profile/change-requests/{id} — one of the tenant's own requests.
     */
    public function showChange(Request $request): Response
    {
        $data = $this->profiles->ownChangeRequest($request->user(), $request->param('id'));

        return $this->view->render('tenant/profile/change', $data + ['fields' => TenantProfileService::CHANGE_FIELDS], 'Change request');
    }
}
