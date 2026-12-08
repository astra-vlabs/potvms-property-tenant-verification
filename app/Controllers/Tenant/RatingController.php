<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\RatingService;

/**
 * Tenant workspace: every rating about the tenant, right of reply and disputes (§5.10).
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
     * GET /tenant/ratings — all ratings about the signed-in tenant.
     */
    public function index(Request $request): Response
    {
        $data = $this->ratings->tenantOverview($request->user());

        return $this->view->render('tenant/ratings/index', $data + [
            'criteria' => RatingService::CRITERIA,
            'scoreLabels' => RatingService::SCORE_LABELS,
        ], 'Ratings about you');
    }

    /**
     * GET /tenant/ratings/{id} — one rating, with the reply and dispute forms.
     */
    public function show(Request $request): Response
    {
        $rating = $this->ratings->show($request->user(), $request->param('id'));

        return $this->view->render('tenant/ratings/show', [
            'rating' => $rating,
            'criteria' => RatingService::CRITERIA,
            'scoreLabels' => RatingService::SCORE_LABELS,
            'replyMax' => RatingService::REPLY_MAX,
            'reasonMax' => RatingService::DISPUTE_REASON_MAX,
        ], 'Rating ' . $rating['tenancy_reference']);
    }

    /**
     * POST /tenant/ratings/{id}/reply — right of reply.
     */
    public function reply(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'reply' => 'required|string|max:' . RatingService::REPLY_MAX,
        ], ['reply' => 'your reply']);

        $result = $this->ratings->reply($request->user(), $request->param('id'), (string) $data['reply']);
        $this->session->flash('success', 'Your reply has been recorded on ' . format_date($result['replied_at'], true) . '.');

        return Response::redirect('/tenant/ratings/' . $result['id']);
    }

    /**
     * POST /tenant/ratings/{id}/dispute — dispute the rating with a reason.
     */
    public function dispute(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:10|max:' . RatingService::DISPUTE_REASON_MAX,
        ], ['reason' => 'reason for the dispute']);

        $result = $this->ratings->dispute($request->user(), $request->param('id'), (string) $data['reason']);
        $this->session->flash('success', 'The rating is now marked as disputed until an administrator resolves it.');

        return Response::redirect('/tenant/ratings/' . $result['id']);
    }
}
