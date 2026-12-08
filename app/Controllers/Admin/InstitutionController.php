<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Dashboards\AdminDashboardInstitutionChecks;
use App\Services\InstitutionService;

/**
 * Institution onboarding, editing, suspension and reactivation (FR2, §4.3, §5.2).
 */
final class InstitutionController
{
    public function __construct(
        private readonly InstitutionService $institutions,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly AdminDashboardInstitutionChecks $checks,
    ) {
    }

    /**
     * GET /admin/institutions — filtered list.
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), [
            'type' => 'nullable|in:' . implode(',', array_keys(InstitutionService::TYPES)),
            'status' => 'nullable|in:active,suspended',
            'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
        ], [], '/admin/institutions');

        $result = $this->institutions->list(
            $request->user(),
            ['type' => $filters['type'], 'status' => $filters['status'], 'term' => $filters['q']],
            (int) ($filters['page'] ?? 1),
        );

        return $this->view->render('admin/institutions/index', $result + [
            'filters' => $filters,
            'types' => InstitutionService::TYPES,
            'levels' => InstitutionService::ACCESS_LEVELS,
        ], 'Institutions');
    }

    /**
     * GET /admin/institutions/new
     */
    public function create(Request $request): Response
    {
        return $this->view->render('admin/institutions/form', [
            'institution' => null,
            'types' => InstitutionService::TYPES,
            'levels' => InstitutionService::ACCESS_LEVELS,
            'levelsByType' => InstitutionService::ACCESS_LEVELS_BY_TYPE,
        ], 'New institution');
    }

    /**
     * POST /admin/institutions
     */
    public function store(Request $request): Response
    {
        $data = $this->validated($request, '/admin/institutions/new');
        $institution = $this->institutions->create($request->user(), $data);
        $this->session->flash('success', sprintf(
            'Institution %s (%s) created on %s. Attach its accounts from Accounts → New account.',
            $institution['name'],
            $institution['code'],
            format_date((string) $institution['created_at'], true),
        ));

        return Response::redirect('/admin/institutions/' . $institution['id']);
    }

    /**
     * GET /admin/institutions/{id}
     */
    public function show(Request $request): Response
    {
        $data = $this->institutions->show($request->user(), $request->param('id'));

        return $this->view->render('admin/institutions/show', $data + [
            // Check activity (counts only) for institutions that check certificates; null otherwise.
            'activity' => $this->checks->forInstitution($request->user(), $data['institution']),
            'types' => InstitutionService::TYPES,
            'levels' => InstitutionService::ACCESS_LEVELS,
        ], (string) $data['institution']['name']);
    }

    /**
     * GET /admin/institutions/{id}/edit
     */
    public function edit(Request $request): Response
    {
        $institution = $this->institutions->forEdit($request->user(), $request->param('id'));

        return $this->view->render('admin/institutions/form', [
            'institution' => $institution,
            'types' => InstitutionService::TYPES,
            'levels' => InstitutionService::ACCESS_LEVELS,
            'levelsByType' => InstitutionService::ACCESS_LEVELS_BY_TYPE,
        ], 'Edit institution');
    }

    /**
     * PUT /admin/institutions/{id}
     */
    public function update(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validated($request, '/admin/institutions/' . $id . '/edit');
        $this->institutions->update($request->user(), $id, $data);
        $this->session->flash('success', 'Institution ' . $data['code'] . ' updated.');

        return Response::redirect('/admin/institutions/' . $id);
    }

    /**
     * POST /admin/institutions/{id}/suspend
     */
    public function suspend(Request $request): Response
    {
        $id = $request->param('id');
        $reason = $this->reason($request, '/admin/institutions/' . $id);
        $this->institutions->suspend($request->user(), $id, $reason);
        $this->session->flash('success', 'Institution suspended. Its users are signed out and blocked immediately.');

        return Response::redirect('/admin/institutions/' . $id);
    }

    /**
     * POST /admin/institutions/{id}/reactivate
     */
    public function reactivate(Request $request): Response
    {
        $id = $request->param('id');
        $reason = $this->reason($request, '/admin/institutions/' . $id);
        $this->institutions->reactivate($request->user(), $id, $reason);
        $this->session->flash('success', 'Institution reactivated. Its active accounts can sign in again.');

        return Response::redirect('/admin/institutions/' . $id);
    }

    /**
     * @return array{name: string, code: string, type: string, access_level: string, contact_email: string|null, contact_phone: string|null,
     *     jurisdiction_city: string|null}
     */
    private function validated(Request $request, string $back): array
    {
        $data = $this->validator->validate($request->all(), [
            'name' => 'required|string|min:3|max:150',
            'code' => 'required|string|regex:/^[A-Za-z0-9][A-Za-z0-9\-]{1,19}$/',
            'type' => 'required|in:' . implode(',', array_keys(InstitutionService::TYPES)),
            'access_level' => 'required|in:' . implode(',', array_keys(InstitutionService::ACCESS_LEVELS)),
            'contact_email' => 'nullable|email|max:190',
            'contact_phone' => 'nullable|string|regex:/^\+?[0-9 \-]{7,20}$/',
            'jurisdiction_city' => 'nullable|string|max:80',
        ], ['code' => 'institution code', 'access_level' => 'access level', 'jurisdiction_city' => 'jurisdiction city'], $back);

        return [
            'name' => (string) $data['name'],
            'code' => (string) $data['code'],
            'type' => (string) $data['type'],
            'access_level' => (string) $data['access_level'],
            'contact_email' => $data['contact_email'],
            'contact_phone' => $data['contact_phone'],
            // Only a council has a jurisdiction (its /council/insights scope); any other type keeps none.
            'jurisdiction_city' => $data['type'] === 'council' && trim((string) ($data['jurisdiction_city'] ?? '')) !== ''
                ? trim((string) preg_replace('/\s+/u', ' ', (string) $data['jurisdiction_city']))
                : null,
        ];
    }

    private function reason(Request $request, string $back): string
    {
        $data = $this->validator->validate($request->all(), ['reason' => 'required|string|min:5|max:255'], [], $back);

        return (string) $data['reason'];
    }
}
