<?php

declare(strict_types=1);

namespace App\Controllers\Institution;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Lookups\CustomerLookupService;
use App\Services\Lookups\PropertyLookupService;

/**
 * The verifier's lookup (new-upgrade/LOOKUPS-PLAN.md): a ZIMRA verifier gets the property / landlord lookup
 * (property-level only), every other confirmation-level verifier the customer lookup behind the customer's history
 * consent. Both are POSTs, so an identity number or a consent code never appears in a URL; results are rendered,
 * never stored. The gate itself is enforced in the services (LookupGuard).
 */
final class LookupController
{
    public function __construct(
        private readonly CustomerLookupService $customers,
        private readonly PropertyLookupService $properties,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /institution/lookup
     */
    public function show(Request $request): Response
    {
        $user = $request->user();
        if ($user->institutionType === 'zimra') {
            return $this->view->render('institution/lookup/zimra', $this->properties->zimraForm($user) + ['result' => null], 'Property lookup');
        }

        return $this->view->render('institution/lookup/customer', $this->customers->form($user) + ['result' => null], 'Customer lookup');
    }

    /**
     * POST /institution/lookup
     */
    public function search(Request $request): Response
    {
        $user = $request->user();
        if ($user->institutionType === 'zimra') {
            $data = $this->validator->validate($request->all(), [
                'by' => 'required|in:' . PropertyLookupService::BY_STAND . ',' . PropertyLookupService::BY_ENTITY,
                'query' => 'required|string|min:2|max:60',
                'purpose_code' => 'required|string|max:40',
                'lookup_reason' => 'nullable|string|max:255',
            ], [
                'query' => 'stand number or landlord reference',
                'purpose_code' => 'purpose',
                'lookup_reason' => 'stated purpose',
            ], '/institution/lookup');
            $result = $this->properties->zimra($user, [
                'by' => (string) $data['by'],
                'query' => (string) $data['query'],
                'purpose_code' => (string) $data['purpose_code'],
                'lookup_reason' => $data['lookup_reason'] === null ? null : (string) $data['lookup_reason'],
            ]);

            return $this->view->render('institution/lookup/zimra', $this->properties->zimraForm($user) + ['result' => $result], 'Property lookup');
        }
        $data = $this->validator->validate($request->all(), [
            'by' => 'required|in:' . CustomerLookupService::BY_CERTIFICATE . ',' . CustomerLookupService::BY_NATIONAL_ID,
            'query' => 'required|string|min:4|max:300',
            'consent_code' => 'required|string|max:20',
            'purpose_code' => 'required|string|max:32',
            'lookup_reason' => 'nullable|string|max:255',
        ], [
            'query' => 'certificate reference or national ID',
            'consent_code' => 'history consent code',
            'purpose_code' => 'purpose',
            'lookup_reason' => 'stated purpose',
        ], '/institution/lookup');
        $result = $this->customers->lookup($user, [
            'by' => (string) $data['by'],
            'query' => (string) $data['query'],
            'consent_code' => (string) $data['consent_code'],
            'purpose_code' => (string) $data['purpose_code'],
            'lookup_reason' => $data['lookup_reason'] === null ? null : (string) $data['lookup_reason'],
        ]);

        return $this->view->render('institution/lookup/customer', $this->customers->form($user) + ['result' => $result], 'Customer lookup');
    }
}
