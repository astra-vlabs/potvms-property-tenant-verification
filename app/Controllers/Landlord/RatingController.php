<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\RatingService;

/**
 * Landlord workspace: tenant conduct ratings given by the landlord's institution (§5.10).
 */
final class RatingController
{
    public function __construct(
        private readonly RatingService $ratings,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /landlord/ratings — ratings given by the institution and tenancies it can still rate.
     */
    public function index(Request $request): Response
    {
        $data = $this->ratings->landlordOverview($request->user());

        return $this->view->render('landlord/ratings/index', $data + [
            'criteria' => RatingService::CRITERIA,
            'scoreLabels' => RatingService::SCORE_LABELS,
        ], 'Tenant ratings');
    }

    /**
     * GET /landlord/ratings/tenancies/{id} — rating form for one eligible tenancy.
     */
    public function create(Request $request): Response
    {
        $tenancy = $this->ratings->tenancyForRating($request->user(), $request->param('id'));

        return $this->view->render('landlord/ratings/create', [
            'tenancy' => $tenancy,
            'criteria' => RatingService::CRITERIA,
            'scoreLabels' => RatingService::SCORE_LABELS,
            'commentMax' => RatingService::COMMENT_MAX,
        ], 'Rate a tenancy');
    }

    /**
     * POST /landlord/ratings/tenancies/{id} — record the rating.
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'rent_payment' => 'required|integer|between:1,5',
            'property_care' => 'required|integer|between:1,5',
            'lease_compliance' => 'required|integer|between:1,5',
            'comment' => 'nullable|string|max:' . RatingService::COMMENT_MAX,
        ], RatingService::CRITERIA);

        $rating = $this->ratings->create($request->user(), $request->param('id'), [
            'rent_payment' => (int) $data['rent_payment'],
            'property_care' => (int) $data['property_care'],
            'lease_compliance' => (int) $data['lease_compliance'],
        ], $data['comment'] === null ? null : (string) $data['comment']);

        $this->session->flash('success', 'Rating recorded for tenancy ' . $rating['tenancy_reference']
            . ($rating['comment_status'] === 'pending' ? '. Your comment is awaiting moderation.' : '.'));

        return Response::redirect('/landlord/ratings/' . $rating['id']);
    }

    /**
     * GET /landlord/ratings/{id} — one rating given by the institution, with the tenant's reply and dispute status.
     */
    public function show(Request $request): Response
    {
        $rating = $this->ratings->show($request->user(), $request->param('id'));

        return $this->view->render('landlord/ratings/show', [
            'rating' => $rating,
            'criteria' => RatingService::CRITERIA,
            'scoreLabels' => RatingService::SCORE_LABELS,
        ], 'Rating ' . $rating['tenancy_reference']);
    }
}
