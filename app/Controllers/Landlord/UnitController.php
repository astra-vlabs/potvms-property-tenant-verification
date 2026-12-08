<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\PropertyService;
use App\Services\Dashboards\LandlordPropertyName;

/**
 * Units of multi-occupancy properties (flats, rooms, cottages; §5.3 [Blueprint decision]).
 */
final class UnitController
{
    public function __construct(
        private readonly PropertyService $properties,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /landlord/properties/{id}/units — unit list and add-unit form.
     */
    public function index(Request $request): Response
    {
        $data = $this->properties->units($request->user(), $request->param('id'));

        return $this->view->render(
            'landlord/properties/units',
            $data + ['unitOccupancyTypes' => PropertyService::UNIT_OCCUPANCY_TYPES],
            'Units · ' . LandlordPropertyName::display((string) $data['property']['stand_number']),
        );
    }

    /**
     * POST /landlord/properties/{id}/units — add a unit.
     */
    public function store(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'label' => 'required|string|min:1|max:40',
            'occupancy_type' => 'required|in:' . implode(',', PropertyService::UNIT_OCCUPANCY_TYPES),
        ], ['label' => 'unit label', 'occupancy_type' => 'unit occupancy'], '/landlord/properties/' . $id . '/units');
        $result = $this->properties->addUnit($request->user(), $id, $data);
        $this->session->flash('success', sprintf(
            'Unit %s added to %s at %s.',
            $result['label'],
            $result['stand_number'],
            format_date($result['created_at'], true),
        ));

        return Response::redirect('/landlord/properties/' . $id . '/units');
    }

    /**
     * POST /landlord/properties/{id}/units/{unit}/deactivate
     */
    public function deactivate(Request $request): Response
    {
        return $this->changeStatus($request, 'inactive');
    }

    /**
     * POST /landlord/properties/{id}/units/{unit}/reactivate
     */
    public function reactivate(Request $request): Response
    {
        return $this->changeStatus($request, 'active');
    }

    private function changeStatus(Request $request, string $status): Response
    {
        $id = $request->param('id');
        $result = $this->properties->setUnitStatus($request->user(), $id, $request->param('unit'), $status);
        $this->session->flash('success', sprintf(
            'Unit %s of %s is now %s (%s).',
            $result['label'],
            $result['stand_number'],
            $result['status'],
            format_date($result['changed_at'], true),
        ));

        return Response::redirect('/landlord/properties/' . $id . '/units');
    }
}
