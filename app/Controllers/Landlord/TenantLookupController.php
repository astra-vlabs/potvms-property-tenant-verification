<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\TenantLookupService;

/**
 * Landlord-side tenant lookup before letting (§5.5, §5.10). The search is a POST so a
 * national ID never appears in a URL, browser history or server access log; the result is
 * rendered directly and shows only the minimum-disclosure fields.
 */
final class TenantLookupController
{
    public function __construct(
        private readonly TenantLookupService $lookup,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /landlord/tenant-lookup — the search form.
     */
    public function show(Request $request): Response
    {
        return $this->view->render('landlord/tenant-lookup/index', ['result' => null, 'by' => 'reference'], 'Tenant lookup');
    }

    /**
     * POST /landlord/tenant-lookup — search by POTVMS reference or national ID (audited, even on no match).
     */
    public function search(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'by' => 'required|in:' . TenantLookupService::BY_REFERENCE . ',' . TenantLookupService::BY_NATIONAL_ID,
            'query' => 'required|string|min:4|max:40',
        ], ['by' => 'search type', 'query' => 'POTVMS reference or national ID'], '/landlord/tenant-lookup');
        $result = $this->lookup->lookup($request->user(), (string) $data['by'], (string) $data['query']);

        return $this->view->render('landlord/tenant-lookup/index', ['result' => $result, 'by' => $data['by']], 'Tenant lookup');
    }
}
