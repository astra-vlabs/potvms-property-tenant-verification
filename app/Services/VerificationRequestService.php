<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Reference;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\CertificateRepository;
use App\Repositories\TenantProfileRepository;
use App\Repositories\VerificationRequestRepository;
use App\Services\Chain\CertificateAnchoring;
use App\Services\Chain\IntegrityPanelService;
use App\Services\Guards\VerificationRequestGuard;

/**
 * Certificate (verification) requests: the tenant asks, the platform administrator decides (§5.6, §6.1).
 *
 * Request lifecycle:
 *
 *   requested ──► under_review ──► approved (certificate issued atomically)
 *       ▲              │
 *       │              ├──► rejected (with reason)
 *       └── respond ◄──┴──► more_info_requested (with note)
 *
 * [Decision — blueprint silent] Approve, reject and "request more information" are only
 * possible from under_review: the administrator must open the review first, so every
 * decision has a recorded review start. The tenant's answer to a request for more
 * information sends the request back to `requested`.
 *
 * Eligibility (checked on request AND re-checked on approval, on a locked tenancy row):
 *   - the tenancy is active (both sides confirmed), has started (a start date in the future is
 *     not current residence) and its end date, if any, has not passed
 *   - the property is council-endorsed
 *   - the tenant's identity has been checked (trust tier is not 'pending')
 *   - on request only: no other open request exists for the same tenancy
 * [Decision] A tenancy may hold more than one valid certificate (early renewal, or a
 * different address-disclosure choice); all of them are revoked when the tenancy ends.
 */
final class VerificationRequestService
{
    /** Why a request or an approval was refused, as the tenant reads it. */
    public const TENANT_MESSAGES = [
        'tenancy_not_active' => 'A certificate can only be requested for an active tenancy (confirmed by both you and your landlord).',
        'tenancy_not_started' => 'This tenancy has not started yet. A certificate can be requested from its start date, once you live there.',
        'tenancy_end_passed' => 'The end date of this tenancy has passed, so a certificate cannot be issued on it.',
        'property_not_endorsed' => 'The property has not been endorsed by the council yet, so it cannot be the basis of a certificate.',
        'identity_pending' => 'Your identity must be checked before a certificate can be issued. Upload your national ID for review first.',
        'open_request_exists' => 'There is already an open certificate request for this tenancy.',
    ];

    /** The same rules as the administrator reads them on approval. */
    public const ADMIN_MESSAGES = [
        'tenancy_not_active' => 'Cannot approve: the tenancy is no longer active.',
        'tenancy_not_started' => 'Cannot approve: the tenancy has not started yet (its start date is in the future).',
        'tenancy_end_passed' => 'Cannot approve: the end date of the tenancy has passed.',
        'property_not_endorsed' => 'Cannot approve: the property is not council-endorsed.',
        'identity_pending' => "Cannot approve: the tenant's identity has not been checked.",
    ];

    /** Allowed transitions: action => [from statuses, to status, audit action]. */
    private const TRANSITIONS = [
        'review' => [['requested'], 'under_review', 'verification_request.review'],
        'approve' => [['under_review'], 'approved', 'verification_request.approve'],
        'reject' => [['under_review'], 'rejected', 'verification_request.reject'],
        'more_info' => [['under_review'], 'more_info_requested', 'verification_request.more_info'],
        'respond' => [['more_info_requested'], 'requested', 'verification_request.respond'],
    ];

    private const VERBS = [
        'review' => 'taken into review',
        'approve' => 'approved',
        'reject' => 'rejected',
        'more_info' => 'sent back for more information',
        'respond' => 'answered',
    ];

    private const QUEUE_FILTERS = [
        'open' => VerificationRequestRepository::OPEN_STATUSES,
        'requested' => ['requested'],
        'under_review' => ['under_review'],
        'more_info_requested' => ['more_info_requested'],
        'approved' => ['approved'],
        'rejected' => ['rejected'],
        'all' => ['requested', 'under_review', 'more_info_requested', 'approved', 'rejected'],
    ];

    private const PER_PAGE = 20;

    private const NOTE_LIMIT = 500;

    public function __construct(
        private readonly VerificationRequestRepository $requests,
        private readonly CertificateRepository $certificates,
        private readonly TenantProfileRepository $profiles,
        private readonly CertificateService $certificateService,
        private readonly VerificationRequestGuard $guard,
        private readonly Crypto $crypto,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly CertificateAnchoring $chain,
        private readonly IntegrityPanelService $integrity,
    ) {
    }

    /**
     * The tenant's active tenancies to choose from, and whether their identity is checked yet.
     *
     * @return array{has_profile: bool, identity_pending: bool, tenancies: list<array<string, mixed>>}
     */
    public function eligibleTenancies(AuthUser $user): array
    {
        return $this->db->transaction(function () use ($user): array {
            $profile = $this->profiles->findByUserId($user->id);
            if ($profile !== null) {
                $this->guard->authorize($user, 'create', ['tenant_user_id' => $profile['user_id']]);
            }
            $tenancies = $profile === null ? [] : $this->requests->activeTenanciesForProfile((string) $profile['id']);
            $this->audit->record(
                'verification_request.eligible_tenancies',
                $profile === null ? null : 'tenant_profile',
                $profile === null ? null : (string) $profile['id'],
                context: ['tenancies' => count($tenancies)],
            );

            return [
                'has_profile' => $profile !== null,
                'identity_pending' => $profile !== null && $profile['trust_tier'] === 'pending',
                'tenancies' => $tenancies,
            ];
        });
    }

    /**
     * Tenant submits a certificate request against one of their tenancies.
     *
     * @return array<string, mixed> the new request (id, reference, status)
     * @throws ValidationException when an eligibility rule refuses it (the refusal is audited)
     */
    public function submit(AuthUser $user, string $tenancyId, bool $discloseAddress, ?string $note): array
    {
        $outcome = $this->db->transaction(function () use ($user, $tenancyId, $discloseAddress, $note): array {
            $tenancy = $this->requests->tenancyForCertificate($tenancyId, true) ?? throw HttpException::notFound('Tenancy not found.');
            $this->guard->authorize($user, 'create', $tenancy);
            $problem = $this->eligibilityProblem($tenancy)
                ?? ($this->requests->hasOpenForTenancy($tenancyId) ? 'open_request_exists' : null);
            if ($problem !== null) {
                $this->audit->record('verification_request.create', 'tenancy', $tenancyId, Audit::OUTCOME_FAILED, context: ['reason' => $problem]);

                return ['error' => $problem];
            }

            $id = Uuid::v4();
            $row = [
                'id' => $id,
                'reference' => Reference::make('VR'),
                'tenancy_id' => $tenancyId,
                'tenant_profile_id' => (string) $tenancy['tenant_profile_id'],
                'requested_by' => $user->id,
                'disclose_address' => $discloseAddress ? 1 : 0,
                'tenant_note' => $note,
                'status' => 'requested',
            ];
            $this->requests->insert($row);
            $this->audit->record('verification_request.create', 'verification_request', $id, context: [
                'tenancy_id' => $tenancyId,
                'disclose_address' => $discloseAddress,
            ]);

            return ['request' => $row];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage('tenancy_id', self::TENANT_MESSAGES[$outcome['error']], '/tenant/certificates/new');
        }

        return $outcome['request'];
    }

    /**
     * One of the tenant's own requests (tenant workspace).
     *
     * @return array{request: array<string, mixed>, certificate: array<string, mixed>|null}
     */
    public function tenantRequest(AuthUser $user, string $id): array
    {
        return $this->db->transaction(function () use ($user, $id): array {
            $request = $this->requests->findDetailed($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($user, 'view', $request);
            $certificate = $this->certificates->findByRequest($id);
            $this->audit->record('verification_request.view', 'verification_request', $id, context: ['status' => $request['status']]);

            return ['request' => $this->strip($request), 'certificate' => $certificate === null ? null : $this->stripCertificate($certificate)];
        });
    }

    /**
     * Tenant answers a request for more information; the request goes back to `requested`.
     * The answer is appended to the tenant's note (latest text kept if the note is full).
     *
     * @return array<string, mixed> the request row after the change
     */
    public function respond(AuthUser $user, string $id, string $response): array
    {
        return $this->transition('respond', $user, $id, function (array $request) use ($response): array {
            return ['tenant_note' => $this->appendNote($request['tenant_note'] ?? null, $response)];
        });
    }

    /**
     * Administrator queue, filtered by status ("open" = still waiting for someone).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, status: string}
     */
    public function queue(AuthUser $admin, string $filter, int $page): array
    {
        $this->guard->authorize($admin, 'list', []);
        $statuses = self::QUEUE_FILTERS[$filter] ?? self::QUEUE_FILTERS['open'];
        $page = max(1, $page);

        return $this->db->transaction(function () use ($filter, $statuses, $page): array {
            $rows = $this->requests->queue($statuses, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $total = $this->requests->countQueue($statuses);
            $this->audit->record('verification_request.list', context: ['filter' => $filter, 'page' => $page, 'count' => count($rows)]);

            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => self::PER_PAGE, 'status' => $filter];
        });
    }

    /**
     * Everything the administrator needs to decide a request: holder, tenancy, property,
     * eligibility checklist, supporting documents and the issued certificate (if any).
     *
     * @return array{request: array<string, mixed>, eligibility: list<array{label: string, ok: bool}>,
     *     documents: list<array<string, mixed>>, certificate: array<string, mixed>|null, actions: list<string>}
     */
    public function adminDetail(AuthUser $admin, string $id): array
    {
        $detail = $this->db->transaction(function () use ($admin, $id): array {
            $request = $this->requests->findDetailed($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($admin, 'view', $request);
            $tenancy = $this->requests->tenancyForCertificate((string) $request['tenancy_id']) ?? [];
            $documents = $this->requests->supportingDocuments($id, (string) $request['tenant_profile_id'], (string) $request['tenancy_id']);
            $certificate = $this->certificates->findByRequest($id);
            $this->audit->record('verification_request.view', 'verification_request', $id, context: [
                'status' => $request['status'],
                'documents' => count($documents),
            ]);

            $view = $this->strip($request);
            $view['tenant_name'] = $this->crypto->decrypt((string) $request['full_name_encrypted']);
            $view['address'] = $this->certificateService->propertyAddress($request);

            return [
                'request' => $view,
                'eligibility' => $this->checklist($tenancy),
                'documents' => $documents,
                'certificate' => $certificate === null ? null : $this->adminCertificate($certificate),
                'actions' => $this->actionsFor((string) $request['status']),
            ];
        });
        // integrity-viz: the certificate's tamper-detection panel (null while the layer is off or it was never anchored).
        $detail['integrityPanel'] = $detail['certificate'] === null
            ? null
            : $this->integrity->embed($admin, 'certificate', (string) $detail['certificate']['id']);

        return $detail;
    }

    /**
     * requested → under_review.
     *
     * @return array<string, mixed>
     */
    public function startReview(AuthUser $admin, string $id): array
    {
        return $this->transition('review', $admin, $id, static fn (): array => []);
    }

    /**
     * under_review → approved, and issue the certificate in the same transaction. Every
     * eligibility rule is re-checked on the locked tenancy first; a failure is audited.
     *
     * @return array{request: array<string, mixed>, certificate: array<string, mixed>}
     */
    public function approve(AuthUser $admin, string $id): array
    {
        $outcome = $this->db->transaction(function () use ($admin, $id): array {
            $request = $this->requests->findForUpdate($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($admin, 'decide', $request);
            [$from, $to, $action] = self::TRANSITIONS['approve'];
            if (!in_array($request['status'], $from, true)) {
                $this->audit->record($action, 'verification_request', $id, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'invalid_transition',
                    'status' => $request['status'],
                ]);

                return ['error' => $this->transitionMessage('approve', (string) $request['status'])];
            }
            $tenancy = $this->requests->tenancyForCertificate((string) $request['tenancy_id'], true);
            $problem = $tenancy === null ? 'tenancy_not_active' : $this->eligibilityProblem($tenancy);
            if ($problem !== null || $tenancy === null) {
                $this->audit->record($action, 'verification_request', $id, Audit::OUTCOME_FAILED, context: ['reason' => $problem]);

                return ['error' => self::ADMIN_MESSAGES[$problem ?? 'tenancy_not_active']];
            }

            $this->requests->update($id, [
                'status' => $to,
                'decided_by' => $admin->id,
                'decided_at' => date('Y-m-d H:i:s'),
                'decision_reason' => null,
            ]);
            $certificate = $this->certificateService->issueForRequest($admin, $request, $tenancy);
            $this->audit->record($action, 'verification_request', $id, context: [
                'from' => $request['status'],
                'to' => $to,
                'certificate_id' => (string) $certificate['id'],
            ]);

            return ['request' => $this->requests->findForUpdate($id) ?? $request, 'certificate' => $certificate];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage('status', (string) $outcome['error'], '/admin/verification-requests/' . $id);
        }

        return ['request' => $outcome['request'], 'certificate' => $outcome['certificate']];
    }

    /**
     * under_review → rejected, with the reason shown to the tenant.
     *
     * @return array<string, mixed>
     */
    public function reject(AuthUser $admin, string $id, string $reason): array
    {
        return $this->transition('reject', $admin, $id, static fn (): array => [
            'decided_by' => $admin->id,
            'decided_at' => date('Y-m-d H:i:s'),
            'decision_reason' => $reason,
        ]);
    }

    /**
     * under_review → more_info_requested, with a note telling the tenant what is missing.
     *
     * @return array<string, mixed>
     */
    public function requestMoreInfo(AuthUser $admin, string $id, string $note): array
    {
        return $this->transition('more_info', $admin, $id, static fn (): array => [
            'decided_by' => $admin->id,
            'decided_at' => date('Y-m-d H:i:s'),
            'decision_reason' => $note,
        ]);
    }

    /**
     * Apply one lifecycle transition under a row lock, audited; a transition that is not
     * allowed from the current status is refused and the refusal audited.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $changes extra column changes
     * @return array<string, mixed> the request row after the change
     */
    private function transition(string $name, AuthUser $user, string $id, callable $changes): array
    {
        [$from, $to, $action] = self::TRANSITIONS[$name];
        $ability = $name === 'respond' ? 'respond' : ($name === 'review' ? 'review' : 'decide');

        $outcome = $this->db->transaction(function () use ($name, $user, $id, $changes, $from, $to, $action, $ability): array {
            $request = $this->requests->findForUpdate($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($user, $ability, $request);
            if (!in_array($request['status'], $from, true)) {
                $this->audit->record($action, 'verification_request', $id, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'invalid_transition',
                    'status' => $request['status'],
                ]);

                return ['error' => $this->transitionMessage($name, (string) $request['status'])];
            }
            $this->requests->update($id, ['status' => $to] + $changes($request));
            $this->audit->record($action, 'verification_request', $id, context: ['from' => $request['status'], 'to' => $to]);

            return ['request' => $this->requests->findForUpdate($id) ?? $request];
        });
        if (isset($outcome['error'])) {
            $back = $name === 'respond' ? '/tenant/certificates/requests/' . $id : '/admin/verification-requests/' . $id;
            throw ValidationException::withMessage('status', (string) $outcome['error'], $back);
        }

        return $outcome['request'];
    }

    /**
     * First eligibility rule a tenancy fails, or null when a certificate may be issued on it.
     *
     * @param array<string, mixed> $tenancy row from VerificationRequestRepository::tenancyForCertificate
     */
    private function eligibilityProblem(array $tenancy): ?string
    {
        foreach ($this->checks($tenancy) as $code => $ok) {
            if (!$ok) {
                return $code;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $tenancy
     * @return array<string, bool> rule code => passes
     */
    private function checks(array $tenancy): array
    {
        return [
            'tenancy_not_active' => ($tenancy['status'] ?? null) === 'active',
            'tenancy_not_started' => $tenancy !== [] && (int) ($tenancy['start_date_future'] ?? 0) === 0,
            'tenancy_end_passed' => $tenancy !== [] && (int) ($tenancy['end_date_passed'] ?? 0) === 0,
            'property_not_endorsed' => ($tenancy['endorsement_status'] ?? null) === 'endorsed',
            'identity_pending' => isset($tenancy['trust_tier']) && $tenancy['trust_tier'] !== 'pending',
        ];
    }

    /**
     * The eligibility rules as a checklist for the administrator.
     *
     * @param array<string, mixed> $tenancy
     * @return list<array{label: string, ok: bool}>
     */
    private function checklist(array $tenancy): array
    {
        $labels = [
            'tenancy_not_active' => 'Tenancy is active (confirmed by landlord and tenant)',
            'tenancy_not_started' => 'Tenancy has started (start date is not in the future)',
            'tenancy_end_passed' => 'Tenancy end date has not passed',
            'property_not_endorsed' => 'Property is council-endorsed',
            'identity_pending' => "Tenant's identity has been checked",
        ];
        $list = [];
        foreach ($this->checks($tenancy) as $code => $ok) {
            $list[] = ['label' => $labels[$code], 'ok' => $ok];
        }

        return $list;
    }

    /**
     * @return list<string>
     */
    private function actionsFor(string $status): array
    {
        $actions = [];
        foreach (self::TRANSITIONS as $name => [$from]) {
            if ($name !== 'respond' && in_array($status, $from, true)) {
                $actions[] = $name;
            }
        }

        return $actions;
    }

    private function transitionMessage(string $name, string $status): string
    {
        return 'This request is ' . strtolower(label($status)) . ' and cannot be ' . self::VERBS[$name] . ' now.';
    }

    private function appendNote(?string $existing, string $response): string
    {
        $combined = ($existing === null || $existing === '' ? '' : $existing . "\n\n") . 'Response: ' . $response;
        if (mb_strlen($combined) <= self::NOTE_LIMIT) {
            return $combined;
        }

        return '…' . mb_substr($combined, -(self::NOTE_LIMIT - 1));
    }

    /**
     * Remove encrypted columns before a row reaches a view.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function strip(array $row): array
    {
        unset($row['full_name_encrypted'], $row['address_encrypted']);

        return $row;
    }

    /**
     * @param array<string, mixed> $certificate
     * @return array<string, mixed>
     */
    private function stripCertificate(array $certificate): array
    {
        return CertificateService::withoutSecrets($certificate);
    }

    /**
     * The issued certificate as the administrator sees it: what it certified at issue (frozen
     * holder name, address and city), which may differ from the current property and profile.
     *
     * @param array<string, mixed> $certificate
     * @return array<string, mixed>
     */
    private function adminCertificate(array $certificate): array
    {
        $details = $this->certificateService->certifiedDetails($certificate);

        return $this->stripCertificate($certificate) + [
            'holder_name' => $details['holder_name'],
            'certified_address' => $this->certificateService->certifiedAddress($certificate),
            'certified_city' => $details['city'],
            // Its newest chain write while the chain layer is on (queued, sent, anchored or refused), else null.
            'chain' => $this->chain->statusFor((string) $certificate['id']),
            // …and that write's live Transaction Lifecycle Indicator (Path B: POTVMS signs; the page follows it, §20).
            'chain_action' => $this->chain->lifecycle((string) $certificate['id']),
        ];
    }
}
