<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\RatingRepository;
use App\Services\Guards\RatingGuard;

/**
 * Tenant conduct ratings (§5.10). Owned by the Ratings & Documents module.
 *
 * Fairness controls against a malicious bad rating (§12.3):
 * - only the landlord institution that was party to a tenancy the tenant really confirmed
 *   (confirmed_at set; status active, ended or terminated) can rate it, once;
 * - scores are structured (1–5 on three criteria); the optional comment is short (≤ 280),
 *   may not carry links or contact details, and stays 'pending' until an admin moderates it;
 * - the tenant sees every rating about them, can reply once and can dispute once;
 * - disputed ratings are flagged (and kept out of averages) until an admin resolves them;
 * - ratings past `rating_retention_months` drop out of lookup summaries.
 *
 * [Blueprint decision] Structured scores are immutable after creation — nobody (landlord or
 * admin) can edit them. The only ways a rating's effect changes are the dispute outcomes:
 * 'upheld' (rating stands as is), 'amended' (the landlord-agreed correction is to withdraw the
 * comment: the comment is removed, scores stay) and 'removed' (the whole rating is excluded
 * from summaries and its comment removed; the row is kept for history).
 *
 * [Blueprint decision] Who sees comment text: the rated tenant, platform admins and the rating
 * institution (which wrote it). Other landlords never see comments at all: the tenant-lookup
 * summary (summaryForTenant) is structured scores only. Moderation therefore gates any wider
 * display, and the tenant is shown each comment's moderation status.
 *
 * [Blueprint decision] The tenant's right of reply is not pre-moderated (it is shown only to
 * the rating institution and admins, never in summaries) and, like a dispute, can be made once:
 * history is never overwritten. A resolved dispute is final and cannot be reopened.
 */
final class RatingService
{
    /** Rating criteria (§5.10) → display label. */
    public const CRITERIA = [
        'rent_payment' => 'Rent payment',
        'property_care' => 'Property care',
        'lease_compliance' => 'Compliance with lease terms',
    ];

    public const SCORE_LABELS = [1 => 'Very poor', 2 => 'Poor', 3 => 'Satisfactory', 4 => 'Good', 5 => 'Excellent'];

    public const COMMENT_MAX = 280;
    public const REPLY_MAX = 500;
    public const DISPUTE_REASON_MAX = 500;
    public const RESOLUTION_NOTE_MAX = 500;

    /** Admin moderation decision → resulting comment_status. */
    public const MODERATION_DECISIONS = ['approve' => 'approved', 'remove' => 'removed'];

    public const DISPUTE_OUTCOMES = ['upheld', 'amended', 'removed'];

    private const INELIGIBLE = [
        'not_confirmed' => 'Only a tenancy the tenant has confirmed can be rated.',
        'status' => 'This tenancy cannot be rated in its current status. Ratings are for active, ended or terminated tenancies.',
        'already_rated' => 'Your institution has already rated this tenancy. A rating cannot be changed; the tenant may reply or dispute it.',
    ];

    public function __construct(
        private readonly RatingRepository $ratings,
        private readonly Settings $settings,
        private readonly RatingGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
    ) {
    }

    /**
     * CONTRACT (called by the landlord tenant-lookup in the Tenancy module): structured
     * summary only — counts and average scores, never comments or other landlords' names.
     * Excludes removed ratings and ratings older than `rating_retention_months`; disputed
     * ratings are counted but excluded from the averages until resolved.
     *
     * @return array{count: int, disputed: int, avg_rent_payment: float|null, avg_property_care: float|null, avg_lease_compliance: float|null}
     */
    public function summaryForTenant(string $tenantProfileId): array
    {
        return $this->ratings->summaryForTenant($tenantProfileId, $this->settings->int('rating_retention_months'));
    }

    /**
     * Landlord workspace: the ratings the user's institution has given, and the confirmed
     * tenancies it may still rate. Audited as rating.list.
     *
     * `averages` summarises the scores the institution has given that still count (the same
     * ratings a tenant-lookup summary counts, disputed ones left out until resolved).
     *
     * @return array{ratings: list<array<string, mixed>>, rateable: list<array<string, mixed>>,
     *     averages: array{count: int, rent_payment: float|null, property_care: float|null, lease_compliance: float|null},
     *     retention_months: int, as_at: string}
     */
    public function landlordOverview(AuthUser $user): array
    {
        $this->guard->authorize($user, 'list_given', []);
        $months = $this->retentionMonths();

        return $this->db->transaction(function () use ($user, $months): array {
            $institutionId = (string) $user->institutionId;
            $ratings = $this->visible($user, $this->ratings->givenByInstitution($institutionId, $months), true);
            $rateable = [];
            foreach ($this->ratings->rateableTenancies($institutionId) as $tenancy) {
                if ($this->guard->can($user, 'create', $tenancy)) {
                    $rateable[] = $this->presentTenancy($tenancy);
                }
            }
            $this->audit->record('rating.list', 'institution', $institutionId, context: [
                'scope' => 'landlord',
                'ratings' => count($ratings),
                'rateable' => count($rateable),
            ]);

            return [
                'ratings' => $ratings,
                'rateable' => $rateable,
                'averages' => self::averages($ratings),
                'retention_months' => $months,
                'as_at' => $this->db->now(),
            ];
        });
    }

    /**
     * The tenancy a landlord is about to rate (for the rating form), after checking that the
     * institution may rate it and that it is eligible. Audited as rating.tenancy_lookup.
     *
     * @return array<string, mixed>
     * @throws HttpException 404 unknown tenancy, 403 another institution's tenancy
     * @throws ValidationException when the tenancy is not eligible for a rating
     */
    public function tenancyForRating(AuthUser $user, string $tenancyId): array
    {
        $tenancy = $this->ratings->findTenancy($tenancyId) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'create', $tenancy);
        $problem = $this->ineligibility($tenancy);
        if ($problem === null && $this->ratings->existsForTenancy($tenancyId, (string) $user->institutionId)) {
            $problem = 'already_rated';
        }
        if ($problem !== null) {
            throw ValidationException::withMessage('tenancy', self::INELIGIBLE[$problem]);
        }

        return $this->db->transaction(function () use ($tenancy): array {
            $this->audit->record('rating.tenancy_lookup', 'tenancy', (string) $tenancy['id']);

            return $this->presentTenancy($tenancy);
        });
    }

    /**
     * Rate a tenancy (§5.10): three structured scores and an optional short comment that is
     * held for moderation. Ineligible attempts are audited as rating.create / failed.
     *
     * @param array{rent_payment: int, property_care: int, lease_compliance: int} $scores
     * @return array{id: string, tenancy_reference: string, comment_status: string, created_at: string}
     * @throws HttpException 404 unknown tenancy, 403 another institution's tenancy
     * @throws ValidationException invalid scores/comment or an ineligible tenancy
     */
    public function create(AuthUser $user, string $tenancyId, array $scores, ?string $comment): array
    {
        $tenancy = $this->ratings->findTenancy($tenancyId) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'create', $tenancy);
        foreach (array_keys(self::CRITERIA) as $criterion) {
            $score = $scores[$criterion] ?? null;
            if (!is_int($score) || $score < 1 || $score > 5) {
                throw ValidationException::withMessage($criterion, self::CRITERIA[$criterion] . ' must be a score from 1 to 5.');
            }
        }
        $comment = $this->cleanText($comment);
        $this->assertCommentAcceptable($comment);

        try {
            $result = $this->db->transaction(function () use ($user, $tenancyId, $scores, $comment): array {
                $locked = $this->ratings->findTenancyForUpdate($tenancyId) ?? throw HttpException::notFound();
                $this->guard->authorize($user, 'create', $locked);
                $problem = $this->ineligibility($locked);
                if ($problem === null && $this->ratings->existsForTenancy($tenancyId, (string) $user->institutionId)) {
                    $problem = 'already_rated';
                }
                if ($problem !== null) {
                    // Committed on purpose: repeated attempts to rate ineligible tenancies are a signal (§12.3).
                    $this->audit->record('rating.create', 'tenancy', $tenancyId, Audit::OUTCOME_FAILED, context: ['reason' => $problem]);

                    return ['problem' => $problem];
                }

                $id = Uuid::v4();
                $commentStatus = $comment === null ? 'none' : 'pending';
                $this->ratings->insert([
                    'id' => $id,
                    'tenancy_id' => $tenancyId,
                    'landlord_institution_id' => (string) $user->institutionId,
                    'tenant_profile_id' => (string) $locked['tenant_profile_id'],
                    'rated_by' => $user->id,
                    'rent_payment' => $scores['rent_payment'],
                    'property_care' => $scores['property_care'],
                    'lease_compliance' => $scores['lease_compliance'],
                    'comment' => $comment,
                    'comment_status' => $commentStatus,
                ]);
                $this->audit->record('rating.create', 'rating', $id, context: [
                    'tenancy_id' => $tenancyId,
                    'tenant_profile_id' => (string) $locked['tenant_profile_id'],
                    'comment_status' => $commentStatus,
                ]);

                return [
                    'problem' => null,
                    'id' => $id,
                    'tenancy_reference' => (string) $locked['reference'],
                    'comment_status' => $commentStatus,
                    'created_at' => $this->db->now(),
                ];
            });
        } catch (\PDOException $e) {
            // uq_ratings_tenancy_landlord: a concurrent request rated the same tenancy first.
            if ((string) $e->getCode() === '23000') {
                throw ValidationException::withMessage('tenancy', self::INELIGIBLE['already_rated']);
            }
            throw $e;
        }

        if ($result['problem'] !== null) {
            throw ValidationException::withMessage('tenancy', self::INELIGIBLE[$result['problem']]);
        }
        unset($result['problem']);

        return $result;
    }

    /**
     * One rating, for the rating institution, the rated tenant or an admin. Audited as rating.view.
     *
     * @return array<string, mixed>
     * @throws HttpException 404 unknown rating, 403 anyone else
     */
    public function show(AuthUser $user, string $ratingId): array
    {
        $row = $this->ratings->findDetailed($ratingId, $this->retentionMonths()) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'view', $row);

        return $this->db->transaction(function () use ($user, $row): array {
            $this->audit->record('rating.view', 'rating', (string) $row['id'], context: [
                'comment_status' => (string) $row['comment_status'],
                'dispute_status' => (string) $row['dispute_status'],
            ]);

            return $this->present($row, !$user->isTenant());
        });
    }

    /**
     * Tenant workspace: every rating about the signed-in tenant. Audited as rating.list.
     *
     * @return array{ratings: list<array<string, mixed>>, averages: array<string, int|float|null>, retention_months: int, as_at: string}
     */
    public function tenantOverview(AuthUser $user): array
    {
        $this->guard->authorize($user, 'list_own', []);
        $months = $this->retentionMonths();

        return $this->db->transaction(function () use ($user, $months): array {
            $ratings = $this->visible($user, $this->ratings->aboutTenantUser($user->id, $months), false);
            $this->audit->record('rating.list', 'user', $user->id, context: ['scope' => 'tenant', 'ratings' => count($ratings)]);

            return ['ratings' => $ratings, 'averages' => self::averages($ratings), 'retention_months' => $months, 'as_at' => $this->db->now()];
        });
    }

    /**
     * Average score per criterion over the presented ratings that count in lookup summaries:
     * within retention, not removed, and not disputed (a disputed rating is left out of averages
     * until it is resolved, as in summaryForTenant). Null where no rating counts.
     *
     * @param list<array<string, mixed>> $ratings  rows shaped by present()
     * @return array{count: int, rent_payment: float|null, property_care: float|null, lease_compliance: float|null}
     */
    public static function averages(array $ratings): array
    {
        $counted = array_values(array_filter(
            $ratings,
            static fn (array $r): bool => !empty($r['in_summary']) && ($r['dispute_status'] ?? null) !== 'disputed',
        ));
        $out = ['count' => count($counted)];
        foreach (array_keys(self::CRITERIA) as $criterion) {
            $out[$criterion] = $counted === []
                ? null
                : round(array_sum(array_map(static fn (array $r): int => (int) $r[$criterion], $counted)) / count($counted), 1);
        }

        return $out;
    }

    /**
     * The rated tenant's right of reply (once, ≤ 500 characters). Audited as rating.reply.
     *
     * @return array{id: string, replied_at: string}
     */
    public function reply(AuthUser $user, string $ratingId, string $reply): array
    {
        $reply = $this->cleanText($reply);
        if ($reply === null || mb_strlen($reply) > self::REPLY_MAX) {
            throw ValidationException::withMessage('reply', 'Your reply must be between 1 and ' . self::REPLY_MAX . ' characters.');
        }

        return $this->db->transaction(function () use ($user, $ratingId, $reply): array {
            $row = $this->ratings->findForUpdate($ratingId) ?? throw HttpException::notFound();
            $this->guard->authorize($user, 'reply', $row);
            if ($row['tenant_reply'] !== null || $this->ratings->saveReply($ratingId, $reply) === 0) {
                throw ValidationException::withMessage('reply', 'You have already replied to this rating. A reply cannot be changed.');
            }
            $this->audit->record('rating.reply', 'rating', $ratingId, context: ['length' => mb_strlen($reply)]);

            return ['id' => $ratingId, 'replied_at' => $this->db->now()];
        });
    }

    /**
     * The rated tenant disputes a rating with a reason; it is flagged 'disputed' (and kept out
     * of summary averages) until an admin resolves it. Once only. Audited as rating.dispute.
     *
     * @return array{id: string, disputed_at: string}
     */
    public function dispute(AuthUser $user, string $ratingId, string $reason): array
    {
        $reason = $this->cleanText($reason);
        if ($reason === null || mb_strlen($reason) < 10 || mb_strlen($reason) > self::DISPUTE_REASON_MAX) {
            throw ValidationException::withMessage('reason', 'Give a reason of 10 to ' . self::DISPUTE_REASON_MAX . ' characters.');
        }

        return $this->db->transaction(function () use ($user, $ratingId, $reason): array {
            $row = $this->ratings->findForUpdate($ratingId) ?? throw HttpException::notFound();
            $this->guard->authorize($user, 'dispute', $row);
            if ($row['dispute_status'] !== 'none' || $this->ratings->markDisputed($ratingId, $reason) === 0) {
                $message = $row['dispute_status'] === 'disputed'
                    ? 'This rating is already disputed and awaiting a decision.'
                    : 'This rating\'s dispute has already been resolved; the decision is final.';
                throw ValidationException::withMessage('reason', $message);
            }
            $this->audit->record('rating.dispute', 'rating', $ratingId, context: ['from' => 'none', 'to' => 'disputed']);

            return ['id' => $ratingId, 'disputed_at' => $this->db->now()];
        });
    }

    /**
     * Admin queues: comments awaiting moderation, open disputes and recent decisions.
     * Audited as rating.list.
     *
     * @return array{pending: list<array<string, mixed>>, disputes: list<array<string, mixed>>, recent: list<array<string, mixed>>, as_at: string}
     */
    public function moderationQueue(AuthUser $user): array
    {
        $this->guard->authorize($user, 'list_queue', []);
        $months = $this->retentionMonths();

        return $this->db->transaction(function () use ($user, $months): array {
            $pending = $this->visible($user, $this->ratings->pendingComments($months), true);
            $disputes = $this->visible($user, $this->ratings->openDisputes($months), true);
            $recent = $this->visible($user, $this->ratings->recentlyDecided($months, 10), true);
            $this->audit->record('rating.list', null, null, context: [
                'scope' => 'moderation',
                'pending' => count($pending),
                'disputes' => count($disputes),
            ]);

            return ['pending' => $pending, 'disputes' => $disputes, 'recent' => $recent, 'as_at' => $this->db->now()];
        });
    }

    /**
     * Approve or remove a pending comment. Audited as rating.moderate.
     *
     * @param string $decision 'approve' or 'remove'
     * @return array{id: string, comment_status: string, moderated_at: string}
     */
    public function moderateComment(AuthUser $user, string $ratingId, string $decision): array
    {
        $status = self::MODERATION_DECISIONS[$decision] ?? throw ValidationException::withMessage('decision', 'Choose approve or remove.');

        return $this->db->transaction(function () use ($user, $ratingId, $status, $decision): array {
            $row = $this->ratings->findForUpdate($ratingId) ?? throw HttpException::notFound();
            $this->guard->authorize($user, 'moderate', $row);
            if ($row['comment_status'] !== 'pending' || $this->ratings->moderateComment($ratingId, $status, $user->id) === 0) {
                throw ValidationException::withMessage('decision', 'This comment is not awaiting moderation.');
            }
            $this->audit->record('rating.moderate', 'rating', $ratingId, context: [
                'decision' => $decision,
                'from' => 'pending',
                'to' => $status,
            ]);

            return ['id' => $ratingId, 'comment_status' => $status, 'moderated_at' => $this->db->now()];
        });
    }

    /**
     * Resolve an open dispute: upheld, amended (comment withdrawn) or removed (rating excluded
     * from summaries, comment removed), with a note. Audited as rating.dispute_resolved.
     *
     * @return array{id: string, dispute_status: string, resolved_at: string}
     */
    public function resolveDispute(AuthUser $user, string $ratingId, string $outcome, string $note): array
    {
        if (!in_array($outcome, self::DISPUTE_OUTCOMES, true)) {
            throw ValidationException::withMessage('outcome', 'Choose upheld, amended or removed.');
        }
        $note = $this->cleanText($note);
        if ($note === null || mb_strlen($note) > self::RESOLUTION_NOTE_MAX) {
            throw ValidationException::withMessage('note', 'A resolution note of up to ' . self::RESOLUTION_NOTE_MAX . ' characters is required.');
        }

        return $this->db->transaction(function () use ($user, $ratingId, $outcome, $note): array {
            $row = $this->ratings->findForUpdate($ratingId) ?? throw HttpException::notFound();
            $this->guard->authorize($user, 'resolve_dispute', $row);
            if ($row['dispute_status'] !== 'disputed') {
                throw ValidationException::withMessage('outcome', 'This rating has no open dispute.');
            }
            $hasComment = in_array($row['comment_status'], ['pending', 'approved'], true);
            if ($outcome === 'amended' && !$hasComment) {
                throw ValidationException::withMessage(
                    'outcome',
                    'Nothing to amend: this rating has no comment left and its scores cannot be edited. Choose upheld or removed.',
                );
            }
            $removeComment = $outcome !== 'upheld' && $hasComment;
            if ($this->ratings->resolveDispute($ratingId, $outcome, $note, $user->id, $removeComment) === 0) {
                throw ValidationException::withMessage('outcome', 'This rating has no open dispute.');
            }
            $this->audit->record('rating.dispute_resolved', 'rating', $ratingId, context: [
                'outcome' => $outcome,
                'comment_removed' => $removeComment,
            ]);

            return ['id' => $ratingId, 'dispute_status' => $outcome, 'resolved_at' => $this->db->now()];
        });
    }

    private function retentionMonths(): int
    {
        return $this->settings->int('rating_retention_months');
    }

    /**
     * Why a tenancy cannot be rated, or null when it can (the one-per-institution rule is checked separately).
     *
     * @param array<string, mixed> $tenancy
     */
    private function ineligibility(array $tenancy): ?string
    {
        if ($tenancy['confirmed_at'] === null || $tenancy['tenant_profile_id'] === null) {
            return 'not_confirmed';
        }
        if (!in_array($tenancy['status'], RatingRepository::RATEABLE_TENANCY_STATUSES, true)) {
            return 'status';
        }

        return null;
    }

    /**
     * [Blueprint decision] "No free-text defamatory content": comments are short and factual,
     * so links, email addresses and phone numbers are rejected outright.
     */
    private function assertCommentAcceptable(?string $comment): void
    {
        if ($comment === null) {
            return;
        }
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            throw ValidationException::withMessage('comment', 'The comment must not exceed ' . self::COMMENT_MAX . ' characters.');
        }
        $hasLink = preg_match('~(https?://|www\.|[^\s@]+@[^\s@]+\.[a-z]{2,})~iu', $comment) === 1;
        $hasPhone = false;
        if (preg_match_all('~\+?\d[\d\s\-]{7,}\d~u', $comment, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                // At least nine digits: a phone number, not a date range such as "2024 - 2025".
                $hasPhone = $hasPhone || strlen((string) preg_replace('/\D/', '', $candidate)) >= 9;
            }
        }
        if ($hasLink || $hasPhone) {
            throw ValidationException::withMessage('comment', 'Comments may not contain links, email addresses or phone numbers.');
        }
    }

    /**
     * Strip control characters and collapse whitespace; empty → null.
     */
    private function cleanText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = trim((string) preg_replace('/\p{C}+/u', '', $text));

        return $text === '' ? null : $text;
    }

    /**
     * Keep only rows the guard lets this user view, shaped for display.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function visible(AuthUser $user, array $rows, bool $withTenantName): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($this->guard->can($user, 'view', $row)) {
                $out[] = $this->present($row, $withTenantName);
            }
        }

        return $out;
    }

    /**
     * Shape a rating row for a view: decrypt the tenant's name only when needed, add the
     * average and whether the rating currently counts in lookup summaries.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row, bool $withTenantName): array
    {
        $encrypted = $row['full_name_encrypted'] ?? null;
        unset($row['full_name_encrypted']);
        $row['tenant_name'] = $withTenantName && is_string($encrypted) ? $this->crypto->decrypt($encrypted) : null;
        $row['outside_retention'] = (bool) $row['outside_retention'];
        $row['average'] = round(((int) $row['rent_payment'] + (int) $row['property_care'] + (int) $row['lease_compliance']) / 3, 1);
        $row['in_summary'] = !$row['outside_retention'] && $row['dispute_status'] !== 'removed';

        return $row;
    }

    /**
     * @param array<string, mixed> $tenancy
     * @return array<string, mixed>
     */
    private function presentTenancy(array $tenancy): array
    {
        $encrypted = $tenancy['full_name_encrypted'] ?? null;
        unset($tenancy['full_name_encrypted']);
        $tenancy['tenant_name'] = is_string($encrypted) ? $this->crypto->decrypt($encrypted) : null;

        return $tenancy;
    }
}
