<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\IdentityChangeRequestRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\Guards\TenantProfileGuard;

/**
 * Administrator identity review (FR5, §5.4): checking a pending identity against the uploaded
 * document, deciding identity conflicts and deciding identity change requests.
 *
 * - The queue lists pending identities of accounts that have finished registration (a
 *   self-registration that has not confirmed its email is left out: nobody has shown they own
 *   it, and the purge job deletes it if they never do). Open identity conflicts come first.
 * - Mark identity checked: pending → identity_checked (identity_checked_by/at). If the tenant
 *   already has an active tenancy the profile goes straight to tenancy_confirmed, because both
 *   tier conditions already hold. In the same transaction, landlord invitations waiting for the
 *   profile's national ID are linked to it (TenancyService::linkInvitesForNewTenant): this is
 *   the only place a new registration receives them. Refused while the account has not
 *   confirmed its email, and while an identity conflict is open or rejected.
 * - Reject: the profile stays pending and the note is stored for the tenant to read. Notes are
 *   free text, so the audit log records only their length and keyed digest.
 * - Identity conflicts (RegistrationService case b): a registration whose identity number was
 *   already held is accepted with the number as a claim (claimed_identity_hash), and nothing
 *   the registrant sees differs from any other registration until the administrator decides
 *   here. The review page shows an "Identity conflict" panel: the claimed number masked, the
 *   holder profile's TVMS reference, both accounts' registration dates and trust tiers, and both
 *   profiles' uploaded documents. Two decisions:
 *     (i)  reject the claim — status 'rejected', the tenant's profile shows CONFLICT_NOTE and
 *          the registrant is emailed that the identity could not be confirmed because the
 *          number is registered to another account (nothing about that account); audited
 *          identity.conflict_reject;
 *     (ii) resolve it for the registrant — only once no other profile holds the number (the
 *          holder was an unconfirmed registration that has been purged, or an approved change
 *          request replaced its number): the claimed hash moves into national_id_hash /
 *          passport_hash (the unique key still refuses a clash), status 'resolved', and the
 *          normal identity check can follow; audited identity.conflict_resolve.
 *   An approved change of the claimed field withdraws the claim (the conflict is resolved: the
 *   profile no longer claims that number).
 * - [Decision] The queue shows identity numbers masked (last 3 characters); the single-profile
 *   review page shows the full number, because the administrator's task is to compare it with
 *   the document. That page is audited as identity.review.view.
 * - Change requests: approval re-encrypts and re-hashes the field after a duplicate-hash check;
 *   [Decision] the trust tier is kept (the administrator reviewed the evidence), and a newly
 *   set national ID of an identity that is already checked is linked to invitations waiting for
 *   it (a pending identity gets them when it is checked).
 * - [Decision] The tenant is never told at submission that a proposed identity number belongs
 *   to another profile (that would be an existence oracle). The administrator's change page
 *   flags the clash (identity_in_use), approval is refused with that reason, and the reject
 *   form is pre-filled with IN_USE_NOTE, a neutral note that reveals nothing about the other
 *   profile.
 */
final class IdentityReviewService
{
    public const PER_PAGE = 25;

    /** Neutral note suggested when a proposed identity number is held by another profile. */
    public const IN_USE_NOTE = 'This change could not be approved from the details provided. '
        . 'Contact the platform administrator with your identity document if you need help.';

    /** Note the tenant sees on their profile once an identity-conflict claim is rejected. */
    public const CONFLICT_NOTE = 'We could not confirm your identity: the identity number on your profile is registered to '
        . 'another POTVMS account. If the number is yours, contact the platform administrator with your identity document.';

    public const CONFLICT_OPEN = 'open';
    public const CONFLICT_REJECTED = 'rejected';
    public const CONFLICT_RESOLVED = 'resolved';

    private const QUEUE = '/admin/identity';

    public function __construct(
        private readonly TenantProfileRepository $profiles,
        private readonly IdentityChangeRequestRepository $changes,
        private readonly TenancyService $tenancies,
        private readonly TenantProfileGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly HouseholdLifecycleService $households,
        private readonly HouseholdPanelService $householdPanel,
    ) {
    }

    /**
     * Pending identity checks (masked; open conflicts first) and pending change requests.
     * Audited as identity.queue.view.
     *
     * @return array{profiles: list<array<string, mixed>>, total: int, openConflicts: int, page: int, perPage: int,
     *     changes: list<array<string, mixed>>}
     */
    public function queue(AuthUser $admin, int $page): array
    {
        $page = max(1, $page);
        $this->guard->authorize($admin, 'review', []);

        return $this->db->transaction(function () use ($admin, $page): array {
            $rows = $this->profiles->pendingIdentityQueue(self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $profiles = [];
            foreach ($rows as $row) {
                $this->guard->authorize($admin, 'review', $row);
                $profiles[] = [
                    'id' => $row['id'],
                    'tvms_reference' => $row['tvms_reference'],
                    'full_name' => $this->crypto->decrypt((string) $row['full_name_encrypted']),
                    'id_type' => $row['national_id_encrypted'] !== null ? 'National ID' : 'Passport',
                    'id_masked' => TenantProfileService::mask($this->crypto->decryptNullable(
                        $row['national_id_encrypted'] !== null ? (string) $row['national_id_encrypted'] : (string) $row['passport_encrypted'],
                    )),
                    'document_count' => (int) $row['document_count'],
                    'review_note' => $row['identity_review_note'],
                    'conflict' => $row['identity_conflict_status'],
                    'created_at' => $row['created_at'],
                ];
            }
            $changes = $this->changes->pendingQueue(100);
            $total = $this->profiles->countPendingIdentity();
            $openConflicts = $this->profiles->countOpenConflicts();
            $this->audit->record('identity.queue.view', context: [
                'profiles' => count($profiles),
                'changes' => count($changes),
                'open_conflicts' => $openConflicts,
                'page' => $page,
            ]);

            return [
                'profiles' => $profiles,
                'total' => $total,
                'openConflicts' => $openConflicts,
                'page' => $page,
                'perPage' => self::PER_PAGE,
                'changes' => $changes,
            ];
        });
    }

    /**
     * One profile for review: decrypted identity, uploaded identity documents, tenancy state and,
     * when there is one, the identity conflict. Audited as identity.review.view.
     *
     * @return array<string, mixed>
     */
    public function show(AuthUser $admin, string $profileId): array
    {
        $profile = $this->profiles->findWithAccount($profileId) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'review', $profile);

        return $this->db->transaction(function () use ($admin, $profile, $profileId): array {
            $documents = $this->profiles->identityDocuments($profileId);
            $conflict = $this->conflictView($profile);
            $household = $this->householdPanel->forAdmin($admin, $profileId);
            $this->audit->record('identity.review.view', 'tenant_profile', $profileId, context: array_filter([
                'documents' => count($documents),
                'identity_conflict' => $conflict['status'] ?? null,
                'household_id' => $household['household_id'],
            ], static fn (mixed $v): bool => $v !== null));

            return [
                'id' => $profileId,
                'tvms_reference' => $profile['tvms_reference'],
                'display_name' => $profile['display_name'],
                'identifier' => $profile['identifier'],
                'account_status' => $profile['account_status'],
                'account_created_at' => $profile['account_created_at'],
                'awaiting_email' => self::awaitingEmail($profile),
                'full_name' => $this->crypto->decrypt((string) $profile['full_name_encrypted']),
                'national_id' => $this->crypto->decryptNullable($this->nullableString($profile['national_id_encrypted'])),
                'passport' => $this->crypto->decryptNullable($this->nullableString($profile['passport_encrypted'])),
                'trust_tier' => $profile['trust_tier'],
                'identity_checked_at' => $profile['identity_checked_at'],
                'identity_review_note' => $profile['identity_review_note'],
                'identity_reviewed_at' => $profile['identity_reviewed_at'],
                'created_at' => $profile['created_at'],
                'has_active_tenancy' => $this->profiles->hasActiveTenancy($profileId),
                'documents' => $documents,
                'requests' => $this->changes->forProfile($profileId),
                'conflict' => $conflict,
                'household' => $household,
            ];
        });
    }

    /**
     * Mark a pending identity as checked and link the landlord invitations waiting for its
     * national ID, in one transaction. Returns the new trust tier.
     */
    public function markChecked(AuthUser $admin, string $profileId): string
    {
        $profile = $this->profiles->findWithAccount($profileId) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'review', $profile);
        $back = self::QUEUE . '/' . $profileId;

        return $this->db->transaction(function () use ($admin, $profileId, $profile, $back): string {
            $locked = $this->profiles->findForUpdate($profileId) ?? throw HttpException::notFound();
            if ($locked['trust_tier'] !== 'pending') {
                throw ValidationException::withMessage(
                    'identity',
                    'This identity has already been checked (' . str_replace('_', ' ', (string) $locked['trust_tier']) . ').',
                    $back,
                );
            }
            if (self::awaitingEmail($profile)) {
                throw ValidationException::withMessage(
                    'identity',
                    'Not checked: this account has not confirmed its email address yet.',
                    $back,
                );
            }
            if (in_array($locked['identity_conflict_status'], [self::CONFLICT_OPEN, self::CONFLICT_REJECTED], true)) {
                throw ValidationException::withMessage(
                    'identity',
                    'Not checked: this registration has an identity conflict. Reject the claim, or resolve it for the '
                    . 'registrant once no other profile holds the number.',
                    $back,
                );
            }
            $tier = $this->profiles->hasActiveTenancy($profileId) ? 'tenancy_confirmed' : 'identity_checked';
            $this->profiles->markIdentityChecked($profileId, $tier, $admin->id);
            $linked = $locked['national_id_hash'] !== null
                ? $this->tenancies->linkInvitesForNewTenant($profileId, (string) $locked['national_id_hash'])
                : 0;
            // People a head of household registered with this identity number now see their membership.
            $this->households->linkCheckedProfile($profileId, $locked['national_id_hash'] ?? null, $locked['passport_hash'] ?? null);
            $this->audit->record('identity.review.approve', 'tenant_profile', $profileId, context: [
                'from' => 'pending',
                'to' => $tier,
                'invites_linked' => $linked,
            ]);

            return $tier;
        });
    }

    /**
     * Record that the identity could not be confirmed; the profile stays pending.
     */
    public function reject(AuthUser $admin, string $profileId, string $note): void
    {
        $profile = $this->profiles->find($profileId) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'review', $profile);

        $this->db->transaction(function () use ($profileId, $note): void {
            $profile = $this->profiles->findForUpdate($profileId) ?? throw HttpException::notFound();
            if ($profile['trust_tier'] !== 'pending') {
                throw ValidationException::withMessage('note', 'Only a pending identity can be sent back.', self::QUEUE . '/' . $profileId);
            }
            $note = mb_substr($note, 0, 255);
            $this->profiles->recordReviewNote($profileId, $note);
            $this->audit->record(
                'identity.review.reject',
                'tenant_profile',
                $profileId,
                context: ['tier' => 'pending'] + $this->reasonContext($note),
            );
        });
    }

    /**
     * Reject an open identity-conflict claim: status 'rejected', CONFLICT_NOTE on the tenant's
     * profile, audited identity.conflict_reject; then (after commit) email the registrant that
     * the identity could not be confirmed. Returns the Mailer status of that email, or
     * 'no_email' when the account signs in with something other than an email address.
     */
    public function rejectConflict(AuthUser $admin, string $profileId): string
    {
        $profile = $this->profiles->findWithAccount($profileId) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'review', $profile);
        $back = self::QUEUE . '/' . $profileId;

        $this->db->transaction(function () use ($profileId, $back): void {
            $locked = $this->profiles->findForUpdate($profileId) ?? throw HttpException::notFound();
            if ($locked['identity_conflict_status'] !== self::CONFLICT_OPEN) {
                throw ValidationException::withMessage('conflict', 'Only an open identity conflict can be rejected.', $back);
            }
            $this->profiles->setConflictStatus($profileId, self::CONFLICT_REJECTED);
            $this->profiles->recordReviewNote($profileId, self::CONFLICT_NOTE);
            $this->audit->record('identity.conflict_reject', 'tenant_profile', $profileId, context: [
                'conflict_profile_id' => $locked['identity_conflict_profile_id'],
                'kind' => $locked['claimed_identity_kind'],
                'from' => self::CONFLICT_OPEN,
                'to' => self::CONFLICT_REJECTED,
            ]);
        });

        $address = RegistrationService::normaliseEmail((string) $profile['identifier']);
        if ($address === null) {
            return 'no_email';
        }

        return $this->mailer->sendTemplate(
            $address,
            'We could not confirm your identity on POTVMS',
            'Your identity could not be confirmed',
            [
                'An administrator has reviewed the identity details of your POTVMS tenant account (reference '
                . $profile['tvms_reference'] . '). We could not confirm them: the identity number you registered is '
                . 'already registered to another POTVMS account.',
                'Your account stays at trust tier "pending", so it cannot be used to confirm a tenancy or to obtain a '
                . 'proof of residence certificate.',
                'If the number is yours, contact the platform administrator by replying to this email. Do not send your '
                . 'identity number or a copy of your document by email: the administrator will arrange to see your '
                . 'identity document.',
            ],
            $this->absoluteUrl('/login'),
            'Sign in',
        );
    }

    /**
     * Resolve an identity-conflict claim for the registrant — only when no other profile holds
     * the number any more: the claimed hash becomes the profile's national_id_hash /
     * passport_hash and the conflict is 'resolved' (the identity check can then proceed).
     * Audited identity.conflict_resolve.
     */
    public function resolveConflict(AuthUser $admin, string $profileId): void
    {
        $profile = $this->profiles->find($profileId) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'review', $profile);
        $back = self::QUEUE . '/' . $profileId;

        $this->db->transaction(function () use ($profileId, $back): void {
            $locked = $this->profiles->findForUpdate($profileId) ?? throw HttpException::notFound();
            $status = $locked['identity_conflict_status'];
            if (!in_array($status, [self::CONFLICT_OPEN, self::CONFLICT_REJECTED], true) || $locked['claimed_identity_hash'] === null) {
                throw ValidationException::withMessage('conflict', 'This profile has no identity conflict to resolve.', $back);
            }
            $kind = (string) $locked['claimed_identity_kind'];
            $holder = $this->profiles->findHolderOfIdentity($kind, (string) $locked['claimed_identity_hash']);
            $refusal = static fn (string $reference): ValidationException => ValidationException::withMessage(
                'conflict',
                "Not resolved: profile {$reference} still holds this identity number. A conflict can be resolved for the "
                . 'registrant only once no other profile holds the number; otherwise reject the claim.',
                $back,
            );
            if ($holder !== null) {
                throw $refusal((string) $holder['tvms_reference']);
            }
            try {
                $this->profiles->moveClaimToIdentity($profileId, $kind);
            } catch (\PDOException $e) {
                // Another profile took the number between the check and the move.
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                throw $refusal('another');
            }
            if ($locked['identity_review_note'] === self::CONFLICT_NOTE) {
                $this->profiles->clearReviewNote($profileId);
            }
            $conflictProfileId = $locked['identity_conflict_profile_id'];
            $this->audit->record('identity.conflict_resolve', 'tenant_profile', $profileId, context: [
                'conflict_profile_id' => $conflictProfileId,
                'kind' => $kind,
                'from' => $status,
                'to' => self::CONFLICT_RESOLVED,
                'holder_profile_exists' => $conflictProfileId !== null && $this->profiles->find((string) $conflictProfileId) !== null,
            ]);
        });
    }

    /**
     * One change request with the current and proposed values. Audited as identity.change.view.
     *
     * @return array<string, mixed>
     */
    public function showChange(AuthUser $admin, string $requestId): array
    {
        $request = $this->changes->find($requestId) ?? throw HttpException::notFound();
        $profile = $this->profiles->findWithAccount((string) $request['tenant_profile_id']) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'review', $profile);

        return $this->db->transaction(function () use ($request, $profile, $requestId): array {
            $column = $this->column((string) $request['field']);
            $documents = $this->profiles->identityDocuments((string) $profile['id']);
            $newValue = $this->crypto->decrypt((string) $request['new_value_encrypted']);
            $inUse = $request['status'] === 'pending'
                && $this->heldByAnotherProfile((string) $request['field'], $newValue, (string) $profile['id']);
            $this->audit->record('identity.change.view', 'identity_change_request', $requestId, context: ['identity_in_use' => $inUse]);

            return [
                'id' => $requestId,
                'profile_id' => $profile['id'],
                'tvms_reference' => $profile['tvms_reference'],
                'field' => $request['field'],
                'current_value' => $this->crypto->decryptNullable($this->nullableString($profile[$column . '_encrypted'])),
                'new_value' => $newValue,
                'identity_in_use' => $inUse,
                'reason' => $request['reason'],
                'status' => $request['status'],
                'review_note' => $request['review_note'],
                'reviewed_at' => $request['reviewed_at'],
                'created_at' => $request['created_at'],
                'trust_tier' => $profile['trust_tier'],
                'documents' => $documents,
            ];
        });
    }

    /**
     * Approve a change: re-encrypt and re-hash the field (refused if another profile holds the
     * new identity number). Audited as identity.change.approve.
     */
    public function approveChange(AuthUser $admin, string $requestId): void
    {
        [$request, $profile] = $this->loadChange($admin, $requestId);
        $back = self::QUEUE . '/changes/' . $requestId;

        $this->db->transaction(function () use ($admin, $request, $profile, $requestId, $back): void {
            $request = $this->changes->findForUpdate($requestId) ?? throw HttpException::notFound();
            $this->assertPending($request, $back);
            $profileId = (string) $profile['id'];
            $locked = $this->profiles->findForUpdate($profileId) ?? throw HttpException::notFound();
            $field = (string) $request['field'];
            $value = $this->crypto->decrypt((string) $request['new_value_encrypted']);
            $changes = [$this->column($field) . '_encrypted' => $this->crypto->encrypt($value)];
            $linked = 0;
            $claimWithdrawn = false;
            if ($field !== 'full_name') {
                if ($this->heldByAnotherProfile($field, $value, $profileId)) {
                    throw ValidationException::withMessage(
                        'decision',
                        'Not approved: another tenant profile already holds this identity number. Reject the request with the '
                        . 'suggested neutral note; do not tell the tenant that the number is registered elsewhere.',
                        $back,
                    );
                }
                $changes[$field . '_hash'] = $this->hasher->lookup($value, $this->kind($field));
            }
            $this->profiles->updateIdentity($profileId, $changes);
            if ($field !== 'full_name' && $locked['claimed_identity_hash'] !== null && $locked['claimed_identity_kind'] === $field) {
                // The claimed number is replaced: the profile no longer claims it.
                $this->profiles->withdrawClaim($profileId);
                $claimWithdrawn = true;
            }
            $this->changes->decide($requestId, 'approved', $admin->id, null);
            if ($field === 'national_id' && $locked['trust_tier'] !== 'pending') {
                $linked = $this->tenancies->linkInvitesForNewTenant($profileId, $changes['national_id_hash']);
            }
            if ($locked['trust_tier'] !== 'pending' && in_array($field, ['national_id', 'passport'], true)) {
                $this->households->linkCheckedProfile($profileId, $changes['national_id_hash'] ?? null, $changes['passport_hash'] ?? null);
            }
            $this->audit->record('identity.change.approve', 'identity_change_request', $requestId, context: [
                'tenant_profile_id' => $profileId,
                'field' => $field,
                'invites_linked' => $linked,
            ] + ($claimWithdrawn ? ['identity_conflict' => 'claim_withdrawn'] : []));
        });
    }

    /**
     * Reject a change request with a note for the tenant. Audited as identity.change.reject.
     */
    public function rejectChange(AuthUser $admin, string $requestId, string $note): void
    {
        [$request, $profile] = $this->loadChange($admin, $requestId);
        $back = self::QUEUE . '/changes/' . $requestId;

        $this->db->transaction(function () use ($admin, $profile, $requestId, $note, $back): void {
            $request = $this->changes->findForUpdate($requestId) ?? throw HttpException::notFound();
            $this->assertPending($request, $back);
            $note = mb_substr($note, 0, 255);
            $this->changes->decide($requestId, 'rejected', $admin->id, $note);
            $this->audit->record('identity.change.reject', 'identity_change_request', $requestId, context: [
                'tenant_profile_id' => $profile['id'],
                'field' => $request['field'],
            ] + $this->reasonContext($note));
        });
    }

    /**
     * Whether a profile's account is a self-registration that has not confirmed its email yet.
     *
     * @param array<string, mixed> $profile row from TenantProfileRepository::findWithAccount
     */
    private static function awaitingEmail(array $profile): bool
    {
        return $profile['account_status'] === 'pending' && $profile['account_email_verified_at'] === null;
    }

    /**
     * The identity-conflict panel of the review page, or null when the profile never had one.
     *
     * @param array<string, mixed> $profile row from TenantProfileRepository::findWithAccount
     * @return array<string, mixed>|null
     */
    private function conflictView(array $profile): ?array
    {
        $status = $profile['identity_conflict_status'];
        if ($status === null) {
            return null;
        }
        $kind = $profile['claimed_identity_kind'] === 'passport' ? 'passport' : 'national_id';
        $claimedHash = $this->nullableString($profile['claimed_identity_hash']);
        $holderId = $this->nullableString($profile['identity_conflict_profile_id']);
        $holder = $holderId !== null ? $this->profiles->findWithAccount($holderId) : null;
        $current = $claimedHash !== null ? $this->profiles->findHolderOfIdentity($kind, $claimedHash) : null;
        $holderHoldsIt = $holder !== null && $current !== null && $current['id'] === $holder['id'];

        return [
            'status' => $status,
            'kind' => $kind,
            'claimed_masked' => TenantProfileService::mask($this->crypto->decryptNullable($this->nullableString($profile[$kind . '_encrypted']))),
            'holder' => $holder === null ? null : [
                'id' => $holder['id'],
                'tvms_reference' => $holder['tvms_reference'],
                'trust_tier' => $holder['trust_tier'],
                'account_status' => $holder['account_status'],
                'awaiting_email' => self::awaitingEmail($holder),
                'registered_at' => $holder['created_at'],
                'holds_number' => $holderHoldsIt,
                'documents' => $this->profiles->identityDocuments((string) $holder['id']),
            ],
            'other_holder_reference' => $current !== null && !$holderHoldsIt ? $current['tvms_reference'] : null,
            'resolvable' => in_array($status, [self::CONFLICT_OPEN, self::CONFLICT_REJECTED], true)
                && $claimedHash !== null && $current === null,
        ];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function loadChange(AuthUser $admin, string $requestId): array
    {
        $request = $this->changes->find($requestId) ?? throw HttpException::notFound();
        $profile = $this->profiles->find((string) $request['tenant_profile_id']) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'review', $profile);

        return [$request, $profile];
    }

    /**
     * @param array<string, mixed> $request
     */
    private function assertPending(array $request, string $back): void
    {
        if ($request['status'] !== 'pending') {
            throw ValidationException::withMessage('decision', 'This request has already been decided.', $back);
        }
    }

    /**
     * Whether a profile other than $profileId already holds this national ID or passport number
     * (always false for a name change).
     */
    private function heldByAnotherProfile(string $field, string $value, string $profileId): bool
    {
        if ($field === 'full_name') {
            return false;
        }
        $hash = $this->hasher->lookup($value, $this->kind($field));

        return $field === 'national_id'
            ? $this->profiles->nationalIdHashTaken($hash, $profileId)
            : $this->profiles->passportHashTaken($hash, $profileId);
    }

    private function kind(string $field): string
    {
        return $field === 'national_id' ? Hasher::KIND_NATIONAL_ID : Hasher::KIND_PASSPORT;
    }

    /**
     * Audit context for an administrator's free-text note: its length and keyed digest, never
     * the text (the audit log is append-only and read by oversight auditors).
     *
     * @return array{reason_length: int, reason_digest: string}
     */
    private function reasonContext(string $text): array
    {
        return ['reason_length' => mb_strlen($text), 'reason_digest' => $this->hasher->digest(['reason' => $text])];
    }

    /**
     * Profile column prefix for a change-request field (full_name, national_id, passport).
     */
    private function column(string $field): string
    {
        return match ($field) {
            'full_name' => 'full_name',
            'national_id' => 'national_id',
            'passport' => 'passport',
            default => throw new \UnexpectedValueException('Unknown identity field.'),
        };
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private function absoluteUrl(string $path): string
    {
        return rtrim((string) $this->config->get('app.url', ''), '/') . $path;
    }
}
