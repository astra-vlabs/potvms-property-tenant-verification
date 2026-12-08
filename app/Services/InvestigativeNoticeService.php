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
use App\Core\Validator;
use App\Repositories\InvestigativeNoticeRepository;
use App\Services\Guards\InvestigativeNoticeGuard;
use DateTimeImmutable;

/**
 * Telling tenants that ZRP accessed their record, once the access has ended (§5.9, FR16;
 * table investigative_access_notices, migration 010).
 *
 * [Blueprint decision] §5.9 leaves the tenant notification policy as an [Open question] "to be
 * decided with legal advice". POTVMS implements this safeguarded default, and it MUST be
 * confirmed with legal advice (Zimbabwe's data protection law) before production use:
 *
 * 1. Scheduling. When a grant ends — the officer closes the case, the expiry job expires it or
 *    a supervisor revokes it — one notice is scheduled for each APPROVED subject whose data was
 *    actually shown to the officer (a successful `zrp.access.view` audit entry for that subject
 *    with a record found) and who has a POTVMS tenant profile. The profile is the one recorded
 *    in that audit entry, so a subject who registered after the request was submitted (and was
 *    resolved when the case was viewed) is covered too. The notice is due
 *    `zrp_tenant_notice_days` (default 30, admin-editable, 0 = immediately) after the end.
 *    Denied requests, denied or lapsed subjects, people with no profile and subjects whose data
 *    was never viewed get no notice. Scheduling runs in the transaction of the ending action,
 *    is audited (`zrp.notice.schedule`) and is idempotent (one notice per subject, ever).
 * 2. No tipping-off. Until it is sent a notice is invisible to the tenant: the tenant workspace
 *    lists sent notices only, and nothing else in the tenant workspace hints at one.
 * 3. Deferral, never cancellation. A supervisor of the request's institution may defer a
 *    scheduled or deferred notice with a written legal reason (min. 20 characters, stored
 *    encrypted) to a date no later than `zrp_notice_max_deferral_days` (default 90) from the
 *    moment of deferral. Deferrals may be repeated; each is capped, counted and audited
 *    (`zrp.notice.defer`, with the reason's length and keyed digest only). Officers cannot defer,
 *    and nobody can cancel a notice: it is sent eventually unless someone keeps putting a
 *    reason on the record every time.
 * 4. Sending. The `send-investigative-notices` job sends due notices: status `sent`, visible in
 *    the tenant workspace (/tenant/notices), and emailed when the account identifier is an email
 *    address (the Mailer status is stored; audited `zrp.notice.sent`). The notice says which
 *    institution accessed the record, the request reference, which categories were viewed, the
 *    access period and where to ask questions — never the docket, lawful purpose, authorisation
 *    basis, officer or supervisor names, case notes or deferral reasons.
 *
 * Both periods are settings, not code, so they can follow the legal advice without a release.
 * [Blueprint decision] Every `zrp.*` notice event uses the request as its audit subject (like the
 * rest of the module), so the request's trail shows that a notice was scheduled, deferred and
 * sent; the tenant's own reading is audited against the notice (`tenant.notice.view`).
 */
final class InvestigativeNoticeService
{
    public const MIN_DEFERRAL_REASON = 20;
    public const TRIGGERS = ['close', 'expire', 'revoke'];
    public const AUDIT_NOTICE_SUBJECT = 'investigative_access_notice';

    /** What each scope meant for the tenant, in plain words. */
    public const CATEGORY_LABELS = [
        'identity_summary' => 'Identity summary (your name, POTVMS reference and verification level)',
        'current_residence' => 'Current residence (the address where you live now)',
        'tenancy_history' => 'Tenancy history (the tenancies you confirmed, past and present)',
    ];

    private const INSTITUTION_LIST_LIMIT = 200;
    private const SEND_BATCH = 500;

    public function __construct(
        private readonly InvestigativeNoticeRepository $notices,
        private readonly InvestigativeNoticeGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly Settings $settings,
        private readonly Mailer $mailer,
    ) {
    }

    // ------------------------------------------------------------------ scheduling

    /**
     * Schedule the notices for a grant that has just ended. Internal building block: the
     * caller has already authorised and applied the ending action (close, expire or revoke)
     * and MUST call this inside that action's transaction.
     *
     * @return int notices scheduled now (0 when none are needed or all already exist)
     */
    public function scheduleForEndedAccess(string $requestId, string $endedAt, string $trigger): int
    {
        if (!in_array($trigger, self::TRIGGERS, true)) {
            throw new \InvalidArgumentException("Unknown notice trigger: {$trigger}");
        }
        $viewed = $this->viewedSubjects($requestId);
        if ($viewed === []) {
            return 0;
        }
        $existing = array_flip($this->notices->subjectIdsWithNotice($requestId));
        $days = max(0, $this->settings->int('zrp_tenant_notice_days'));
        $dueAt = (new DateTimeImmutable($endedAt))->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
        $scheduled = 0;
        foreach ($this->notices->approvedSubjects($requestId) as $subject) {
            $subjectId = (string) $subject['id'];
            if (!isset($viewed[$subjectId]) || isset($existing[$subjectId])) {
                continue;
            }
            $profileId = $viewed[$subjectId]['profile_id'];
            if (!$this->notices->profileExists($profileId)) {
                continue;
            }
            $noticeId = Uuid::v4();
            $this->notices->insert([
                'id' => $noticeId,
                'request_id' => $requestId,
                'subject_id' => $subjectId,
                'tenant_profile_id' => $profileId,
                'status' => 'scheduled',
                'due_at' => $dueAt,
            ]);
            $this->audit->record(
                'zrp.notice.schedule',
                InvestigativeAccessService::AUDIT_SUBJECT,
                $requestId,
                purpose: InvestigativeAccessService::AUDIT_PURPOSE,
                context: [
                    'notice_id' => $noticeId,
                    'subject_id' => $subjectId,
                    'trigger' => $trigger,
                    'ended_at' => $endedAt,
                    'due_at' => $dueAt,
                    'notice_days' => $days,
                ],
            );
            $scheduled++;
        }

        return $scheduled;
    }

    // ------------------------------------------------------------------ supervisor

    /**
     * Notices for the supervisor's institution: scheduled and deferred ones (soonest release
     * first) with the deferral form limits, then sent ones.
     *
     * @return array<string, mixed>
     */
    public function institutionNotices(AuthUser $supervisor): array
    {
        $this->guard->authorize($supervisor, 'list-institution', ['institution_id' => $supervisor->institutionId]);
        $institutionId = (string) $supervisor->institutionId;

        return $this->db->transaction(function () use ($supervisor, $institutionId): array {
            $rows = $this->notices->forInstitution($institutionId, self::INSTITUTION_LIST_LIMIT);
            $notices = array_map(function (array $row) use ($supervisor): array {
                $label = $this->crypto->decryptNullable($row['subject_label_encrypted']);

                return [
                    'id' => (string) $row['id'],
                    'request_id' => (string) $row['request_id'],
                    'request_reference' => (string) $row['request_reference'],
                    'subject' => $label ?? 'Unnamed subject',
                    'status' => (string) $row['status'],
                    'due_at' => (string) $row['due_at'],
                    'deferred_until' => $row['deferred_until'] === null ? null : (string) $row['deferred_until'],
                    'effective_due_at' => (string) $row['effective_due_at'],
                    'deferral_count' => (int) $row['deferral_count'],
                    'deferred_by_name' => $row['deferred_by_name'] === null ? null : (string) $row['deferred_by_name'],
                    'deferred_at' => $row['deferred_at'] === null ? null : (string) $row['deferred_at'],
                    'deferral_reason' => $this->crypto->decryptNullable($row['deferral_reason_encrypted']),
                    'sent_at' => $row['sent_at'] === null ? null : (string) $row['sent_at'],
                    'email_status' => $row['email_status'] === null ? null : (string) $row['email_status'],
                    'can_defer' => $row['status'] !== 'sent' && $this->guard->can($supervisor, 'defer', $row),
                ];
            }, $rows);
            $waiting = count(array_filter($notices, static fn (array $n): bool => $n['status'] !== 'sent'));
            $this->audit->record('zrp.notice.list', context: ['waiting' => $waiting, 'sent' => count($notices) - $waiting]);
            $now = new DateTimeImmutable();

            return [
                'notices' => $notices,
                'waiting_count' => $waiting,
                'notice_days' => max(0, $this->settings->int('zrp_tenant_notice_days')),
                'max_deferral_days' => $this->maxDeferralDays(),
                'min_deferral_date' => $now->modify('+1 day')->format('Y-m-d'),
                'max_deferral_date' => $this->latestDeferral($now)->format('Y-m-d'),
                'min_reason' => self::MIN_DEFERRAL_REASON,
                'generated_at' => $now->format('Y-m-d H:i:s'),
            ];
        });
    }

    /**
     * Defer a scheduled or deferred notice (supervisor of the request's institution only).
     * The new date must be later than the current release date and no more than
     * `zrp_notice_max_deferral_days` from now; the legal reason is stored encrypted.
     *
     * @return array{reference: string, deferred_until: string, deferral_count: int}
     */
    public function defer(AuthUser $supervisor, string $noticeId, string $until, string $reason): array
    {
        if (!Uuid::isValid($noticeId)) {
            throw HttpException::notFound('Notice not found.');
        }

        return $this->db->transaction(function () use ($supervisor, $noticeId, $until, $reason): array {
            $row = $this->notices->findForUpdate($noticeId) ?? throw HttpException::notFound('Notice not found.');
            $this->guard->authorize($supervisor, 'defer', $row);
            if ($row['status'] === 'sent') {
                throw ValidationException::withMessage(
                    'deferred_until',
                    'This notice has already been sent to the tenant; it cannot be deferred.',
                    '/zrp/notices',
                );
            }
            $now = new DateTimeImmutable();
            $current = new DateTimeImmutable((string) $row['effective_due_at']);
            $date = Validator::parseDate(trim($until));
            $latest = $this->latestDeferral($now);
            $errors = [];
            if ($date === null) {
                $errors['deferred_until'][] = 'Choose a valid date to defer the notice to.';
            } elseif ($date <= $now || $date <= $current) {
                $errors['deferred_until'][] = 'The new date must be later than today and later than the current release date ('
                    . $current->format('j M Y, H:i') . ').';
            } elseif ($date > $latest) {
                $errors['deferred_until'][] = 'A notice can be deferred by at most ' . $this->maxDeferralDays()
                    . ' days at a time (at the latest ' . $latest->format('j M Y') . ').';
            }
            $reason = trim($reason);
            if (mb_strlen($reason) < self::MIN_DEFERRAL_REASON) {
                $errors['reason'][] = 'Give the legal reason for the deferral in at least ' . self::MIN_DEFERRAL_REASON . ' characters.';
            }
            if ($errors !== []) {
                throw new ValidationException($errors, '/zrp/notices');
            }
            /** @var DateTimeImmutable $date */
            $deferredUntil = $date->format('Y-m-d H:i:s');
            $count = (int) $row['deferral_count'] + 1;
            $this->notices->update($noticeId, [
                'status' => 'deferred',
                'deferred_until' => $deferredUntil,
                'deferral_reason_encrypted' => $this->crypto->encrypt($reason),
                'deferred_by' => $supervisor->id,
                'deferred_at' => $now->format('Y-m-d H:i:s'),
                'deferral_count' => $count,
            ]);
            $this->audit->record(
                'zrp.notice.defer',
                InvestigativeAccessService::AUDIT_SUBJECT,
                (string) $row['request_id'],
                purpose: InvestigativeAccessService::AUDIT_PURPOSE,
                context: [
                    'notice_id' => $noticeId,
                    'subject_id' => (string) $row['subject_id'],
                    'previous_release_at' => $current->format('Y-m-d H:i:s'),
                    'deferred_until' => $deferredUntil,
                    'deferral_count' => $count,
                    'reason_length' => mb_strlen($reason),
                    'reason_digest' => $this->hasher->digest(['reason' => $reason]),
                ],
            );

            return ['reference' => (string) $row['request_reference'], 'deferred_until' => $deferredUntil, 'deferral_count' => $count];
        });
    }

    // ------------------------------------------------------------------ scheduled job

    /**
     * Send every notice that is due (scheduled past `due_at`, or deferred past
     * `deferred_until`). Each notice is sent in its own transaction: marked sent, emailed when
     * the tenant's identifier is an email address, audited as `zrp.notice.sent`. The Mailer
     * never throws; a failed delivery is stored as `email_status = failed` and the notice
     * stays visible in the tenant workspace.
     *
     * @return int notices sent
     */
    public function sendDue(): int
    {
        $sent = 0;
        foreach ($this->notices->dueIds(self::SEND_BATCH) as $id) {
            $sent += $this->db->transaction(fn (): int => $this->sendOne($id));
        }

        return $sent;
    }

    // ------------------------------------------------------------------ tenant

    /**
     * The signed-in tenant's sent notices (never scheduled or deferred ones).
     *
     * @return array{notices: list<array<string, mixed>>, unread: int, as_at: string}
     */
    public function tenantNotices(AuthUser $tenant): array
    {
        $this->guard->authorize($tenant, 'list-own', []);

        return $this->db->transaction(function () use ($tenant): array {
            $rows = $this->notices->sentForTenantUser($tenant->id);
            $viewed = [];
            $notices = [];
            foreach ($rows as $row) {
                $requestId = (string) $row['request_id'];
                $viewed[$requestId] ??= $this->viewedSubjects($requestId);
                $notices[] = $this->present($row, $viewed[$requestId]);
            }
            $unread = count(array_filter($notices, static fn (array $n): bool => $n['read_at'] === null));
            $this->audit->record('tenant.notice.list', 'user', $tenant->id, context: ['notices' => count($notices), 'unread' => $unread]);

            return ['notices' => $notices, 'unread' => $unread, 'as_at' => date('Y-m-d H:i:s')];
        });
    }

    /**
     * One sent notice about the signed-in tenant; the first opening is recorded (read_at).
     * Another tenant's notice is 403; a notice that has not been sent yet does not exist
     * as far as the tenant is concerned (404).
     *
     * @return array<string, mixed>
     */
    public function tenantNotice(AuthUser $tenant, string $noticeId): array
    {
        if (!Uuid::isValid($noticeId)) {
            throw HttpException::notFound('Notice not found.');
        }
        $row = $this->notices->findDetailed($noticeId) ?? throw HttpException::notFound('Notice not found.');
        $this->guard->authorize($tenant, 'view', $row);
        if ($row['status'] !== 'sent') {
            throw HttpException::notFound('Notice not found.');
        }

        return $this->db->transaction(function () use ($noticeId, $row): array {
            $firstRead = $this->notices->markRead($noticeId) === 1;
            if ($firstRead) {
                $row['read_at'] = date('Y-m-d H:i:s');
            }
            $this->audit->record('tenant.notice.view', self::AUDIT_NOTICE_SUBJECT, $noticeId, context: [
                'request_reference' => (string) $row['request_reference'],
                'first_read' => $firstRead,
            ]);

            return $this->present($row, $this->viewedSubjects((string) $row['request_id']));
        });
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The configured cap on one deferral, in days.
     */
    public function maxDeferralDays(): int
    {
        return max(1, $this->settings->int('zrp_notice_max_deferral_days'));
    }

    /**
     * When access under a request ended: the revocation, else the officer closing the case,
     * else the expiry.
     *
     * @param array<string, mixed> $row request_status, request_revoked_at, request_closed_at, request_expires_at
     */
    public static function accessEndedAt(array $row): ?string
    {
        if (($row['request_status'] ?? null) === 'revoked' && ($row['request_revoked_at'] ?? null) !== null) {
            return (string) $row['request_revoked_at'];
        }
        if (($row['request_closed_at'] ?? null) !== null) {
            return (string) $row['request_closed_at'];
        }

        return ($row['request_expires_at'] ?? null) === null ? null : (string) $row['request_expires_at'];
    }

    private function latestDeferral(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify('+' . $this->maxDeferralDays() . ' days');
    }

    /**
     * Mark one due notice sent, email it and audit it (inside the caller's transaction).
     */
    private function sendOne(string $id): int
    {
        if (!$this->notices->lockIfDue($id)) {
            return 0;
        }
        $row = $this->notices->findDetailed($id);
        if ($row === null) {
            return 0;
        }
        $notice = $this->present($row, $this->viewedSubjects((string) $row['request_id']));
        $identifier = (string) $row['tenant_identifier'];
        $emailStatus = null;
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false) {
            $emailStatus = $this->mailer->sendTemplate(
                $identifier,
                'POTVMS notice: ' . $notice['institution_name'] . ' accessed your record (' . $notice['request_reference'] . ')',
                'Your POTVMS record was accessed',
                $this->emailParagraphs($notice, (string) $row['tenant_display_name']),
                url('/tenant/notices'),
                'View your notices',
            );
        }
        $this->notices->update($id, [
            'status' => 'sent',
            'sent_at' => date('Y-m-d H:i:s'),
            'email_status' => $emailStatus,
        ]);
        $this->audit->record(
            'zrp.notice.sent',
            InvestigativeAccessService::AUDIT_SUBJECT,
            (string) $row['request_id'],
            purpose: InvestigativeAccessService::AUDIT_PURPOSE,
            context: [
                'notice_id' => $id,
                'subject_id' => (string) $row['subject_id'],
                'email_status' => $emailStatus ?? 'not_emailed',
                'deferral_count' => (int) $row['deferral_count'],
                'categories' => implode(',', $notice['scopes']),
            ],
        );

        return 1;
    }

    /**
     * The tenant-facing content of a notice: exactly what the email and the workspace show.
     *
     * @param array<string, mixed> $row findDetailed()/sentForTenantUser() row
     * @param array<string, array{profile_id: string, scopes: list<string>}> $viewed
     * @return array<string, mixed>
     */
    private function present(array $row, array $viewed): array
    {
        $scopes = $viewed[(string) $row['subject_id']]['scopes'] ?? InvestigativeAccessService::scopeList($row['approved_scope']);
        $institution = (string) $row['institution_name'];
        $reference = (string) $row['request_reference'];
        $contacts = array_values(array_filter([
            $row['institution_contact_email'] ?? null,
            $row['institution_contact_phone'] ?? null,
        ], static fn (mixed $v): bool => is_string($v) && trim($v) !== ''));

        return [
            'id' => (string) $row['id'],
            'institution_name' => $institution,
            'request_reference' => $reference,
            'scopes' => $scopes,
            'categories' => array_values(array_map(static fn (string $s): string => self::CATEGORY_LABELS[$s], $scopes)),
            'access_from' => $row['request_decided_at'] === null ? null : (string) $row['request_decided_at'],
            'access_until' => self::accessEndedAt($row),
            'sent_at' => $row['sent_at'] === null ? null : (string) $row['sent_at'],
            'read_at' => $row['read_at'] === null ? null : (string) $row['read_at'],
            'contacts' => array_map('strval', $contacts),
            'questions' => 'If you have questions about this access, contact ' . $institution
                . ($contacts === [] ? '' : ' (' . implode(', ', $contacts) . ')')
                . ' and quote reference ' . $reference . '. You can also ask the POTVMS administrators,'
                . ' who can confirm from the audit log what was viewed and when.',
        ];
    }

    /**
     * Plain-text paragraphs of the notice email. Built only from present(): no docket, purpose,
     * authorisation basis, names of police staff or case notes can reach it.
     *
     * @param array<string, mixed> $notice
     * @return list<string>
     */
    private function emailParagraphs(array $notice, string $displayName): array
    {
        return [
            'Hello ' . $displayName . ',',
            $notice['institution_name'] . ' viewed information from your POTVMS record under an approved investigative access'
                . ' request (reference ' . $notice['request_reference'] . '). The access was approved by a supervisor, limited to'
                . ' the information listed below and to a fixed period, and every view was recorded in the POTVMS audit log.',
            "Information viewed:\n- " . implode("\n- ", $notice['categories']),
            'Access period: ' . format_date($notice['access_from']) . ' to ' . format_date($notice['access_until']) . '.',
            $notice['questions'],
            'This notice is also kept in your POTVMS workspace under Notices.',
        ];
    }

    /**
     * Subjects of a request whose data was shown to the officer, from the `zrp.access.view`
     * audit trail: subject id → the tenant profile shown and the scopes viewed (canonical order).
     *
     * @return array<string, array{profile_id: string, scopes: list<string>}>
     */
    private function viewedSubjects(string $requestId): array
    {
        $viewed = [];
        foreach ($this->notices->accessViewContexts($requestId) as $json) {
            $context = json_decode($json, true);
            if (!is_array($context)) {
                continue;
            }
            $subjectId = $context['subject_id'] ?? null;
            $profileId = $context['tenant_profile_id'] ?? null;
            if (!is_string($subjectId) || !is_string($profileId) || ($context['record_found'] ?? true) !== true) {
                continue;
            }
            $scopes = InvestigativeAccessService::scopeList((string) ($context['scope'] ?? ''));
            $previous = $viewed[$subjectId]['scopes'] ?? [];
            $viewed[$subjectId] = [
                'profile_id' => $profileId,
                'scopes' => InvestigativeAccessService::scopeList(implode(',', array_merge($previous, $scopes))),
            ];
        }

        return $viewed;
    }
}
