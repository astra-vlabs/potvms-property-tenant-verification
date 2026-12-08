<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\RequestContext;
use App\Core\Uuid;
use App\Repositories\AuditLogRepository;

/**
 * The audit writer. Every significant action records who, on behalf of which institution,
 * what, why (purpose), a digest of what was searched, from where, and when.
 *
 * Call record() INSIDE the same Database::transaction() as the action it describes, so the
 * action cannot commit without its entry (POTVMS.md §5.13). Never put plaintext PII in
 * `context`: use subject IDs and Hasher::digest() for search terms.
 *
 * Action codes are dotted, lowercase: "<area>.<event>", e.g. auth.login, tenancy.create,
 * certificate.revoke, zrp.request.submit, verification.lookup, public_verify.lookup.
 */
final class Audit
{
    public const OUTCOME_SUCCESS = 'success';
    public const OUTCOME_DENIED = 'denied';
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_NO_MATCH = 'no_match';

    public function __construct(
        private readonly AuditLogRepository $logs,
        private readonly RequestContext $context,
    ) {
    }

    /**
     * Append an audit entry.
     *
     * @param array<string, scalar|null|array<mixed>> $context non-PII details (IDs, statuses, counts)
     * @param string|null $actorUserId override the actor (e.g. a failed login has no session user)
     * @param bool $anonymous record no network identity (IP, user agent) — for public certificate
     *                        verification, which §5.8 logs "hashed token only, no requester identity"
     */
    public function record(
        string $action,
        ?string $subjectType = null,
        ?string $subjectId = null,
        string $outcome = self::OUTCOME_SUCCESS,
        ?string $purpose = null,
        ?string $queryDigest = null,
        array $context = [],
        ?string $actorUserId = null,
        bool $anonymous = false,
    ): void {
        $user = $this->context->user();
        $this->logs->insert([
            'id' => Uuid::v4(),
            'actor_user_id' => $actorUserId ?? $user?->id,
            'actor_institution_id' => $actorUserId === null ? $user?->institutionId : null,
            'actor_role' => $actorUserId === null ? ($user?->roleKey() ?? ($this->context->channel() === 'cli' ? 'system' : 'anonymous')) : null,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'outcome' => $outcome,
            'purpose' => $purpose !== null ? mb_substr($purpose, 0, 255) : null,
            'query_digest' => $queryDigest,
            'ip_address' => $anonymous ? null : $this->context->ip(),
            'user_agent' => $anonymous ? null : $this->context->userAgent(),
            'context' => $context === [] ? null : json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }
}
