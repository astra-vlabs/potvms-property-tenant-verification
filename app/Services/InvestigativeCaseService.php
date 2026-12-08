<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\InvestigativeAccessRepository;
use App\Repositories\InvestigativeCaseRepository;
use App\Repositories\InvestigativeSubjectDataRepository;
use App\Repositories\PersonHistoryRepository;
use App\Services\Chain\Zrp\ZrpAccessWithheldException;
use App\Services\Chain\Zrp\ZrpChainGate;
use App\Services\Guards\InvestigativeAccessGuard;
use App\Services\Lookups\Periods;
use App\Services\Lookups\Timeline;
use DateTimeImmutable;

/**
 * Active investigative access and case management (§5.9, §6.4; FR15, FR16).
 *
 * - The officer who owns an approved grant sees ONLY the approved scope for the APPROVED
 *   subjects, and only while the grant is approved, not closed and before `expires_at`.
 *   Pending, denied, revoked, expired or closed access is refused (403) and audited.
 * - Every case view writes one `zrp.access.view` entry per subject shown, with the subject
 *   id, the matched tenant profile id and the scope, before the data is returned.
 * - Subjects added later and extensions stay pending until a supervisor decides them
 *   (InvestigativeAccessService::decideSubject / decideExtension).
 *
 * [Blueprint decision] Notes and flags may be added while a request is pending or its access
 * is active; closed, denied, revoked or expired requests are read-only. Only one extension
 * may await a decision at a time. Every subject is resolved again from its identifier hash
 * each time the case is viewed (InvestigativeSubjectDataRepository: identity-checked profiles
 * on active accounts that still hold the number); the profile id stored at submission is
 * never trusted. So a subject who registers (and is checked) later is found, and a profile
 * that no longer qualifies — suspended, unchecked, the number moved elsewhere — is "no POTVMS
 * record": its data is not shown, the zrp.access.view entry names no profile for it and no
 * §5.9 notice is scheduled for it.
 * [Blueprint decision] Notifying the tenant after a case closes (§5.9 [Open question]): closing
 * a case schedules, in the same transaction, a notice for every approved subject whose data was
 * viewed; the policy (delay, supervisor deferral, no cancellation) is documented and enforced in
 * InvestigativeNoticeService and must be confirmed with legal advice.
 *
 * With the blockchain layer on (docs/CHAIN-ZRP.md), the chain has the last word before any case
 * data is released: after the checks above pass, ZrpChainGate asks InvestigativeAccess.isAccessActive
 * for the approved scope. If the chain says no (revoked, expired, paused, the officer's role lost) or
 * does not answer, nothing is shown (ZrpAccessWithheldException, 403, audited as
 * zrp.access.denied_by_chain): investigative access fails closed.
 */
final class InvestigativeCaseService
{
    public const FLAG_TYPES = ['urgent', 'data_quality', 'scope_concern', 'other'];
    public const MIN_NOTE_LENGTH = 5;

    /** Why a grant takes no new people while the blockchain layer is on (CHAIN-ARCHITECTURE.md §18). */
    public const CHAIN_SUBJECTS_FIXED = 'With the blockchain layer on, a grant covers exactly the people recorded on chain with the'
        . ' request you signed, so no one can be added to it. To look up another person, submit a new request.';

    private const DENIAL_MESSAGES = [
        'pending' => 'This request has not been approved yet. No subject data can be shown.',
        'denied' => 'This request was denied. No subject data can be shown.',
        'revoked' => 'This access was revoked by a supervisor. No subject data can be shown.',
        'expired' => 'This access has expired. No subject data can be shown.',
        'closed' => 'This case is closed. No subject data can be shown.',
    ];

    public function __construct(
        private readonly InvestigativeAccessService $access,
        private readonly InvestigativeAccessRepository $requests,
        private readonly InvestigativeCaseRepository $cases,
        private readonly InvestigativeSubjectDataRepository $subjectData,
        private readonly InvestigativeAccessGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly InvestigativeNoticeService $notices,
        private readonly ZrpChainGate $chainGate,
        private readonly Hasher $hasher,
        private readonly PersonHistoryRepository $personHistory,
        private readonly HouseholdPanelService $householdPanel,
    ) {
    }

    /**
     * The officer's active cases (approved, not expired, not closed).
     *
     * @return list<array<string, mixed>>
     */
    public function activeCases(AuthUser $officer): array
    {
        $this->guard->authorize($officer, 'list-own', []);

        return $this->db->transaction(function () use ($officer): array {
            $rows = $this->requests->activeForOfficer($officer->id);
            $this->audit->record('zrp.case.list', context: ['active' => count($rows)]);

            return array_map($this->access->presentListRow(...), $rows);
        });
    }

    /**
     * Show the approved scope for the approved subjects of an active grant (FR15). Audited
     * per subject as `zrp.access.view`; any other state is a 403, audited as denied.
     *
     * @return array<string, mixed>
     */
    public function viewCase(AuthUser $officer, string $id): array
    {
        $row = $this->access->findOrFail($id);
        $this->guard->authorize($officer, 'access', $row);
        $state = $this->access->displayStatus($row);
        if ($state !== 'approved') {
            $this->db->transaction(fn () => $this->audit->record(
                'zrp.access.view',
                InvestigativeAccessService::AUDIT_SUBJECT,
                $id,
                Audit::OUTCOME_DENIED,
                InvestigativeAccessService::AUDIT_PURPOSE,
                context: ['reason' => $state],
            ));
            throw HttpException::forbidden(self::DENIAL_MESSAGES[$state] ?? 'This access is not active.');
        }
        try {
            $chain = $this->chainGate->assertActive($row);
        } catch (ZrpAccessWithheldException $e) {
            throw $e->withRequest($this->access->presentRequest($row));
        }

        return $this->db->transaction(function () use ($officer, $id, $row, $chain): array {
            $scope = InvestigativeAccessService::scopeList($row['approved_scope']);
            $chainContext = $chain === null ? [] : ['chain_verified' => true];
            $subjects = [];
            $shown = 0;
            foreach ($this->requests->subjects($id) as $index => $subject) {
                $entry = $this->access->presentSubject($subject, $index);
                $entry['record'] = null;
                // With the chain layer on, only a subject the verified on-chain commitment covers (ZrpChainGate,
                // CHAIN-ARCHITECTURE.md §18) is ever released; a row that appeared since is not shown.
                $pinned = $chain === null || in_array((string) $subject['id'], $chain['subject_ids'], true);
                if ($subject['status'] === 'approved' && $pinned) {
                    // Always re-resolved now, never the id stored at submission: that profile may
                    // since have been suspended, lost its identity check or given up the number.
                    $profileId = $this->resolveProfile($subject, $chain !== null);
                    $entry['record'] = $profileId === null ? null : $this->record($officer, (string) $profileId, $scope);
                    $shown++;
                    $this->audit->record(
                        'zrp.access.view',
                        InvestigativeAccessService::AUDIT_SUBJECT,
                        $id,
                        purpose: InvestigativeAccessService::AUDIT_PURPOSE,
                        context: [
                            'subject_id' => (string) $subject['id'],
                            'tenant_profile_id' => $profileId,
                            'scope' => implode(',', $scope),
                            'record_found' => $entry['record'] !== null,
                            'household_id' => $entry['record']['household_panel']['household_id'] ?? null,
                        ] + $chainContext,
                    );
                }
                $subjects[] = $entry;
            }
            if ($shown === 0) {
                $this->audit->record(
                    'zrp.access.view',
                    InvestigativeAccessService::AUDIT_SUBJECT,
                    $id,
                    purpose: InvestigativeAccessService::AUDIT_PURPOSE,
                    context: ['subject_id' => null, 'scope' => implode(',', $scope), 'subjects_shown' => 0] + $chainContext,
                );
            }
            $now = new DateTimeImmutable();

            return [
                'chain' => $chain,
                'request' => $this->access->presentRequest($row),
                'scope' => $scope,
                'subjects' => $subjects,
                'has_pending_extension' => $this->requests->hasPendingExtension($id),
                'max_days' => $this->access->maxAccessDays(),
                'max_extension' => $this->access->latestExpiry($now)->format(InvestigativeAccessService::DATETIME_INPUT),
                'flag_types' => self::FLAG_TYPES,
                // With the chain layer on no one can be added to a grant (§18): the page says so instead of the form.
                'subjects_locked' => $chain === null ? null : self::CHAIN_SUBJECTS_FIXED,
                'viewed_at' => $now->format('Y-m-d H:i:s'),
            ] + $this->access->activity($id);
        });
    }

    /**
     * Add an encrypted case note. The owning officer and any supervisor of the same
     * institution may add notes while the request is pending or its access is active.
     *
     * @return array{reference: string, created_at: string}
     */
    public function addNote(AuthUser $user, string $id, string $note): array
    {
        $row = $this->access->findOrFail($id);
        $this->guard->authorize($user, 'note', $row);
        $this->assertOpen($row, 'note');
        $note = trim($note);
        if (mb_strlen($note) < self::MIN_NOTE_LENGTH) {
            throw ValidationException::withMessage('note', 'A note must be at least ' . self::MIN_NOTE_LENGTH . ' characters.');
        }

        return $this->db->transaction(function () use ($user, $id, $row, $note): array {
            $noteId = Uuid::v4();
            $this->cases->insertNote([
                'id' => $noteId,
                'request_id' => $id,
                'author_user_id' => $user->id,
                'note_encrypted' => $this->crypto->encrypt($note),
            ]);
            $this->audit->record('zrp.note.add', InvestigativeAccessService::AUDIT_SUBJECT, $id, context: [
                'note_id' => $noteId,
                'author_role' => $user->roleKey(),
            ]);

            return ['reference' => (string) $row['reference'], 'created_at' => date('Y-m-d H:i:s')];
        });
    }

    /**
     * Ask to add a subject to an active grant. The subject stays pending, and its data
     * hidden, until a supervisor approves it.
     *
     * With the blockchain layer on this is refused (audited as a denied zrp.subject.request): the people a grant
     * covers are part of the request the officer signed on chain (zrp_request v2, CHAIN-ARCHITECTURE.md §18), and
     * the contract has no step that widens them, so a new person needs a new request, signed and decided on chain.
     *
     * @return array{reference: string, created_at: string}
     */
    public function requestSubject(AuthUser $officer, string $id, string $type, string $identifier, ?string $label): array
    {
        $row = $this->access->findOrFail($id);
        $this->guard->authorize($officer, 'manage', $row);
        $this->assertActive($row, 'subject_identifier');
        if ($this->chainGate->enabled()) {
            $this->db->transaction(fn () => $this->audit->record(
                'zrp.subject.request',
                InvestigativeAccessService::AUDIT_SUBJECT,
                $id,
                Audit::OUTCOME_DENIED,
                InvestigativeAccessService::AUDIT_PURPOSE,
                context: ['reason' => 'chain_subjects_fixed'],
            ));
            throw ValidationException::withMessage('subject_identifier', self::CHAIN_SUBJECTS_FIXED, '/zrp/cases/' . $id);
        }
        $error = $this->access->subjectIdentifierError($type, $identifier);
        if ($error !== null) {
            throw ValidationException::withMessage('subject_identifier', $error);
        }
        $subject = $this->access->resolveSubject($type, $identifier) + ['label' => $label];

        return $this->db->transaction(function () use ($officer, $id, $row, $subject): array {
            if ($this->requests->subjectExists($id, $subject['national_id_hash'], $subject['passport_hash'])) {
                throw ValidationException::withMessage('subject_identifier', 'This subject is already part of the request.');
            }
            $subjectId = $this->access->insertSubject($id, $officer->id, $subject);
            $this->audit->record(
                'zrp.subject.request',
                InvestigativeAccessService::AUDIT_SUBJECT,
                $id,
                purpose: InvestigativeAccessService::AUDIT_PURPOSE,
                queryDigest: $subject['digest'],
                context: ['subject_id' => $subjectId, 'identifier_type' => $subject['type']],
            );

            return ['reference' => (string) $row['reference'], 'created_at' => date('Y-m-d H:i:s')];
        });
    }

    /**
     * Ask a supervisor to extend an active grant. The new expiry must be later than the
     * current one and at most `zrp_max_access_days` days from now.
     *
     * @return array{reference: string, created_at: string}
     */
    public function requestExtension(AuthUser $officer, string $id, mixed $requestedExpiresAt, string $reason): array
    {
        $row = $this->access->findOrFail($id);
        $this->guard->authorize($officer, 'manage', $row);
        $this->assertActive($row, 'requested_expires_at');
        $now = new DateTimeImmutable();
        $expiry = InvestigativeAccessService::parseDateTime($requestedExpiresAt);
        $error = $this->access->expiryError($expiry, $now, 'The new expiry');
        if ($error === null && $expiry <= new DateTimeImmutable((string) $row['expires_at'])) {
            $error = 'The new expiry must be later than the current expiry.';
        }
        if ($error !== null) {
            throw ValidationException::withMessage('requested_expires_at', $error);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < InvestigativeAccessService::MIN_REASON_LENGTH) {
            throw ValidationException::withMessage(
                'reason',
                'Give a reason of at least ' . InvestigativeAccessService::MIN_REASON_LENGTH . ' characters.',
            );
        }
        /** @var DateTimeImmutable $expiry */

        return $this->db->transaction(function () use ($officer, $id, $row, $expiry, $reason): array {
            $this->requests->findForUpdate($id);
            if ($this->requests->hasPendingExtension($id)) {
                throw ValidationException::withMessage('requested_expires_at', 'An extension request is already awaiting a supervisor.');
            }
            $extensionId = Uuid::v4();
            $this->requests->insertExtension([
                'id' => $extensionId,
                'request_id' => $id,
                'requested_by' => $officer->id,
                'requested_expires_at' => $expiry->format('Y-m-d H:i:s'),
                'reason_encrypted' => $this->crypto->encrypt($reason),
                'status' => 'pending',
            ]);
            $this->audit->record('zrp.extension.request', InvestigativeAccessService::AUDIT_SUBJECT, $id, context: [
                'extension_id' => $extensionId,
                'current_expires_at' => (string) $row['expires_at'],
                'requested_expires_at' => $expiry->format('Y-m-d H:i:s'),
            ]);

            return ['reference' => (string) $row['reference'], 'created_at' => date('Y-m-d H:i:s')];
        });
    }

    /**
     * Raise a flag (urgent, data quality, scope concern, other) for a supervisor to resolve.
     *
     * @return array{reference: string, created_at: string}
     */
    public function raiseFlag(AuthUser $officer, string $id, string $type, string $note): array
    {
        $row = $this->access->findOrFail($id);
        $this->guard->authorize($officer, 'manage', $row);
        $this->assertOpen($row, 'flag_type');
        if (!in_array($type, self::FLAG_TYPES, true)) {
            throw ValidationException::withMessage('flag_type', 'Choose a flag type.');
        }
        $note = trim($note);
        if (mb_strlen($note) < self::MIN_NOTE_LENGTH) {
            throw ValidationException::withMessage('flag_note', 'Describe the flag in at least ' . self::MIN_NOTE_LENGTH . ' characters.');
        }

        return $this->db->transaction(function () use ($officer, $id, $row, $type, $note): array {
            $flagId = Uuid::v4();
            $this->cases->insertFlag([
                'id' => $flagId,
                'request_id' => $id,
                'raised_by' => $officer->id,
                'flag_type' => $type,
                'note_encrypted' => $this->crypto->encrypt($note),
                'status' => 'open',
            ]);
            $this->audit->record('zrp.flag.raise', InvestigativeAccessService::AUDIT_SUBJECT, $id, context: [
                'flag_id' => $flagId,
                'flag_type' => $type,
            ]);

            return ['reference' => (string) $row['reference'], 'created_at' => date('Y-m-d H:i:s')];
        });
    }

    /**
     * Resolve an open flag (supervisor of the same institution).
     *
     * @return array{reference: string, resolved_at: string}
     */
    public function resolveFlag(AuthUser $supervisor, string $flagId): array
    {
        return $this->db->transaction(function () use ($supervisor, $flagId): array {
            $flag = $this->cases->findFlagForUpdate($flagId) ?? throw HttpException::notFound('Flag not found.');
            $this->guard->authorize($supervisor, 'resolve-flag', $flag);
            if ($flag['status'] !== 'open') {
                throw ValidationException::withMessage('flag', 'This flag has already been resolved.', '/zrp/approvals');
            }
            $now = date('Y-m-d H:i:s');
            $this->cases->updateFlag($flagId, ['status' => 'resolved', 'resolved_by' => $supervisor->id, 'resolved_at' => $now]);
            $this->audit->record('zrp.flag.resolve', InvestigativeAccessService::AUDIT_SUBJECT, (string) $flag['request_id'], context: [
                'flag_id' => $flagId,
                'flag_type' => (string) $flag['flag_type'],
            ]);

            return ['reference' => (string) $flag['request_reference'], 'resolved_at' => $now];
        });
    }

    /**
     * Close an active case: access ends immediately and cannot be reopened. The tenant notices
     * of the case are scheduled in the same transaction (InvestigativeNoticeService).
     *
     * @return array{reference: string, closed_at: string}
     */
    public function close(AuthUser $officer, string $id): array
    {
        $this->access->findOrFail($id);

        return $this->db->transaction(function () use ($officer, $id): array {
            $row = $this->requests->findForUpdate($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($officer, 'manage', $row);
            $this->assertActive($row, 'case');
            $now = date('Y-m-d H:i:s');
            $this->requests->updateRequest($id, ['closed_at' => $now]);
            $this->audit->record('zrp.case.close', InvestigativeAccessService::AUDIT_SUBJECT, $id, context: [
                'reference' => (string) $row['reference'],
                'expires_at' => (string) $row['expires_at'],
            ]);
            $this->notices->scheduleForEndedAccess($id, $now, 'close');

            return ['reference' => (string) $row['reference'], 'closed_at' => $now];
        });
    }

    /**
     * Data for one approved subject, limited to the approved scope. Keys exist only for
     * granted scopes; null values mean "nothing on record".
     *
     * @param list<string> $scope
     * @return array<string, mixed>|null
     */
    private function record(AuthUser $officer, string $profileId, array $scope): ?array
    {
        $identity = $this->subjectData->identity($profileId);
        if ($identity === null) {
            return null;
        }
        $record = [];
        if (in_array('identity_summary', $scope, true)) {
            $record['identity'] = [
                'full_name' => $this->crypto->decrypt((string) $identity['full_name_encrypted']),
                'tvms_reference' => (string) $identity['tvms_reference'],
                'trust_tier' => (string) $identity['trust_tier'],
            ];
        }
        if (in_array('current_residence', $scope, true)) {
            $residence = $this->subjectData->currentResidence($profileId);
            $record['current_residence'] = $residence === null ? null : $this->presentPlace($residence) + [
                'since' => (string) $residence['start_date'],
            ];
        }
        if (in_array('tenancy_history', $scope, true)) {
            $record['tenancy_history'] = array_map(fn (array $t): array => $this->presentPlace($t) + [
                'start_date' => (string) $t['start_date'],
                'end_date' => $t['moved_out_on'] ?? $t['end_date'],
                'ended_on' => $t['ended_on'] ?? null,
                'moved_out_on' => $t['moved_out_on'] ?? null,
                'raw_end_date' => $t['end_date'] ?? null,
                'status' => (string) $t['status'],
                'landlord' => (string) ($t['landlord_name'] ?? ''),
            ], $this->subjectData->tenancyHistory($profileId));
            $record['households'] = $this->households($profileId, in_array('identity_summary', $scope, true));
            $record['timeline'] = $this->timeline($record['tenancy_history'], $record['households']);
        }
        // The subject's household now (HouseholdPanelService), only inside a residence scope (current_residence or
        // tenancy_history). Members are named when identity_summary is approved as well; without it the panel shows
        // relationships, periods and counts only.
        if (in_array('current_residence', $scope, true) || in_array('tenancy_history', $scope, true)) {
            $named = in_array('identity_summary', $scope, true);
            $record['household_panel'] = $this->householdPanel->forInvestigation($officer, $profileId, $named);
        }

        return $record;
    }

    /**
     * tenancy_history scope, household part (new-upgrade/LOOKUPS-PLAN.md): every household membership of the
     * subject (household, relationship, joined and left) with the household's members and their own periods. The
     * members' names are shown only when identity_summary is approved too; otherwise their relationships and dates.
     *
     * @return list<array<string, mixed>>
     */
    private function households(string $profileId, bool $withNames): array
    {
        $profile = $this->personHistory->profile($profileId);
        $hashes = array_values(array_filter([$profile['national_id_hash'] ?? null, $profile['passport_hash'] ?? null], 'is_string'));
        $out = [];
        $seen = [];
        foreach ($this->personHistory->memberships($profileId, $hashes) as $m) {
            if (isset($seen[(string) $m['id']])) {
                continue;
            }
            $seen[(string) $m['id']] = true;
            $out[] = [
                'household_reference' => (string) $m['household_reference'],
                'household_status' => (string) $m['household_status'],
                'relationship' => HouseholdPresenter::relationshipLabel((string) $m['relationship'], $m['dependent_role'] ?? null),
                'status' => (string) $m['status'],
                'joined' => substr((string) $m['registered_at'], 0, 10),
                'left' => $m['delisted_at'] === null ? null : substr((string) $m['delisted_at'], 0, 10),
                'place' => $this->presentPlace($m),
                'members' => array_map(fn (array $x): array => [
                    'name' => $withNames ? $this->crypto->decrypt((string) $x['full_name_encrypted']) : null,
                    'relationship' => HouseholdPresenter::relationshipLabel((string) $x['relationship'], $x['dependent_role'] ?? null),
                    'joined' => substr((string) $x['registered_at'], 0, 10),
                    'left' => $x['delisted_at'] === null ? null : substr((string) $x['delisted_at'], 0, 10),
                    'status' => (string) $x['status'],
                ], $this->personHistory->householdMembers((string) $m['household_id'])),
            ];
        }

        return $out;
    }

    /**
     * The full residence timeline of a subject: tenancies and household memberships, newest first.
     *
     * @param list<array<string, mixed>> $tenancies
     * @param list<array<string, mixed>> $households
     * @return list<array<string, mixed>>
     */
    private function timeline(array $tenancies, array $households): array
    {
        $today = date('Y-m-d');
        $place = static fn (array $p): string => ($p['unit'] !== null ? $p['unit'] . ', ' : '') . $p['address'];
        $events = [];
        foreach ($tenancies as $t) {
            $row = ['start_date' => $t['start_date'], 'end_date' => $t['raw_end_date'], 'moved_out_on' => $t['moved_out_on'],
                'ended_on' => $t['ended_on'], 'status' => $t['status']];
            $end = Periods::endOf($row, $today);
            $state = Periods::stateOf($row, $today);
            $events[] = Timeline::event([
                'kind' => 'tenancy', 'icon' => 'home', 'label' => 'Tenancy', 'title' => $place($t),
                'from' => (string) $t['start_date'], 'to' => $end, 'state' => $state,
                'duration' => $state === 'upcoming' ? null : Periods::words(Periods::months((string) $t['start_date'], $end, $today)),
                'badge' => ['tenancy', (string) $t['status'], null],
                'facts' => [
                    ['Suburb', $t['locality'] ?? '—'],
                    ['City', (string) $t['city']],
                    ['Landlord', $t['landlord'] !== '' ? (string) $t['landlord'] : '—'],
                ],
            ]);
        }
        foreach ($households as $h) {
            $events[] = Timeline::event([
                'kind' => 'household', 'icon' => 'users', 'label' => 'Household membership',
                'title' => $h['relationship'] . ' · ' . $h['household_reference'],
                'from' => $h['joined'], 'to' => $h['left'], 'state' => $h['status'] === 'active' ? 'current' : 'past',
                'duration' => Periods::words(Periods::months($h['joined'], $h['left'], $today)),
                'badge' => ['member', $h['status'], null],
                'facts' => [['Home', $place($h['place']) . ', ' . $h['place']['city']], ['Household', label($h['household_status'])]],
                'people' => array_map(static fn (array $x): array => [
                    'name' => $x['name'],
                    'role' => $x['relationship'],
                    'period' => format_date($x['joined']) . ' – ' . ($x['left'] === null ? 'now' : format_date($x['left'])),
                    'state' => $x['status'] === 'active' ? 'current' : 'past',
                ], $h['members']),
            ]);
        }

        return Timeline::sort($events);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{address: string, city: string, locality: string|null, unit: string|null}
     */
    private function presentPlace(array $row): array
    {
        return [
            'address' => $this->crypto->decrypt((string) $row['address_encrypted']),
            'city' => (string) $row['city'],
            'locality' => $row['locality'] === null ? null : (string) $row['locality'],
            'unit' => $row['unit_label'] === null ? null : (string) $row['unit_label'],
        ];
    }

    /**
     * The tenant profile a subject designates right now (checked, active, holding the hash), or null.
     *
     * With the chain layer on ($pinned) the person is the one the chain pinned: the lookup hash is recomputed
     * from the subject's committed identifier (what zrp_request v2 commits, §18), never taken from the stored
     * hash column alone, which the commitment does not cover.
     *
     * @param array<string, mixed> $subject
     */
    private function resolveProfile(array $subject, bool $pinned = false): ?string
    {
        if ($pinned) {
            $national = $subject['subject_national_id_hash'] !== null;
            $encrypted = $subject['subject_identifier_encrypted'] ?? null;
            if (!is_string($encrypted) || $encrypted === '') {
                return null;
            }
            $hash = $this->hasher->lookup(
                $this->crypto->decrypt($encrypted),
                $national ? Hasher::KIND_NATIONAL_ID : Hasher::KIND_PASSPORT,
            );

            return $national ? $this->subjectData->profileIdByNationalIdHash($hash) : $this->subjectData->profileIdByPassportHash($hash);
        }
        if ($subject['subject_national_id_hash'] !== null) {
            return $this->subjectData->profileIdByNationalIdHash((string) $subject['subject_national_id_hash']);
        }

        return $this->subjectData->profileIdByPassportHash((string) $subject['subject_passport_hash']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertActive(array $row, string $field): void
    {
        if ($this->access->displayStatus($row) !== 'approved') {
            throw ValidationException::withMessage($field, 'This case is not active any more.', '/zrp/requests/' . $row['id']);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertOpen(array $row, string $field): void
    {
        if (!$this->access->isOpen($row)) {
            throw ValidationException::withMessage($field, 'This request is ' . $this->access->displayStatus($row) . '; it is read-only now.');
        }
    }
}
