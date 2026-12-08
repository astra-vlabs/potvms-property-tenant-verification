<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\ChainAutostart;
use App\Services\Dashboards\LandlordPortfolioService;
use App\Services\Dashboards\LandlordPropertyName;
use App\Services\PropertyChainService;
use App\Services\PropertyService;

/**
 * Landlord property registry screens (§5.3; FR3, FR4): list, register, view and edit the
 * properties the landlord's institution manages. Record-level checks live in PropertyService.
 */
final class PropertyController
{
    private const PER_PAGE = 20;

    private const LABELS = [
        'stand_number' => 'stand/cadastre number',
        'address' => 'street address',
        'city' => 'city/town',
        'locality' => 'suburb/locality',
        'ward' => 'ward',
        'property_type' => 'property type',
        'occupancy_type' => 'occupancy',
    ];

    public function __construct(
        private readonly PropertyService $properties,
        private readonly LandlordPortfolioService $portfolio,
        private readonly PropertyChainService $chain,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /landlord/properties — the institution's portfolio, filterable by endorsement status,
     * with each property's occupancy.
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), [
            'status' => 'nullable|in:' . implode(',', PropertyService::ENDORSEMENT_STATUSES),
            'q' => 'nullable|string|max:60',
            'page' => 'nullable|integer|min:1',
        ], ['q' => 'search'], '/landlord/properties');
        $page = (int) ($filters['page'] ?? 1);
        $result = $this->portfolio->portfolio($request->user(), $filters, $page, self::PER_PAGE);

        return $this->view->render('landlord/properties/index', $result + ['filters' => $filters], 'Properties');
    }

    /**
     * GET /landlord/properties/new — registration form.
     */
    public function create(Request $request): Response
    {
        return $this->view->render('landlord/properties/create', $this->formOptions(), 'Register a property');
    }

    /**
     * POST /landlord/properties — register a property (starts pending endorsement).
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), $this->rules(true), self::LABELS, '/landlord/properties/new');
        $result = $this->properties->register($request->user(), $data);
        $this->session->flash('success', sprintf(
            'Property %s registered at %s. It is pending council endorsement.',
            $result['stand_number'],
            format_date($result['created_at'], true),
        ));
        // Chain mode: the anchor follows at once, and the property page opens MetaMask with it (§20).
        $this->autostart->follow($request->user(), fn () => $this->chain->afterSave($request->user(), (string) $result['id']));

        return Response::redirect('/landlord/properties/' . $result['id']);
    }

    /**
     * GET /landlord/properties/{id} — detail with decrypted address, the state of every lettable
     * space, management history and the newest tenancies (and, with the chain layer on, where the
     * property stands on chain: PropertyChainService wraps LandlordPortfolioService::property).
     */
    public function show(Request $request): Response
    {
        $data = $this->chain->landlordPage($request->user(), $request->param('id'));

        return $this->view->render('landlord/properties/show', $data, LandlordPropertyName::display((string) $data['property']['stand_number']));
    }

    /**
     * GET /landlord/properties/{id}/edit — edit form.
     */
    public function edit(Request $request): Response
    {
        $data = $this->properties->editForm($request->user(), $request->param('id'));
        $title = 'Edit ' . LandlordPropertyName::display((string) $data['property']['stand_number']);

        return $this->view->render('landlord/properties/edit', $data + $this->formOptions(), $title);
    }

    /**
     * PUT /landlord/properties/{id} — save changes (a rejected property is resubmitted).
     */
    public function update(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), $this->rules(false), self::LABELS, '/landlord/properties/' . $id . '/edit');
        $result = $this->properties->update($request->user(), $id, $data);

        $message = match (true) {
            $result['resubmitted'] => 'Property %s updated and resubmitted for endorsement at %s.',
            $result['endorsement_reset'] => 'Property %s updated at %s. The address changed, so it is pending endorsement again.',
            $result['changed'] === [] => 'No changes were made to property %s (%s).',
            default => 'Property %s updated at %s.',
        };
        $message = sprintf($message, $result['stand_number'], format_date($result['updated_at'], true));
        if ($result['certificates_revoked'] > 0) {
            $message .= sprintf(' %d proof of residence certificate(s) for this property were revoked.', $result['certificates_revoked']);
        }
        $this->session->flash('success', $message);
        if ($result['changed'] !== []) {
            // Chain mode: the re-commit (or the first anchor) follows at once, signed on the property page (§20).
            $this->autostart->follow($request->user(), fn () => $this->chain->afterSave($request->user(), $id));
        }

        return Response::redirect('/landlord/properties/' . $id);
    }

    /**
     * @return array<string, string>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'nullable';

        return [
            'stand_number' => $required . '|string|min:2|max:60|regex:/^[\pL\pN][\pL\pN \/\-.,#()]*$/u',
            'address' => 'required|string|min:5|max:255',
            'city' => 'required|string|min:2|max:80',
            'locality' => 'nullable|string|max:120',
            'ward' => 'nullable|string|max:40',
            'property_type' => 'required|in:' . implode(',', PropertyService::PROPERTY_TYPES),
            'occupancy_type' => $required . '|in:' . implode(',', PropertyService::OCCUPANCY_TYPES),
        ];
    }

    /**
     * @return array{propertyTypes: list<string>, occupancyTypes: list<string>}
     */
    private function formOptions(): array
    {
        return ['propertyTypes' => PropertyService::PROPERTY_TYPES, 'occupancyTypes' => PropertyService::OCCUPANCY_TYPES];
    }
}
