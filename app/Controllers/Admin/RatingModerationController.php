<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\RatingService;

/**
 * Platform admin: comment moderation and dispute resolution for tenant ratings (§5.10, §12.3).
 */
final class RatingModerationController
{
    public function __construct(
        private readonly RatingService $ratings,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /admin/ratings — moderation queue, dispute queue and recent decisions.
     */
    public function index(Request $request): Response
    {
        $data = $this->ratings->moderationQueue($request->user());

        return $this->view->render('admin/ratings/index', $data, 'Rating moderation');
    }

    /**
     * GET /admin/ratings/{id} — one rating with the moderation and dispute forms.
     */
    public function show(Request $request): Response
    {
        $rating = $this->ratings->show($request->user(), $request->param('id'));

        return $this->view->render('admin/ratings/show', [
            'rating' => $rating,
            'criteria' => RatingService::CRITERIA,
            'scoreLabels' => RatingService::SCORE_LABELS,
            'noteMax' => RatingService::RESOLUTION_NOTE_MAX,
        ], 'Rating ' . $rating['tenancy_reference']);
    }

    /**
     * POST /admin/ratings/{id}/moderate — approve or remove a pending comment.
     */
    public function moderate(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'decision' => 'required|in:' . implode(',', array_keys(RatingService::MODERATION_DECISIONS)),
        ]);

        $result = $this->ratings->moderateComment($request->user(), $request->param('id'), (string) $data['decision']);
        $this->session->flash('success', 'Comment ' . $result['comment_status'] . ' on ' . format_date($result['moderated_at'], true) . '.');

        return Response::redirect('/admin/ratings/' . $result['id']);
    }

    /**
     * POST /admin/ratings/{id}/resolve — close a dispute as upheld, amended or removed.
     */
    public function resolve(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'outcome' => 'required|in:' . implode(',', RatingService::DISPUTE_OUTCOMES),
            'note' => 'required|string|min:5|max:' . RatingService::RESOLUTION_NOTE_MAX,
        ], ['note' => 'resolution note']);

        $result = $this->ratings->resolveDispute(
            $request->user(),
            $request->param('id'),
            (string) $data['outcome'],
            (string) $data['note'],
        );
        $this->session->flash(
            'success',
            'Dispute resolved as ' . $result['dispute_status'] . ' on ' . format_date($result['resolved_at'], true) . '.',
        );

        return Response::redirect('/admin/ratings/' . $result['id']);
    }
}
