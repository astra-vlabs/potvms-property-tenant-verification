<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Reference;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\AuditLogRepository;
use App\Repositories\InvestigativeAccessRepository;
use App\Repositories\InvestigativeCaseRepository;
use App\Repositories\InvestigativeSubjectDataRepository;
use App\Services\Chain\Zrp\ZrpChainRefusedException;
use App\Services\Chain\Zrp\ZrpChainService;
use App\Services\Guards\InvestigativeAccessGuard;
use DateTimeImmutable;

/**
 * ZRP investigative access: request, supervisor decision, grants, revocation, subject and
 * extension approvals, and expiry (§5.9, §6.4, §12.3; FR13–FR16).
 *
 * Rules enforced here (not only in the forms):
 * - Only officers submit; the submission is audited (`zrp.request.submit`, with a keyed
 *   digest of the normalised docket as query_digest) in the same transaction that stores it,
 *   so a record exists before and whatever the decision (FR16).
 * - Docket reference, lawful purpose (min. 30 characters), authorisation basis, subject
 *   labels and every reason/note are stored encrypted; the docket and subject identifiers
 *   also get keyed lookup hashes.
 * - Scope is one to three of identity_summary, current_residence, tenancy_history.
 * - Expiry of a request, an approval and an extension is at most `zrp_max_access_days`
 *   (default 30) days from the moment it is submitted or decided.
 * - A supervisor of the same institution decides: approve the full scope, approve a
 *   narrower scope and/or a shorter expiry, or deny with a reason. Nobody decides or revokes
 *   a request they submitted (guard + CHECK constraints).
 *
 * [Blueprint decision] The audit `purpose` of investigative events is the fixed code
 * `zrp_investigation`; the officer's lawful purpose text is never copied into the audit log
 * because it is stored encrypted and may name people.
 * [Blueprint decision] Only institutions with the `investigative` access level can use the
 * module (see InvestigativeAccessGuard).
 * [Blueprint decision] Every audit entry of the module uses the request as its subject
 * (subject_type `investigative_access_request`) so one query returns the whole case trail;
 * the investigative subject, extension, flag or note id travels in the context.
 * [Blueprint decision] Revocation and expiry schedule the tenant notices of the grant in the
 * same transaction (InvestigativeNoticeService, §5.9 tenant notification policy).
 *
 * With the blockchain layer on (docs/CHAIN-ZRP.md; ZrpChainService), the same rules run first and then:
 * a submitted request is also offered for the officer's signature on chain (the request row is stored
 * whatever the chain says); a decision and an approved extension are prepared for the supervisor's
 * signature and change the request only when the chain has confirmed them (applyChainDecision,
 * applyChainExtension, called by the chain effects); a revocation takes effect here at once and is also
 * offered for signing on chain. A grant never runs longer than the contract's 30 days.
 */
final class InvestigativeAccessService
{
    public const SCOPES = ['identity_summary', 'current_residence', 'tenancy_history'];
    public const SUBJECT_TYPES = ['national_id', 'passport'];
    public const FORM_SUBJECT_ROWS = 3;
    public const AUDIT_SUBJECT = 'investigative_access_request';
    public const AUDIT_PURPOSE = 'zrp_investigation';
    public const MIN_PURPOSE_LENGTH = 30;
    public const MIN_REASON_LENGTH = 10;
    public const EXPIRING_SOON_HOURS = 72;
    public const PER_PAGE = 20;
    public const DATETIME_INPUT = 'Y-m-d\TH:i';

    /** Why an added subject cannot be approved while the blockchain layer is on (CHAIN-ARCHITECTURE.md §18). */
    public const CHAIN_SUBJECT_APPROVAL_REFUSED = 'With the blockchain layer on, a grant covers only the people recorded on'
        . ' chain with its request, so an added subject cannot be approved. Deny it; the officer can submit a new request.';

    private const ACTION_LABELS = [
        'zrp.request.submit' => 'Request submitted',
        'zrp.request.view' => 'Request details viewed',
        'zrp.request.decide' => 'Decision recorded',
        'zrp.request.revoke' => 'Access revoked',
        'zrp.request.expire' => 'Access expired',
        'zrp.access.view' => 'Subject data viewed',
        'zrp.subject.request' => 'Subject addition requested',
        'zrp.subject.decide' => 'Subject addition decided',
        'zrp.extension.request' => 'Extension requested',
        'zrp.extension.decide' => 'Extension decided',
        'zrp.note.add' => 'Case note added',
        'zrp.flag.raise' => 'Flag raised',
        'zrp.flag.resolve' => 'Flag resolved',
        'zrp.case.close' => 'Case closed',
        'zrp.notice.schedule' => 'Tenant notice scheduled',
        'zrp.notice.defer' => 'Tenant notice deferred',
        'zrp.notice.sent' => 'Tenant notified',
        'zrp.chain.prepare' => 'Prepared for signing on chain',
        'zrp.chain.refused' => 'Chain step refused',
        'zrp.access.denied_by_chain' => 'Data withheld: the chain did not confirm the grant',
    ];

    public function __construct(
        private readonly InvestigativeAccessRepository $requests,
        private readonly InvestigativeCaseRepository $cases,
        private readonly InvestigativeSubjectDataRepository $subjectData,
        private readonly AuditLogRepository $auditLogs,
        private readonly InvestigativeAccessGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly Settings $settings,
        private readonly InvestigativeNoticeService $notices,
        private readonly ZrpChainService $chain,
    ) {
    }

    // ------------------------------------------------------------------ officer: request

    /**
     * Limits and defaults for the new-request form.
     *
     * @return array{max_days: int, min_expiry: string, max_expiry: string, default_expiry: string, scopes: list<string>, subject_rows: int}
     */
    public function formDefaults(AuthUser $officer): array
    {
        $this->guard->authorize($officer, 'create', []);
        $now = new DateTimeImmutable();
        $max = $this->maxAccessDays();

        return [
            'max_days' => $max,
            'min_expiry' => $now->modify('+1 hour')->format(self::DATETIME_INPUT),
            'max_expiry' => $this->latestExpiry($now)->format(self::DATETIME_INPUT),
            'default_expiry' => $now->modify('+' . min(14, $max) . ' days')->format(self::DATETIME_INPUT),
            'scopes' => self::SCOPES,
            'subject_rows' => self::FORM_SUBJECT_ROWS,
        ];
    }

    /**
     * Submit a new investigative access request (FR13, FR16). Business-rule rejections are
     * audited as a failed submission before the errors go back to the officer.
     *
     * With the blockchain layer on, the stored request is also offered for the officer's signature on chain in
     * the same transaction ('chain': ZrpChainService::attachRequest); a refusal there never undoes the request.
     *
     * @param array<string, mixed> $input validated form fields (see RequestController::store)
     * @param list<array<string, mixed>>|null $resolvedSubjects subjects already resolved (resolveSubject() shape plus
     *     label) by the person lookup (ZrpLookupService, new-upgrade/LOOKUPS-PLAN.md); null reads them from $input
     * @return array{id: string, reference: string, submitted_at: string,
     *     chain: array{prepared: bool, anchor_id: string|null, reason: string|null, message: string|null}}
     */
    public function submit(AuthUser $officer, array $input, ?array $resolvedSubjects = null, string $errorRedirect = '/zrp/requests/new'): array
    {
        $this->guard->authorize($officer, 'create', []);
        $now = new DateTimeImmutable();

        $docket = self::cleanText((string) ($input['docket_reference'] ?? ''), true);
        $normalisedDocket = Hasher::normalise($docket, Hasher::KIND_DOCKET);
        $digest = $this->hasher->digest(['docket' => $normalisedDocket]);
        $purpose = trim((string) ($input['lawful_purpose'] ?? ''));
        $basis = trim((string) ($input['authorisation_basis'] ?? ''));

        $errors = [];
        if (strlen($normalisedDocket) < 3 || preg_match('/^[A-Z0-9]+$/', $normalisedDocket) !== 1) {
            $errors['docket_reference'][] = 'Docket reference must contain at least 3 letters or digits (e.g. CR 123/09/2026).';
        }
        if (mb_strlen($purpose) < self::MIN_PURPOSE_LENGTH) {
            $errors['lawful_purpose'][] = 'Lawful purpose must be at least ' . self::MIN_PURPOSE_LENGTH . ' characters.';
        }
        if ($basis === '') {
            $errors['authorisation_basis'][] = 'Authorisation basis is required.';
        }
        $scope = self::scopeFrom($input, 'scope_');
        if ($scope === []) {
            $errors['scope'][] = 'Choose at least one scope: identity summary, current residence or tenancy history.';
        }
        $expiry = self::parseDateTime($input['requested_expires_at'] ?? null);
        $expiryError = $this->expiryError($expiry, $now, 'Requested expiry');
        if ($expiryError !== null) {
            $errors['requested_expires_at'][] = $expiryError;
        }
        $subjects = $resolvedSubjects ?? $this->subjectsFrom($input, $errors);

        if ($errors !== []) {
            $this->db->transaction(fn () => $this->audit->record(
                'zrp.request.submit',
                outcome: Audit::OUTCOME_FAILED,
                purpose: self::AUDIT_PURPOSE,
                queryDigest: $digest,
                context: ['reason' => 'rule_violation', 'fields' => array_keys($errors)],
            ));
            throw new ValidationException($errors, $errorRedirect);
        }
        /** @var DateTimeImmutable $expiry */

        return $this->db->transaction(function () use ($officer, $docket, $digest, $purpose, $basis, $scope, $expiry, $subjects, $now): array {
            $id = Uuid::v4();
            $reference = $this->newReference();
            $this->requests->insertRequest([
                'id' => $id,
                'reference' => $reference,
                'officer_user_id' => $officer->id,
                'institution_id' => $officer->institutionId,
                'docket_reference_encrypted' => $this->crypto->encrypt($docket),
                'docket_reference_hash' => $this->hasher->lookup($docket, Hasher::KIND_DOCKET),
                'lawful_purpose_encrypted' => $this->crypto->encrypt($purpose),
                'authorisation_basis_encrypted' => $this->crypto->encrypt($basis),
                'requested_scope' => implode(',', $scope),
                'requested_expires_at' => $expiry->format('Y-m-d H:i:s'),
                'status' => 'pending',
            ]);
            foreach ($subjects as $subject) {
                $this->insertSubject($id, $officer->id, $subject);
            }
            $this->audit->record(
                'zrp.request.submit',
                self::AUDIT_SUBJECT,
                $id,
                purpose: self::AUDIT_PURPOSE,
                queryDigest: $digest,
                context: [
                    'reference' => $reference,
                    'requested_scope' => implode(',', $scope),
                    'subject_count' => count($subjects),
                    'requested_expires_at' => $expiry->format('Y-m-d H:i:s'),
                ],
            );

            return [
                'id' => $id,
                'reference' => $reference,
                'submitted_at' => $now->format('Y-m-d H:i:s'),
                'chain' => $this->chain->attachRequest($officer, $id),
            ];
        });
    }

    /**
     * The officer's own requests, filtered by status and paginated (audited as a lookup), with the
     * officer's own count per display status for the filter chips.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, status: string|null, statuses: list<string>,
     *     counts: array<string, int>}
     */
    public function listOwn(AuthUser $officer, ?string $status, int $page): array
    {
        $this->guard->authorize($officer, 'list-own', []);
        $status = in_array($status, InvestigativeAccessRepository::DISPLAY_STATUSES, true) ? $status : null;
        $page = max(1, $page);

        return $this->db->transaction(function () use ($officer, $status, $page): array {
            $total = $this->requests->countForOfficer($officer->id, $status);
            $rows = $this->requests->forOfficer($officer->id, $status, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $this->audit->record('zrp.request.list', context: ['status' => $status, 'page' => $page, 'returned' => count($rows)]);

            return [
                'rows' => array_map($this->presentListRow(...), $rows),
                'total' => $total,
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'status' => $status,
                'statuses' => InvestigativeAccessRepository::DISPLAY_STATUSES,
                'counts' => $this->requests->statusCountsForOfficer($officer->id),
            ];
        });
    }

    /**
     * Workspace dashboard for an officer (own requests, active cases, expiring soon) or a
     * supervisor (review queue, grants, approvals and flags of their institution).
     *
     * @return array<string, mixed>
     */
    public function dashboard(AuthUser $user): array
    {
        if ($user->isInstitution(AuthUser::INSTITUTION_SUPERVISOR)) {
            return $this->supervisorDashboard($user);
        }
        $this->guard->authorize($user, 'list-own', []);

        return $this->db->transaction(function () use ($user): array {
            $active = array_map($this->presentListRow(...), $this->requests->activeForOfficer($user->id));
            $counts = $this->requests->statusCountsForOfficer($user->id);
            $recent = array_map($this->presentListRow(...), $this->requests->forOfficer($user->id, null, 5, 0));
            $this->audit->record('zrp.dashboard.view', context: ['role' => 'officer', 'active' => count($active)]);

            return [
                'role' => 'officer',
                'counts' => $counts,
                'active' => $active,
                'expiring' => array_values(array_filter($active, fn (array $r): bool => $this->expiresSoon($r['expires_at']))),
                'recent' => $recent,
                'generated_at' => date('Y-m-d H:i:s'),
            ];
        });
    }

    /**
     * Full detail of one request for its officer or a supervisor of the same institution:
     * decision, scope, subjects with status, notes, extensions, flags and the audit trail.
     *
     * @return array<string, mixed>
     */
    public function show(AuthUser $user, string $id): array
    {
        $row = $this->findOrFail($id);
        $this->guard->authorize($user, 'view', $row);

        return $this->db->transaction(function () use ($user, $row): array {
            $this->audit->record(
                'zrp.request.view',
                self::AUDIT_SUBJECT,
                (string) $row['id'],
                context: ['view' => 'detail', 'status' => $this->displayStatus($row)],
            );

            return $this->detail($user, $row);
        });
    }

    // ------------------------------------------------------------------ supervisor: review

    /**
     * Pending requests of the supervisor's own institution (FR14).
     *
     * @return list<array<string, mixed>>
     */
    public function reviewQueue(AuthUser $supervisor): array
    {
        $this->guard->authorize($supervisor, 'supervise', ['institution_id' => $supervisor->institutionId]);

        return $this->db->transaction(function () use ($supervisor): array {
            $rows = $this->requests->pendingForInstitution((string) $supervisor->institutionId);
            $this->audit->record('zrp.review.list', context: ['pending' => count($rows)]);
            $chain = $this->chain->states($supervisor, $rows);

            return array_map(function (array $row) use ($supervisor, $chain): array {
                $item = $this->presentListRow($row);
                $item['own'] = $row['officer_user_id'] === $supervisor->id;
                $item['chain'] = $chain[(string) $row['id']] ?? null;

                return $item;
            }, $rows);
        });
    }

    /**
     * One pending request with everything the supervisor needs to decide it. A supervisor
     * who submitted the request gets 403.
     *
     * @return array<string, mixed>
     */
    public function reviewDetail(AuthUser $supervisor, string $id): array
    {
        $row = $this->findOrFail($id);
        $this->guard->authorize($supervisor, 'decide', $row);

        return $this->db->transaction(function () use ($supervisor, $row): array {
            $this->audit->record(
                'zrp.request.view',
                self::AUDIT_SUBJECT,
                (string) $row['id'],
                context: ['view' => 'review', 'status' => $this->displayStatus($row)],
            );

            return $this->detail($supervisor, $row);
        });
    }

    /**
     * Decide a pending request (FR14): approve the full scope, approve a narrower scope and/or
     * a shorter expiry, or deny with a reason. The initial subjects follow the decision.
     *
     * With the blockchain layer on, the same rules run and the decision is then prepared for the supervisor's
     * signature on chain instead of being recorded: the request stays pending until the chain has confirmed it
     * (applyChainDecision). 'chain' then holds the anchor id and decided_at is null. A denial of a request the
     * chain does not hold is recorded here as usual. A refusal on the chain side (e.g. the supervisor's wallet
     * made the request, TC32) changes nothing, is audited and goes back to the form.
     *
     * @param array<string, mixed> $input decision, approve_<scope> flags, expires_at, reason
     * @return array{reference: string, decision: string, narrowed: bool, decided_at: string|null, expires_at: string|null,
     *     chain: array{anchor_id: string}|null}
     */
    public function decide(AuthUser $supervisor, string $id, array $input): array
    {
        try {
            return $this->recordDecision($supervisor, $id, $input);
        } catch (ZrpChainRefusedException $e) {
            $this->chain->recordRefusal('decide', $id, $e);
            throw ValidationException::withMessage('chain', $e->getMessage(), '/zrp/review/' . $id);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{reference: string, decision: string, narrowed: bool, decided_at: string|null, expires_at: string|null,
     *     chain: array{anchor_id: string}|null}
     */
    private function recordDecision(AuthUser $supervisor, string $id, array $input): array
    {
        return $this->db->transaction(function () use ($supervisor, $id, $input): array {
            $row = $this->requests->findForUpdate($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($supervisor, 'decide', $row);
            if ($row['status'] !== 'pending') {
                throw ValidationException::withMessage('decision', 'This request has already been decided.', '/zrp/review');
            }
            $now = new DateTimeImmutable();
            $decision = (string) ($input['decision'] ?? '');
            if (!in_array($decision, ['approve', 'deny'], true)) {
                throw ValidationException::withMessage('decision', 'Choose approve or deny.');
            }
            $reason = trim((string) ($input['reason'] ?? ''));
            $requested = self::scopeList($row['requested_scope']);

            if ($decision === 'deny') {
                if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
                    throw ValidationException::withMessage(
                        'reason',
                        'Give a reason of at least ' . self::MIN_REASON_LENGTH . ' characters for the denial.',
                    );
                }
                $onChain = $this->chain->enabled() ? $this->chain->prepareDecision($supervisor, $row, 'deny', [], null, $reason) : null;
                if ($onChain !== null) {
                    return ['reference' => (string) $row['reference'], 'decision' => 'deny', 'narrowed' => false,
                        'decided_at' => null, 'expires_at' => null, 'chain' => $onChain];
                }
                $this->requests->updateRequest($id, [
                    'status' => 'denied',
                    'decided_by' => $supervisor->id,
                    'decided_at' => $now->format('Y-m-d H:i:s'),
                    'decision_reason_encrypted' => $this->crypto->encrypt($reason),
                ]);
                $subjects = $this->requests->decidePendingSubjects($id, 'denied', $supervisor->id);
                $this->audit->record('zrp.request.decide', self::AUDIT_SUBJECT, $id, context: [
                    'decision' => 'deny',
                    'requested_scope' => implode(',', $requested),
                    'subjects_denied' => $subjects,
                ]);

                return ['reference' => (string) $row['reference'], 'decision' => 'deny', 'narrowed' => false,
                    'decided_at' => $now->format('Y-m-d H:i:s'), 'expires_at' => null, 'chain' => null];
            }

            $approved = self::scopeFrom($input, 'approve_');
            $errors = [];
            if ($approved === []) {
                $errors['scope'][] = 'Approve at least one scope, or deny the request.';
            } elseif (array_diff($approved, $requested) !== []) {
                $errors['scope'][] = 'The approved scope can only narrow what the officer requested.';
            }
            $requestedExpiry = new DateTimeImmutable((string) $row['requested_expires_at']);
            $expiry = ($input['expires_at'] ?? null) === null ? $requestedExpiry : self::parseDateTime($input['expires_at']);
            if ($requestedExpiry <= $now) {
                $errors['expires_at'][] = 'The requested expiry has already passed. Deny the request so the officer can submit a new one.';
            } elseif ($expiry !== null && $expiry > $requestedExpiry) {
                $errors['expires_at'][] = 'Expiry can only be shortened: the officer asked for access until '
                    . $requestedExpiry->format('j M Y, H:i') . '.';
            } else {
                $expiryError = $this->expiryError($expiry, $now, 'Expiry');
                if ($expiryError !== null) {
                    $errors['expires_at'][] = $expiryError;
                }
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }
            /** @var DateTimeImmutable $expiry */
            $narrowed = count($approved) < count($requested);
            if ($this->chain->enabled()) {
                $onChain = $this->chain->prepareDecision($supervisor, $row, 'approve', $approved, $expiry->format('Y-m-d H:i:s'), $reason);

                return ['reference' => (string) $row['reference'], 'decision' => 'approve', 'narrowed' => $narrowed,
                    'decided_at' => null, 'expires_at' => $expiry->format('Y-m-d H:i:s'), 'chain' => $onChain];
            }
            $this->requests->updateRequest($id, [
                'status' => 'approved',
                'approved_scope' => implode(',', $approved),
                'expires_at' => $expiry->format('Y-m-d H:i:s'),
                'decided_by' => $supervisor->id,
                'decided_at' => $now->format('Y-m-d H:i:s'),
                'decision_reason_encrypted' => $reason === '' ? null : $this->crypto->encrypt($reason),
            ]);
            $subjects = $this->requests->decidePendingSubjects($id, 'approved', $supervisor->id);
            $this->audit->record('zrp.request.decide', self::AUDIT_SUBJECT, $id, context: [
                'decision' => 'approve',
                'narrowed' => $narrowed,
                'requested_scope' => implode(',', $requested),
                'approved_scope' => implode(',', $approved),
                'expiry_shortened' => $expiry < $requestedExpiry,
                'expires_at' => $expiry->format('Y-m-d H:i:s'),
                'subjects_approved' => $subjects,
            ]);

            return ['reference' => (string) $row['reference'], 'decision' => 'approve', 'narrowed' => $narrowed,
                'decided_at' => $now->format('Y-m-d H:i:s'), 'expires_at' => $expiry->format('Y-m-d H:i:s'), 'chain' => null];
        });
    }

    // ------------------------------------------------------------------ supervisor: grants

    /**
     * Active grants (approved, not expired, not closed) of the supervisor's institution.
     *
     * @return list<array<string, mixed>>
     */
    public function activeGrants(AuthUser $supervisor): array
    {
        $this->guard->authorize($supervisor, 'supervise', ['institution_id' => $supervisor->institutionId]);

        return $this->db->transaction(function () use ($supervisor): array {
            $rows = $this->requests->activeForInstitution((string) $supervisor->institutionId);
            $this->audit->record('zrp.grant.list', context: ['active' => count($rows)]);
            $chain = $this->chain->states($supervisor, $rows);

            return array_map(function (array $row) use ($supervisor, $chain): array {
                $item = $this->presentListRow($row);
                $item['can_revoke'] = $this->guard->can($supervisor, 'revoke', $row);
                $item['chain'] = $chain[(string) $row['id']] ?? null;

                return $item;
            }, $rows);
        });
    }

    /**
     * The supervisor's chain steps on requests of their institution that were prepared but never signed
     * (empty with the blockchain layer off).
     *
     * @return list<array{request_id: string, reference: string, action: string, label: string, created_at: string}>
     */
    public function awaitingSignature(AuthUser $supervisor): array
    {
        $this->guard->authorize($supervisor, 'supervise', ['institution_id' => $supervisor->institutionId]);

        return $this->chain->awaitingSignature($supervisor);
    }

    /**
     * Revoke an active grant before its expiry (FR14). Access ends immediately. With the blockchain layer on,
     * the revocation is also prepared for the supervisor's signature on chain when the chain holds the grant as
     * active ('chain': ZrpChainService::attachRevocation); access has ended in POTVMS either way.
     *
     * @return array{reference: string, revoked_at: string,
     *     chain: array{prepared: bool, anchor_id: string|null, reason: string|null, message: string|null}}
     */
    public function revoke(AuthUser $supervisor, string $id, string $reason): array
    {
        return $this->db->transaction(function () use ($supervisor, $id, $reason): array {
            $row = $this->requests->findForUpdate($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($supervisor, 'revoke', $row);
            if ($this->displayStatus($row) !== 'approved') {
                throw ValidationException::withMessage('reason', 'Only an active grant can be revoked.', '/zrp/grants');
            }
            $reason = trim($reason);
            if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
                throw ValidationException::withMessage(
                    'reason',
                    'Give a reason of at least ' . self::MIN_REASON_LENGTH . ' characters for the revocation.',
                );
            }
            $now = date('Y-m-d H:i:s');
            $this->requests->updateRequest($id, [
                'status' => 'revoked',
                'revoked_by' => $supervisor->id,
                'revoked_at' => $now,
                'revoke_reason_encrypted' => $this->crypto->encrypt($reason),
            ]);
            $this->audit->record('zrp.request.revoke', self::AUDIT_SUBJECT, $id, context: [
                'reference' => (string) $row['reference'],
                'expires_at' => (string) $row['expires_at'],
            ]);
            $this->notices->scheduleForEndedAccess($id, $now, 'revoke');

            return ['reference' => (string) $row['reference'], 'revoked_at' => $now, 'chain' => $this->chain->attachRevocation($supervisor, $id)];
        });
    }

    // ------------------------------------------------------------------ supervisor: approvals

    /**
     * Subject additions and extension requests awaiting a decision, plus open flags, for the
     * supervisor's institution.
     *
     * @return array{
     *     subjects: list<array<string, mixed>>,
     *     extensions: list<array<string, mixed>>,
     *     flags: list<array<string, mixed>>,
     *     generated_at: string,
     *     chain: bool
     * }
     */
    public function approvals(AuthUser $supervisor): array
    {
        $this->guard->authorize($supervisor, 'supervise', ['institution_id' => $supervisor->institutionId]);
        $institutionId = (string) $supervisor->institutionId;

        return $this->db->transaction(function () use ($supervisor, $institutionId): array {
            $subjects = $this->requests->pendingSubjectsForInstitution($institutionId);
            $extensions = $this->requests->pendingExtensionsForInstitution($institutionId);
            $flags = $this->cases->openFlagsForInstitution($institutionId);
            $this->audit->record('zrp.approval.list', context: [
                'subjects' => count($subjects),
                'extensions' => count($extensions),
                'flags' => count($flags),
            ]);

            return [
                'subjects' => array_map(fn (array $s): array => [
                    'id' => (string) $s['id'],
                    'request_id' => (string) $s['request_id'],
                    'request_reference' => (string) $s['request_reference'],
                    'label' => $this->crypto->decryptNullable($s['subject_label_encrypted']),
                    'identifier_type' => $s['subject_national_id_hash'] !== null ? 'national_id' : 'passport',
                    'added_by_name' => (string) $s['added_by_name'],
                    'created_at' => (string) $s['created_at'],
                    'request_expires_at' => (string) $s['request_expires_at'],
                    'can_decide' => $this->guard->can($supervisor, 'decide-subject', $s),
                ], $subjects),
                'extensions' => array_map(fn (array $e): array => [
                    'id' => (string) $e['id'],
                    'request_id' => (string) $e['request_id'],
                    'request_reference' => (string) $e['request_reference'],
                    'reason' => $this->crypto->decrypt((string) $e['reason_encrypted']),
                    'current_expires_at' => (string) $e['request_expires_at'],
                    'requested_expires_at' => (string) $e['requested_expires_at'],
                    'requested_by_name' => (string) $e['requested_by_name'],
                    'created_at' => (string) $e['created_at'],
                    'can_decide' => $this->guard->can($supervisor, 'decide-extension', $e),
                ], $extensions),
                'flags' => array_map(fn (array $f): array => [
                    'id' => (string) $f['id'],
                    'request_id' => (string) $f['request_id'],
                    'request_reference' => (string) $f['request_reference'],
                    'flag_type' => (string) $f['flag_type'],
                    'note' => $this->crypto->decrypt((string) $f['note_encrypted']),
                    'raised_by_name' => (string) $f['raised_by_name'],
                    'created_at' => (string) $f['created_at'],
                ], $flags),
                'generated_at' => date('Y-m-d H:i:s'),
                // With the blockchain layer on, an approved extension is signed on chain before it takes effect.
                'chain' => $this->chain->enabled(),
            ];
        });
    }

    /**
     * Approve or deny a subject the officer asked to add to an active grant. Until approved,
     * the subject's data stays hidden from the case view.
     *
     * With the blockchain layer on an approval is refused (audited as a denied zrp.subject.decide; a denial is
     * recorded as usual): the chain pins the people a grant covers with the request the officer signed
     * (zrp_request v2, CHAIN-ARCHITECTURE.md §18) and has no step that widens them, so a MySQL-only approval
     * would release someone the chain never covered. The officer submits a new request instead.
     *
     * @return array{reference: string, decision: string, decided_at: string}
     */
    public function decideSubject(AuthUser $supervisor, string $subjectId, string $decision): array
    {
        $refused = $this->db->transaction(function () use ($supervisor, $subjectId, $decision): ?array {
            $row = $this->requests->findSubjectForUpdate($subjectId) ?? throw HttpException::notFound('Subject not found.');
            $this->guard->authorize($supervisor, 'decide-subject', $row);
            if ($decision !== 'approve' || !$this->chain->enabled()) {
                return null;
            }
            $this->audit->record('zrp.subject.decide', self::AUDIT_SUBJECT, (string) $row['request_id'], Audit::OUTCOME_DENIED, context: [
                'subject_id' => $subjectId,
                'decision' => 'approve',
                'reason' => 'chain_subjects_fixed',
            ]);

            return $row;
        });
        if ($refused !== null) {
            throw ValidationException::withMessage('decision', self::CHAIN_SUBJECT_APPROVAL_REFUSED, '/zrp/approvals');
        }

        return $this->db->transaction(function () use ($supervisor, $subjectId, $decision): array {
            $row = $this->requests->findSubjectForUpdate($subjectId) ?? throw HttpException::notFound('Subject not found.');
            $this->guard->authorize($supervisor, 'decide-subject', $row);
            if ($row['status'] !== 'pending') {
                throw ValidationException::withMessage('decision', 'This subject has already been decided.', '/zrp/approvals');
            }
            if (!in_array($decision, ['approve', 'deny'], true)) {
                throw ValidationException::withMessage('decision', 'Choose approve or deny.', '/zrp/approvals');
            }
            if (!$this->isActive($row['request_status'], $row['request_closed_at'], $row['request_expires_at'])) {
                throw ValidationException::withMessage('decision', 'The grant is no longer active.', '/zrp/approvals');
            }
            $status = $decision === 'approve' ? 'approved' : 'denied';
            $now = date('Y-m-d H:i:s');
            $this->requests->updateSubject($subjectId, ['status' => $status, 'decided_by' => $supervisor->id, 'decided_at' => $now]);
            $this->audit->record('zrp.subject.decide', self::AUDIT_SUBJECT, (string) $row['request_id'], context: [
                'subject_id' => $subjectId,
                'decision' => $decision === 'approve' ? 'approve' : 'deny',
            ]);

            return ['reference' => (string) $row['request_reference'], 'decision' => $status, 'decided_at' => $now];
        });
    }

    /**
     * Approve or deny an extension request. An approved extension moves the grant's expiry to
     * the requested date, which must still be within `zrp_max_access_days` of the decision.
     *
     * With the blockchain layer on, an approval is prepared for the supervisor's signature on chain instead
     * (InvestigativeAccess.extend): the extension stays pending and the expiry unchanged until the chain has
     * confirmed it (applyChainExtension); 'chain' holds the anchor id and decided_at is null. A denial changes
     * nothing on chain and is recorded here as usual.
     *
     * @return array{reference: string, request_id: string, decision: string, decided_at: string|null, expires_at: string,
     *     chain: array{anchor_id: string}|null}
     */
    public function decideExtension(AuthUser $supervisor, string $extensionId, string $decision, ?string $note): array
    {
        try {
            return $this->recordExtensionDecision($supervisor, $extensionId, $decision, $note);
        } catch (ZrpChainRefusedException $e) {
            $requestId = (string) ($this->requests->findExtensionForUpdate($extensionId)['request_id'] ?? '');
            if ($requestId !== '') {
                $this->chain->recordRefusal('extend', $requestId, $e);
            }
            throw ValidationException::withMessage('decision', $e->getMessage(), '/zrp/approvals');
        }
    }

    /**
     * @return array{reference: string, request_id: string, decision: string, decided_at: string|null, expires_at: string,
     *     chain: array{anchor_id: string}|null}
     */
    private function recordExtensionDecision(AuthUser $supervisor, string $extensionId, string $decision, ?string $note): array
    {
        return $this->db->transaction(function () use ($supervisor, $extensionId, $decision, $note): array {
            $row = $this->requests->findExtensionForUpdate($extensionId) ?? throw HttpException::notFound('Extension not found.');
            $this->guard->authorize($supervisor, 'decide-extension', $row);
            if ($row['status'] !== 'pending') {
                throw ValidationException::withMessage('decision', 'This extension has already been decided.', '/zrp/approvals');
            }
            if (!in_array($decision, ['approve', 'deny'], true)) {
                throw ValidationException::withMessage('decision', 'Choose approve or deny.', '/zrp/approvals');
            }
            if (!$this->isActive($row['request_status'], $row['request_closed_at'], $row['request_expires_at'])) {
                throw ValidationException::withMessage('decision', 'The grant is no longer active; it cannot be extended.', '/zrp/approvals');
            }
            $now = new DateTimeImmutable();
            $newExpiry = new DateTimeImmutable((string) $row['requested_expires_at']);
            $currentExpiry = (string) $row['request_expires_at'];
            if ($decision === 'approve') {
                if ($newExpiry <= new DateTimeImmutable($currentExpiry)) {
                    throw ValidationException::withMessage('decision', 'The requested date no longer extends the grant.', '/zrp/approvals');
                }
                $capError = $this->expiryError($newExpiry, $now, 'The extended expiry');
                if ($capError !== null) {
                    throw ValidationException::withMessage(
                        'decision',
                        $capError . ' Deny it and ask the officer for a shorter extension.',
                        '/zrp/approvals',
                    );
                }
                if ($this->chain->enabled()) {
                    $onChain = $this->chain->prepareExtension($supervisor, $row, $newExpiry->format('Y-m-d H:i:s'), $note);

                    return ['reference' => (string) $row['request_reference'], 'request_id' => (string) $row['request_id'],
                        'decision' => 'approved', 'decided_at' => null, 'expires_at' => $currentExpiry, 'chain' => $onChain];
                }
                $this->requests->updateRequest((string) $row['request_id'], ['expires_at' => $newExpiry->format('Y-m-d H:i:s')]);
            }
            $note = $note === null ? '' : trim($note);
            $status = $decision === 'approve' ? 'approved' : 'denied';
            $this->requests->updateExtension($extensionId, [
                'status' => $status,
                'decided_by' => $supervisor->id,
                'decided_at' => $now->format('Y-m-d H:i:s'),
                'decision_note_encrypted' => $note === '' ? null : $this->crypto->encrypt($note),
            ]);
            $expiresAt = $status === 'approved' ? $newExpiry->format('Y-m-d H:i:s') : $currentExpiry;
            $this->audit->record('zrp.extension.decide', self::AUDIT_SUBJECT, (string) $row['request_id'], context: [
                'extension_id' => $extensionId,
                'decision' => $status === 'approved' ? 'approve' : 'deny',
                'previous_expires_at' => $currentExpiry,
                'expires_at' => $expiresAt,
            ]);

            return ['reference' => (string) $row['request_reference'], 'request_id' => (string) $row['request_id'], 'decision' => $status,
                'decided_at' => $now->format('Y-m-d H:i:s'), 'expires_at' => $expiresAt, 'chain' => null];
        });
    }

    // ------------------------------------------------------------------ confirmed on chain (chain effects)

    /**
     * Records a decision the chain has CONFIRMED (DecideAccessEffect; docs/CHAIN-ZRP.md): the request becomes
     * approved with exactly the scope and expiry the chain holds, or denied, as the supervisor who signed it,
     * with the reason they wrote when they prepared it. Never on a posted hash: only ChainSyncService calls this,
     * for an anchor the indexer confirmed from the mined event.
     *
     * Idempotent: a request that already shows the decision (e.g. history the demo seed re-enacted) is left
     * as it is ('unchanged'); a request POTVMS decided the other way is a 'conflict' the caller reports.
     *
     * @param list<string> $scope the approved scope from the event (approvals)
     * @param array{anchor_id: string, tx_hash: string|null, block_number: int|null} $chain
     * @return string applied | unchanged | conflict
     */
    public function applyChainDecision(
        AuthUser $supervisor,
        string $id,
        bool $approved,
        array $scope,
        ?string $expiresAt,
        ?string $reason,
        ?string $decidedAt,
        array $chain,
    ): string {
        return $this->db->transaction(function () use ($supervisor, $id, $approved, $scope, $expiresAt, $reason, $decidedAt, $chain): string {
            $row = $this->requests->findForUpdate($id);
            if ($row === null) {
                return 'conflict';
            }
            $status = (string) $row['status'];
            if ($status !== 'pending') {
                $consistent = $approved ? in_array($status, ['approved', 'revoked', 'expired'], true) : $status === 'denied';

                return $consistent ? 'unchanged' : 'conflict';
            }
            $this->guard->authorize($supervisor, 'decide', $row);
            $requested = self::scopeList($row['requested_scope']);
            $approvedScope = array_values(array_intersect(self::SCOPES, $scope));
            if ($approved && ($approvedScope === [] || array_diff($approvedScope, $requested) !== [] || $expiresAt === null)) {
                return 'conflict';
            }
            $decidedAt ??= date('Y-m-d H:i:s');
            $reason = $reason === null ? '' : trim($reason);
            $context = [
                'anchor_id' => $chain['anchor_id'],
                'chain_tx' => $chain['tx_hash'],
                'chain_block' => $chain['block_number'],
            ];
            if (!$approved) {
                $this->requests->updateRequest($id, [
                    'status' => 'denied',
                    'decided_by' => $supervisor->id,
                    'decided_at' => $decidedAt,
                    'decision_reason_encrypted' => $reason === '' ? null : $this->crypto->encrypt($reason),
                ]);
                $subjects = $this->requests->decidePendingSubjects($id, 'denied', $supervisor->id);
                $this->audit->record('zrp.request.decide', self::AUDIT_SUBJECT, $id, context: [
                    'decision' => 'deny',
                    'requested_scope' => implode(',', $requested),
                    'subjects_denied' => $subjects,
                    'signed_on_chain' => true,
                ] + $context);

                return 'applied';
            }
            /** @var string $expiresAt */
            $this->requests->updateRequest($id, [
                'status' => 'approved',
                'approved_scope' => implode(',', $approvedScope),
                'expires_at' => $expiresAt,
                'decided_by' => $supervisor->id,
                'decided_at' => $decidedAt,
                'decision_reason_encrypted' => $reason === '' ? null : $this->crypto->encrypt($reason),
            ]);
            $subjects = $this->requests->decidePendingSubjects($id, 'approved', $supervisor->id);
            $this->audit->record('zrp.request.decide', self::AUDIT_SUBJECT, $id, context: [
                'decision' => 'approve',
                'narrowed' => count($approvedScope) < count($requested),
                'requested_scope' => implode(',', $requested),
                'approved_scope' => implode(',', $approvedScope),
                'expiry_shortened' => $expiresAt < (string) $row['requested_expires_at'],
                'expires_at' => $expiresAt,
                'subjects_approved' => $subjects,
                'signed_on_chain' => true,
            ] + $context);

            return 'applied';
        });
    }

    /**
     * Records an extension the chain has CONFIRMED (ExtendAccessEffect): the grant's expiry becomes the one the
     * chain holds and the extension request is approved, as the supervisor who signed it, with their note.
     * Idempotent: an extension already approved, or a grant whose expiry is already that late, is 'unchanged';
     * an extension POTVMS denied, or a grant it has ended, is a 'conflict'.
     *
     * @param array{anchor_id: string, tx_hash: string|null, block_number: int|null} $chain
     * @return string applied | unchanged | conflict
     */
    public function applyChainExtension(
        AuthUser $supervisor,
        string $requestId,
        ?string $extensionId,
        string $newExpiry,
        ?string $note,
        array $chain,
    ): string {
        return $this->db->transaction(function () use ($supervisor, $requestId, $extensionId, $newExpiry, $note, $chain): string {
            $row = $this->requests->findForUpdate($requestId);
            if ($row === null) {
                return 'conflict';
            }
            $extension = $extensionId === null ? null : $this->requests->findExtensionForUpdate($extensionId);
            if ($extension !== null && $extension['request_id'] !== $requestId) {
                return 'conflict';
            }
            $current = $row['expires_at'] === null ? null : (string) $row['expires_at'];
            if ($extension === null || $extension['status'] !== 'pending') {
                if ($extension !== null && $extension['status'] === 'denied') {
                    return 'conflict';
                }

                return ($extension !== null && $extension['status'] === 'approved') || ($current !== null && $current >= $newExpiry)
                    ? 'unchanged'
                    : 'conflict';
            }
            if ($row['status'] !== 'approved' || $row['closed_at'] !== null) {
                return 'conflict';
            }
            $this->guard->authorize($supervisor, 'decide-extension', $extension);
            $note = $note === null ? '' : trim($note);
            $this->requests->updateRequest($requestId, ['expires_at' => $newExpiry]);
            $this->requests->updateExtension((string) $extension['id'], [
                'status' => 'approved',
                'decided_by' => $supervisor->id,
                'decided_at' => date('Y-m-d H:i:s'),
                'decision_note_encrypted' => $note === '' ? null : $this->crypto->encrypt($note),
            ]);
            $this->audit->record('zrp.extension.decide', self::AUDIT_SUBJECT, $requestId, context: [
                'extension_id' => (string) $extension['id'],
                'decision' => 'approve',
                'previous_expires_at' => $current,
                'expires_at' => $newExpiry,
                'signed_on_chain' => true,
                'anchor_id' => $chain['anchor_id'],
                'chain_tx' => $chain['tx_hash'],
                'chain_block' => $chain['block_number'],
            ]);

            return 'applied';
        });
    }

    /**
     * A revocation the chain has CONFIRMED (RevokeAccessEffect). POTVMS revokes first (revoke(): access ends
     * at once, a protective write never waits for the chain), so this normally finds the grant revoked and
     * changes nothing. A grant still active in POTVMS is revoked now, as the signer; one that already ended
     * (revoked, expired, or its case closed) is 'unchanged'; a request that was never approved is a 'conflict'.
     *
     * @param array{anchor_id: string, tx_hash: string|null, block_number: int|null} $chain
     * @return string applied | unchanged | conflict
     */
    public function applyChainRevocation(?AuthUser $supervisor, string $id, array $chain): string
    {
        return $this->db->transaction(function () use ($supervisor, $id, $chain): string {
            $row = $this->requests->findForUpdate($id);
            if ($row === null || in_array($row['status'], ['pending', 'denied'], true)) {
                return 'conflict';
            }
            if ($row['status'] !== 'approved' || $row['closed_at'] !== null) {
                return 'unchanged';
            }
            if ($supervisor === null) {
                return 'conflict';
            }
            $this->guard->authorize($supervisor, 'revoke', $row);
            $now = date('Y-m-d H:i:s');
            $this->requests->updateRequest($id, [
                'status' => 'revoked',
                'revoked_by' => $supervisor->id,
                'revoked_at' => $now,
                'revoke_reason_encrypted' => $this->crypto->encrypt('Revoked on chain by the supervisor\'s signed transaction.'),
            ]);
            $this->audit->record('zrp.request.revoke', self::AUDIT_SUBJECT, $id, context: [
                'reference' => (string) $row['reference'],
                'expires_at' => (string) $row['expires_at'],
                'signed_on_chain' => true,
                'anchor_id' => $chain['anchor_id'],
                'chain_tx' => $chain['tx_hash'],
                'chain_block' => $chain['block_number'],
            ]);
            $this->notices->scheduleForEndedAccess($id, $now, 'revoke');

            return 'applied';
        });
    }

    /**
     * The chain announced that a grant expired (ExpireAccessEffect, the permissionless housekeeping call). The
     * expiry job normally got there first ('unchanged'); a grant still approved past its expiry is expired now,
     * exactly as expireDue() does; one whose POTVMS expiry is still in the future is a 'conflict' (the two
     * disagree on when access ends).
     *
     * @return string applied | unchanged | conflict
     */
    public function applyChainExpiry(string $id): string
    {
        return $this->db->transaction(function () use ($id): string {
            $row = $this->requests->findForUpdate($id);
            if ($row === null || in_array($row['status'], ['pending', 'denied'], true)) {
                return 'conflict';
            }
            if ($row['status'] !== 'approved') {
                return 'unchanged';
            }
            if ($row['expires_at'] === null || new DateTimeImmutable((string) $row['expires_at']) > new DateTimeImmutable()) {
                return 'conflict';
            }
            if ($this->requests->markExpired($id) !== 1) {
                return 'unchanged';
            }
            $this->audit->record('zrp.request.expire', self::AUDIT_SUBJECT, $id, context: [
                'expires_at' => (string) $row['expires_at'],
                'case_closed' => $row['closed_at'] !== null,
                'announced_on_chain' => true,
            ]);
            $this->notices->scheduleForEndedAccess(
                $id,
                (string) ($row['closed_at'] ?? $row['expires_at']),
                $row['closed_at'] !== null ? 'close' : 'expire',
            );

            return 'applied';
        });
    }

    // ------------------------------------------------------------------ scheduled job

    /**
     * Mark every approved grant whose `expires_at` has passed as expired, each audited as
     * `zrp.request.expire` in the same transaction (run by ExpireInvestigativeAccessJob). The
     * tenant notices of the grant are scheduled in the same transaction (InvestigativeNoticeService);
     * for a case the officer closed earlier they already exist, and access ended at `closed_at`.
     *
     * @return int number of grants expired
     */
    public function expireDue(): int
    {
        return $this->db->transaction(function (): int {
            $expired = 0;
            foreach ($this->requests->dueForExpiryForUpdate() as $row) {
                if ($this->requests->markExpired((string) $row['id']) !== 1) {
                    continue;
                }
                $expired++;
                $this->audit->record('zrp.request.expire', self::AUDIT_SUBJECT, (string) $row['id'], context: [
                    'expires_at' => (string) $row['expires_at'],
                    'case_closed' => $row['closed_at'] !== null,
                ]);
                $this->notices->scheduleForEndedAccess(
                    (string) $row['id'],
                    (string) ($row['closed_at'] ?? $row['expires_at']),
                    $row['closed_at'] !== null ? 'close' : 'expire',
                );
            }

            return $expired;
        });
    }

    // ------------------------------------------------------------------ shared helpers

    /**
     * The request row (with display_status and names), or 404. Internal building block: the
     * caller must authorise the row with InvestigativeAccessGuard before using or returning
     * any of it (every public read/write in this module does).
     *
     * @return array<string, mixed>
     */
    public function findOrFail(string $id): array
    {
        if (!Uuid::isValid($id)) {
            throw HttpException::notFound('Request not found.');
        }

        return $this->requests->find($id) ?? throw HttpException::notFound('Request not found.');
    }

    /**
     * Status as the user should see it: pending, approved (= active), denied, revoked,
     * expired (including approved grants past expiry the job has not processed) or closed
     * (a case the officer closed stays "closed" after the expiry job has run).
     *
     * @param array<string, mixed> $row
     */
    public function displayStatus(array $row): string
    {
        $status = (string) $row['status'];
        if (in_array($status, ['approved', 'expired'], true) && ($row['closed_at'] ?? null) !== null) {
            return 'closed';
        }
        if ($status !== 'approved') {
            return $status;
        }

        return $this->isActive($status, null, $row['expires_at'] ?? null) ? 'approved' : 'expired';
    }

    /**
     * Whether a grant gives access right now: approved, not closed, and expiry in the future.
     */
    public function isActive(mixed $status, mixed $closedAt, mixed $expiresAt): bool
    {
        return $status === 'approved' && $closedAt === null && $expiresAt !== null
            && new DateTimeImmutable((string) $expiresAt) > new DateTimeImmutable();
    }

    /**
     * Whether an officer may still add notes or flags: while pending or while access is active.
     *
     * @param array<string, mixed> $row
     */
    public function isOpen(array $row): bool
    {
        return in_array($this->displayStatus($row), ['pending', 'approved'], true);
    }

    /**
     * Validation message for a subject identifier, or null when it is well formed.
     * National IDs look like "63-123456 A 42" (spacing and dashes are ignored).
     */
    public function subjectIdentifierError(string $type, string $identifier): ?string
    {
        if (!in_array($type, self::SUBJECT_TYPES, true)) {
            return 'Choose national ID or passport.';
        }
        $kind = $type === 'passport' ? Hasher::KIND_PASSPORT : Hasher::KIND_NATIONAL_ID;
        $normalised = Hasher::normalise($identifier, $kind);
        $pattern = $type === 'passport' ? '/^[A-Z0-9]{6,12}$/' : '/^\d{8,9}[A-Z]\d{2}$/';
        if (preg_match($pattern, $normalised) !== 1) {
            return $type === 'passport'
                ? 'Passport number must be 6 to 12 letters or digits.'
                : 'National ID must look like 63-123456 A 42.';
        }

        return null;
    }

    /**
     * Hash a (valid) subject identifier and resolve it to a tenant profile if one matches.
     * `normalised` is the normalised identifier; it is only ever stored encrypted (for key
     * rotation) and must never reach the audit log (use `digest`).
     *
     * @return array{
     *     type: string,
     *     normalised: string,
     *     national_id_hash: string|null,
     *     passport_hash: string|null,
     *     profile_id: string|null,
     *     digest: string
     * }
     */
    public function resolveSubject(string $type, string $identifier): array
    {
        $isPassport = $type === 'passport';
        $kind = $isPassport ? Hasher::KIND_PASSPORT : Hasher::KIND_NATIONAL_ID;
        $hash = $this->hasher->lookup($identifier, $kind);
        $normalised = Hasher::normalise($identifier, $kind);

        return [
            'type' => $isPassport ? 'passport' : 'national_id',
            'normalised' => $normalised,
            'national_id_hash' => $isPassport ? null : $hash,
            'passport_hash' => $isPassport ? $hash : null,
            'profile_id' => $isPassport ? $this->subjectData->profileIdByPassportHash($hash) : $this->subjectData->profileIdByNationalIdHash($hash),
            'digest' => $this->hasher->digest(['subject' => $kind . ':' . $normalised]),
        ];
    }

    /**
     * Store one subject of a request (status pending until a supervisor decides). Besides the
     * lookup hash, the normalised identifier is stored encrypted so that key rotation can
     * recompute the hash under a new pepper (migration 010).
     *
     * @param array{
     *     normalised: string,
     *     national_id_hash: string|null,
     *     passport_hash: string|null,
     *     profile_id: string|null,
     *     label?: string|null
     * } $subject
     */
    public function insertSubject(string $requestId, string $addedBy, array $subject): string
    {
        $id = Uuid::v4();
        $label = isset($subject['label']) ? self::cleanText((string) $subject['label'], false) : '';
        $this->requests->insertSubject([
            'id' => $id,
            'request_id' => $requestId,
            'tenant_profile_id' => $subject['profile_id'],
            'subject_national_id_hash' => $subject['national_id_hash'],
            'subject_passport_hash' => $subject['passport_hash'],
            'subject_identifier_encrypted' => $this->crypto->encrypt($subject['normalised']),
            'subject_label_encrypted' => $label === '' ? null : $this->crypto->encrypt($label),
            'status' => 'pending',
            'added_by' => $addedBy,
        ]);

        return $id;
    }

    /**
     * Validation message for an expiry (submission or extension), or null. The expiry must be
     * in the future and at most `zrp_max_access_days` days from now.
     */
    public function expiryError(?DateTimeImmutable $expiry, DateTimeImmutable $now, string $label): ?string
    {
        if ($expiry === null) {
            return $label . ' must be a valid date and time.';
        }
        if ($expiry <= $now) {
            return $label . ' must be in the future.';
        }
        $latest = $this->latestExpiry($now);
        if ($expiry > $latest) {
            return $label . ' must be no more than ' . $this->maxAccessDays() . ' days from now (at the latest '
                . $latest->format('j M Y, H:i') . ').';
        }

        return null;
    }

    /**
     * The configured cap on one grant or extension, in days (§5.9: 30). With the blockchain layer on it is never
     * more than the contract's 30 days (InvestigativeAccess.MAX_GRANT_DURATION).
     */
    public function maxAccessDays(): int
    {
        return $this->chain->capDays(max(1, $this->settings->int('zrp_max_access_days')));
    }

    /**
     * Latest allowed expiry for something submitted or decided at $now.
     */
    public function latestExpiry(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify('+' . $this->maxAccessDays() . ' days');
    }

    /**
     * Parse a datetime-local form value ("2026-10-08T17:30"); null when malformed.
     */
    public static function parseDateTime(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $value = str_replace(' ', 'T', trim($value));
        if (strlen($value) === 19) {
            $value = substr($value, 0, 16);
        }
        $date = DateTimeImmutable::createFromFormat('!' . self::DATETIME_INPUT, $value);
        if ($date === false || $date->format(self::DATETIME_INPUT) !== $value) {
            return null;
        }

        return $date;
    }

    /**
     * Scope codes ticked in a form (fields "<prefix><scope>"), in canonical order.
     *
     * @param array<string, mixed> $input
     * @return list<string>
     */
    public static function scopeFrom(array $input, string $prefix): array
    {
        return array_values(array_filter(self::SCOPES, static fn (string $scope): bool => !empty($input[$prefix . $scope])));
    }

    /**
     * A stored comma list of scopes as a list.
     *
     * @return list<string>
     */
    public static function scopeList(mixed $stored): array
    {
        if (!is_string($stored) || $stored === '') {
            return [];
        }

        return array_values(array_intersect(self::SCOPES, explode(',', $stored)));
    }

    /**
     * A list/queue row with its docket decrypted and derived fields added.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function presentListRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'reference' => (string) $row['reference'],
            'docket' => $this->crypto->decrypt((string) $row['docket_reference_encrypted']),
            'officer_name' => (string) ($row['officer_name'] ?? ''),
            'requested_scope' => self::scopeList($row['requested_scope']),
            'approved_scope' => self::scopeList($row['approved_scope'] ?? null),
            'requested_expires_at' => (string) $row['requested_expires_at'],
            'expires_at' => $row['expires_at'] === null ? null : (string) $row['expires_at'],
            'status' => (string) ($row['display_status'] ?? $this->displayStatus($row)),
            'subject_count' => (int) ($row['subject_count'] ?? 0),
            'approved_subject_count' => (int) ($row['approved_subject_count'] ?? 0),
            'urgent' => (int) ($row['urgent_flag_count'] ?? 0) > 0,
            'created_at' => (string) $row['created_at'],
            'decided_at' => $row['decided_at'] ?? null,
            'revoked_at' => $row['revoked_at'] ?? null,
            'closed_at' => $row['closed_at'] ?? null,
            'expiring_soon' => ($row['display_status'] ?? null) === 'approved' && $this->expiresSoon($row['expires_at']),
        ];
    }

    /**
     * A full request row with its encrypted fields decrypted.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function presentRequest(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'reference' => (string) $row['reference'],
            'officer_name' => (string) ($row['officer_name'] ?? ''),
            'docket' => $this->crypto->decrypt((string) $row['docket_reference_encrypted']),
            'lawful_purpose' => $this->crypto->decrypt((string) $row['lawful_purpose_encrypted']),
            'authorisation_basis' => $this->crypto->decrypt((string) $row['authorisation_basis_encrypted']),
            'requested_scope' => self::scopeList($row['requested_scope']),
            'approved_scope' => self::scopeList($row['approved_scope']),
            'requested_expires_at' => (string) $row['requested_expires_at'],
            'requested_expires_input' => (new DateTimeImmutable((string) $row['requested_expires_at']))->format(self::DATETIME_INPUT),
            'expires_at' => $row['expires_at'],
            'status' => $this->displayStatus($row),
            'decided_by_name' => $row['decided_by_name'] ?? null,
            'decided_at' => $row['decided_at'],
            'decision_reason' => $this->crypto->decryptNullable($row['decision_reason_encrypted']),
            'revoked_by_name' => $row['revoked_by_name'] ?? null,
            'revoked_at' => $row['revoked_at'],
            'revoke_reason' => $this->crypto->decryptNullable($row['revoke_reason_encrypted']),
            'closed_at' => $row['closed_at'],
            'created_at' => (string) $row['created_at'],
            'expiring_soon' => $this->displayStatus($row) === 'approved' && $this->expiresSoon($row['expires_at']),
        ];
    }

    /**
     * A subject row for display: label, identifier type and status, never the identifier.
     *
     * @param array<string, mixed> $subject
     * @return array<string, mixed>
     */
    public function presentSubject(array $subject, int $index): array
    {
        $label = $this->crypto->decryptNullable($subject['subject_label_encrypted']);

        return [
            'id' => (string) $subject['id'],
            'label' => $label,
            'display' => $label ?? 'Subject ' . ($index + 1),
            'identifier_type' => $subject['subject_national_id_hash'] !== null ? 'national_id' : 'passport',
            'status' => (string) $subject['status'],
            'added_by_name' => (string) ($subject['added_by_name'] ?? ''),
            'decided_by_name' => $subject['decided_by_name'] ?? null,
            'decided_at' => $subject['decided_at'],
            'created_at' => (string) $subject['created_at'],
        ];
    }

    /**
     * Case notes, extensions and flags of a request, decrypted for display.
     *
     * @return array{notes: list<array<string, mixed>>, extensions: list<array<string, mixed>>, flags: list<array<string, mixed>>}
     */
    public function activity(string $requestId): array
    {
        return [
            'notes' => array_map(fn (array $n): array => [
                'note' => $this->crypto->decrypt((string) $n['note_encrypted']),
                'author_name' => (string) $n['author_name'],
                'author_role' => (string) $n['author_role'],
                'created_at' => (string) $n['created_at'],
            ], $this->cases->notes($requestId)),
            'extensions' => array_map(fn (array $e): array => [
                'requested_expires_at' => (string) $e['requested_expires_at'],
                'reason' => $this->crypto->decrypt((string) $e['reason_encrypted']),
                'status' => (string) $e['status'],
                'requested_by_name' => (string) $e['requested_by_name'],
                'decided_by_name' => $e['decided_by_name'],
                'decided_at' => $e['decided_at'],
                'decision_note' => $this->crypto->decryptNullable($e['decision_note_encrypted']),
                'created_at' => (string) $e['created_at'],
            ], $this->requests->extensions($requestId)),
            'flags' => array_map(fn (array $f): array => [
                'id' => (string) $f['id'],
                'flag_type' => (string) $f['flag_type'],
                'note' => $this->crypto->decrypt((string) $f['note_encrypted']),
                'status' => (string) $f['status'],
                'raised_by_name' => (string) $f['raised_by_name'],
                'resolved_by_name' => $f['resolved_by_name'],
                'resolved_at' => $f['resolved_at'],
                'created_at' => (string) $f['created_at'],
            ], $this->cases->flags($requestId)),
        ];
    }

    /**
     * Whether an expiry falls within the "expiring soon" window.
     */
    public function expiresSoon(mixed $expiresAt): bool
    {
        if ($expiresAt === null) {
            return false;
        }
        $expiry = new DateTimeImmutable((string) $expiresAt);

        return $expiry <= (new DateTimeImmutable())->modify('+' . self::EXPIRING_SOON_HOURS . ' hours');
    }

    /**
     * @return array<string, mixed>
     */
    private function supervisorDashboard(AuthUser $supervisor): array
    {
        $this->guard->authorize($supervisor, 'supervise', ['institution_id' => $supervisor->institutionId]);
        $institutionId = (string) $supervisor->institutionId;

        return $this->db->transaction(function () use ($supervisor, $institutionId): array {
            $pending = array_map($this->presentListRow(...), $this->requests->pendingForInstitution($institutionId));
            $grants = array_map($this->presentListRow(...), $this->requests->activeForInstitution($institutionId));
            $approvals = count($this->requests->pendingSubjectsForInstitution($institutionId))
                + count($this->requests->pendingExtensionsForInstitution($institutionId));
            $flags = $this->cases->openFlagsForInstitution($institutionId);
            $this->audit->record('zrp.dashboard.view', context: ['role' => 'supervisor', 'pending' => count($pending), 'active' => count($grants)]);

            return [
                'role' => 'supervisor',
                'pending' => array_slice($pending, 0, 5),
                'pending_count' => count($pending),
                'grant_count' => count($grants),
                'grants' => $grants,
                'expiring' => array_values(array_filter($grants, fn (array $r): bool => $this->expiresSoon($r['expires_at']))),
                'approval_count' => $approvals,
                'flag_count' => count($flags),
                'urgent_flag_count' => count(array_filter($flags, static fn (array $f): bool => $f['flag_type'] === 'urgent')),
                'generated_at' => date('Y-m-d H:i:s'),
            ];
        });
    }

    /**
     * Everything the detail and review screens show, plus which actions the user may take.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function detail(AuthUser $user, array $row): array
    {
        $id = (string) $row['id'];
        $status = $this->displayStatus($row);
        // Once access has ended (revoked, expired or closed) nobody can decide a subject
        // addition or extension that was still waiting: show it as lapsed, not as pending.
        $ended = !$this->isOpen($row);
        $subjects = [];
        foreach ($this->requests->subjects($id) as $index => $subject) {
            $subjects[] = self::lapseIfEnded($this->presentSubject($subject, $index), $ended);
        }
        $activity = $this->activity($id);
        $activity['extensions'] = array_map(static fn (array $e): array => self::lapseIfEnded($e, $ended), $activity['extensions']);
        $isSupervisor = $user->isInstitution(AuthUser::INSTITUTION_SUPERVISOR);
        $trail = array_map(function (array $entry): array {
            $context = json_decode((string) ($entry['context'] ?? ''), true);
            $context = is_array($context) ? $context : [];

            return [
                'created_at' => (string) $entry['created_at'],
                'action' => self::ACTION_LABELS[$entry['action']] ?? (string) $entry['action'],
                'actor' => $entry['actor_name'] ?? ($entry['actor_role'] === 'system' ? 'System (scheduled job)' : 'Unknown'),
                'outcome' => (string) $entry['outcome'],
                'detail' => isset($context['decision']) || isset($context['reason']) || isset($context['step'])
                    ? (string) ($context['decision'] ?? $context['reason'] ?? $context['step'])
                    : null,
            ];
        }, $this->auditLogs->forSubject(self::AUDIT_SUBJECT, $id));

        return [
            'chain' => $this->chain->panel($user, $row, $status),
            'request' => $this->presentRequest($row),
            'subjects' => $subjects,
            'trail' => $trail,
            'docket_matches' => $isSupervisor
                ? $this->requests->countByDocketHash((string) $row['institution_id'], (string) $row['docket_reference_hash'], $id)
                : null,
            'can' => [
                'decide' => $status === 'pending' && $this->guard->can($user, 'decide', $row),
                'revoke' => $status === 'approved' && $this->guard->can($user, 'revoke', $row),
                'note' => $this->isOpen($row) && $this->guard->can($user, 'note', $row),
                'access' => $status === 'approved' && $this->guard->can($user, 'access', $row),
                'flag' => $this->isOpen($row) && $this->guard->can($user, 'manage', $row),
            ],
            'max_days' => $this->maxAccessDays(),
            'viewed_at' => date('Y-m-d H:i:s'),
        ] + $activity;
    }

    /**
     * A presented subject or extension with status `lapsed` when it was still pending but the
     * grant it belonged to has ended.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function lapseIfEnded(array $item, bool $ended): array
    {
        if ($ended && $item['status'] === 'pending') {
            $item['status'] = 'lapsed';
        }

        return $item;
    }

    /**
     * Subjects from the form rows subject_<n>_type / _identifier / _label.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return list<array<string, mixed>>
     */
    private function subjectsFrom(array $input, array &$errors): array
    {
        $subjects = [];
        $seen = [];
        for ($n = 1; $n <= self::FORM_SUBJECT_ROWS; $n++) {
            $field = "subject_{$n}_identifier";
            $identifier = trim((string) ($input[$field] ?? ''));
            $label = trim((string) ($input["subject_{$n}_label"] ?? ''));
            if ($identifier === '') {
                if ($label !== '') {
                    $errors[$field][] = "Subject {$n}: enter the national ID or passport number.";
                }
                continue;
            }
            $type = (string) ($input["subject_{$n}_type"] ?? 'national_id');
            $error = $this->subjectIdentifierError($type, $identifier);
            if ($error !== null) {
                $errors[$field][] = "Subject {$n}: {$error}";
                continue;
            }
            $resolved = $this->resolveSubject($type, $identifier);
            $key = (string) ($resolved['national_id_hash'] ?? $resolved['passport_hash']);
            if (isset($seen[$key])) {
                $errors[$field][] = "Subject {$n} is the same person as an earlier subject.";
                continue;
            }
            $seen[$key] = true;
            $subjects[] = $resolved + ['label' => $label];
        }
        if ($subjects === [] && !isset($errors['subject_1_identifier'])) {
            $errors['subject_1_identifier'][] = 'Name at least one subject by national ID or passport number.';
        }

        return $subjects;
    }

    private function newReference(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $reference = Reference::yearly('IA');
            if (!$this->requests->referenceExists($reference)) {
                return $reference;
            }
        }
        throw new \RuntimeException('Could not allocate a unique request reference.');
    }

    /**
     * Collapse whitespace (and uppercase, for docket numbers) before storing free text.
     */
    private static function cleanText(string $value, bool $upper): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $upper ? mb_strtoupper($value) : $value;
    }
}
