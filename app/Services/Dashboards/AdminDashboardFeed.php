<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Repositories\Analytics\AdminAnalyticsRepository;

/**
 * "Recent activity" on the administrator's dashboard: the newest platform events, written as sentences.
 * Administrators may read the whole audit log (/audit) and every record behind these events on the admin
 * pages, so the feed never widens what they see; it narrows it on purpose:
 *   - work events come from the records themselves (registrations, identity checks and changes,
 *     certificate requests and certificates, properties, institutions, rating disputes), so the feed is
 *     complete whether or not the audit log reaches back that far;
 *   - administration and security events come from the audit log (account and institution changes,
 *     settings, key rotation, lockouts, refused pages, failed jobs); never page views or searches;
 *   - no investigative (ZRP) activity and no institutional certificate checks (those are charted);
 *   - staff are named by display name, a tenant's own action says "A tenant", and subjects appear only by
 *     their human reference: never an internal id, a context field, a stated purpose or an address.
 * The caller (AdminDashboardService) guards and audits; this class only reads and presents.
 */
final class AdminDashboardFeed
{
    /** How far back the feed looks. */
    public const WINDOW_DAYS = 30;

    /**
     * Events read from the records (AdminAnalyticsRepository::recentPlatformEvents): kind => [who when no
     * staff member is recorded, phrase, icon, tone (outcomes only), whether the actor is the tenant].
     */
    private const RECORDS = [
        'tenant.register' => ['A new tenant', 'registered as', 'user', '', true],
        'identity.check' => ['An administrator', 'checked the identity of', 'id-card', 'is-good', false],
        'identity.change.approved' => ['An administrator', 'approved an identity change for', 'id-card', 'is-good', false],
        'identity.change.rejected' => ['An administrator', 'declined an identity change for', 'id-card', '', false],
        'verification_request.create' => ['A tenant', 'requested a certificate:', 'inbox', '', true],
        'verification_request.reject' => ['An administrator', 'declined certificate request', 'x', '', false],
        'certificate.issue' => ['An administrator', 'issued certificate', 'certificate', 'is-good', false],
        'certificate.revoke' => ['The system', 'revoked certificate', 'x-circle', 'is-bad', false],
        'property.create' => ['A landlord', 'registered property', 'building', '', false],
        'property.endorsed' => ['An administrator', 'endorsed property', 'check', 'is-good', false],
        'property.rejected' => ['An administrator', 'declined the endorsement of', 'x', '', false],
        'institution.create' => ['An administrator', 'onboarded', 'institution', '', false],
        'rating.dispute' => ['A tenant', 'disputed the rating on tenancy', 'flag', 'is-warning', true],
    ];

    /**
     * Audit events recorded with outcome success that no record dates: action => [phrase, phrase when the
     * subject has no reference, icon, tone (only for an outcome), subject type whose reference is shown].
     */
    private const SUCCEEDED = [
        'identity.review.reject' => ['sent an identity back to', 'sent an identity back to its tenant', 'id-card', 'is-warning', 'tenant_profile'],
        'identity.conflict_resolve' => ['resolved an identity conflict for', 'resolved an identity conflict', 'id-card', '', 'tenant_profile'],
        'identity.conflict_reject' => ['rejected the identity claim of', 'rejected an identity claim', 'id-card', '', 'tenant_profile'],
        'tenancy.dispute' => ['disputed tenancy', 'disputed a tenancy', 'alert-triangle', 'is-warning', 'tenancy'],
        'tenancy.dispute_resolved' => ['resolved the dispute on tenancy', 'resolved a tenancy dispute', 'check', '', 'tenancy'],
        'property.transfer' => ['moved the management of', 'moved the management of a property', 'building', '', 'property'],
        'institution.update' => ['updated institution', 'updated an institution', 'institution', '', 'institution'],
        'institution.suspend' => ['suspended institution', 'suspended an institution', 'lock', 'is-bad', 'institution'],
        'institution.reactivate' => ['reactivated institution', 'reactivated an institution', 'institution', '', 'institution'],
        'account.create' => ['created the account', 'created an account', 'user-check', '', 'user'],
        'account.suspend' => ['suspended the account', 'suspended an account', 'lock', 'is-bad', 'user'],
        'account.deactivate' => ['deactivated the account', 'deactivated an account', 'lock', '', 'user'],
        'account.reactivate' => ['reactivated the account', 'reactivated an account', 'key', '', 'user'],
        'account.role_change' => ['changed the institution role of', 'changed an institution role', 'users', '', 'user'],
        'account.mfa_reset' => ['reset two-step sign-in for', 'reset two-step sign-in for an account', 'shield', 'is-warning', 'user'],
        'account.reset_link_issued' => ['issued a password reset link for', 'issued a password reset link', 'key', '', 'user'],
        'account.access_confirmed' => ['confirmed continued access for', 'confirmed an account is still needed', 'user-check', '', 'user'],
        'rating.moderate' => ['moderated the rating comment on tenancy', 'moderated a rating comment', 'star', '', 'rating'],
        'rating.dispute_resolved' => ['resolved the rating dispute on tenancy', 'resolved a rating dispute', 'star', '', 'rating'],
        'settings.update' => ['changed the setting', 'changed a platform setting', 'settings', '', 'setting'],
        'security.key_rotation' => ['rotated the encryption keys', 'rotated the encryption keys', 'key', '', null],
    ];

    /** Events recorded as refused. */
    private const DENIED = [
        'auth.lockout' => ['Sign-in was locked after repeated failures for', 'Sign-in was locked after repeated failures', 'lock', 'is-bad', 'user'],
        'security.access_denied' => ['was refused a page outside their role', 'was refused a page outside their role', 'shield', 'is-bad', null],
    ];

    /** Events recorded as failed. */
    private const FAILED = [
        'cron.run' => ['Scheduled job failed:', 'A scheduled job failed', 'alert-triangle', 'is-bad', 'job'],
    ];

    /** Sentences that name no actor: the phrase is the whole sentence. */
    private const NO_ACTOR = ['auth.lockout', 'cron.run'];

    public function __construct(private readonly AdminAnalyticsRepository $analytics)
    {
    }

    /**
     * The newest events, newest first. Consecutive entries with the same sentence are shown once ("times"
     * counts them); consecutive entries of the same kind by the same person on the same day are shown once
     * with the newest reference ("more" counts the others). "at" is the newest of them.
     *
     * @return list<array{icon: string, tone: string, who: string, what: string, ref: string, times: int, more: int, at: string, ago: string}>
     */
    public function recent(string $now, int $limit = 7): array
    {
        $since = (new \DateTimeImmutable($now))->modify('-' . self::WINDOW_DAYS . ' days')->format('Y-m-d H:i:s');
        // Room for repeats and bursts: they collapse into one line each.
        $events = array_merge($this->recordEvents($since, $limit * 4), $this->auditEvents($since, $limit * 4));
        usort($events, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        $items = [];
        foreach ($events as $event) {
            $last = array_key_last($items);
            if ($last !== null && $items[$last]['kind'] === $event['kind'] && $items[$last]['who'] === $event['who']) {
                if ($items[$last]['ref'] === $event['ref'] && $items[$last]['more'] === 0) {
                    $items[$last]['times']++;
                    continue;
                }
                if ($items[$last]['times'] === 1 && substr($items[$last]['at'], 0, 10) === substr($event['at'], 0, 10)) {
                    $items[$last]['more']++;
                    continue;
                }
            }
            if (count($items) === $limit) {
                break;
            }
            $items[] = $event + ['times' => 1, 'more' => 0, 'ago' => self::ago($event['at'], $now)];
        }

        return array_map(static function (array $item): array {
            unset($item['kind']);

            return $item;
        }, $items);
    }

    /**
     * "just now", "12 min ago", "3 h ago" (today), "Yesterday", "4 days ago", then the date.
     */
    public static function ago(string $at, string $now): string
    {
        $then = new \DateTimeImmutable(substr($at, 0, 19));
        $current = new \DateTimeImmutable($now);
        $seconds = $current->getTimestamp() - $then->getTimestamp();
        if ($seconds < 60) {
            return 'just now';
        }
        $days = (int) $then->setTime(0, 0)->diff($current->setTime(0, 0))->days;
        if ($days === 0) {
            return $seconds < 3600 ? intdiv($seconds, 60) . ' min ago' : intdiv($seconds, 3600) . ' h ago';
        }
        if ($days === 1) {
            return 'Yesterday';
        }

        return $days < 7 ? $days . ' days ago' : $then->format('j M');
    }

    /**
     * @return list<array{kind: string, icon: string, tone: string, who: string, what: string, ref: string, at: string}>
     */
    private function recordEvents(string $since, int $limit): array
    {
        $out = [];
        foreach ($this->analytics->recentPlatformEvents($since, $limit, $limit) as $row) {
            $template = self::RECORDS[$row['kind']] ?? null;
            if ($template === null) {
                continue;
            }
            [$fallback, $phrase, $icon, $tone, $tenantAction] = $template;
            $out[] = [
                'kind' => $row['kind'],
                'icon' => $icon,
                'tone' => $tone,
                // A tenant acting on their own record is never named here.
                'who' => $tenantAction ? $fallback : ($row['actor'] ?? $fallback),
                'what' => $phrase,
                'ref' => $row['ref'],
                'at' => $row['at'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array{kind: string, icon: string, tone: string, who: string, what: string, ref: string, at: string}>
     */
    private function auditEvents(string $since, int $limit): array
    {
        $rows = $this->analytics->recentAuditEvents(
            array_keys(self::SUCCEEDED),
            array_keys(self::DENIED),
            array_keys(self::FAILED),
            $since,
            $limit,
        );

        $subjects = [];
        $ratings = [];
        foreach ($rows as $row) {
            $kind = self::template($row)[4];
            $id = self::subjectId($row, $kind);
            if ($id === null) {
                continue;
            }
            if ($kind === 'rating') {
                $ratings[] = $id;
            } elseif ($kind !== 'setting' && $kind !== 'job') {
                $subjects[] = ['type' => (string) $kind, 'id' => $id];
            }
        }
        $references = $this->analytics->subjectReferences($subjects)
            + $this->analytics->linkedReferences(array_values(array_unique($ratings)), []);

        $out = [];
        foreach ($rows as $row) {
            [$phrase, $bare, $icon, $tone, $kind] = self::template($row);
            $id = self::subjectId($row, $kind);
            $ref = match (true) {
                $id === null => '',
                // A setting key or a job name is neither personal nor an internal id.
                $kind === 'setting' => str_replace('_', ' ', $id),
                $kind === 'job' => $id,
                default => $references[$kind . '|' . $id] ?? '',
            };
            $action = (string) $row['action'];
            $out[] = [
                'kind' => $action . '/' . (string) $row['outcome'],
                'icon' => $icon,
                'tone' => $tone,
                'who' => in_array($action, self::NO_ACTOR, true) ? '' : self::actor($row),
                'what' => $ref !== '' ? $phrase : $bare,
                'ref' => $ref,
                'at' => substr((string) $row['created_at'], 0, 19),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string|null}
     */
    private static function template(array $row): array
    {
        $action = (string) $row['action'];
        $fallback = ['recorded an event', 'recorded an event', 'activity', '', null];

        return match ((string) $row['outcome']) {
            'denied' => self::DENIED[$action] ?? $fallback,
            'failed' => self::FAILED[$action] ?? $fallback,
            default => self::SUCCEEDED[$action] ?? $fallback,
        };
    }

    /**
     * The entry's subject id when it is the kind of subject the sentence names.
     *
     * @param array<string, mixed> $row
     */
    private static function subjectId(array $row, ?string $kind): ?string
    {
        if ($kind === null || $row['subject_id'] === null || (string) $row['subject_type'] !== $kind) {
            return null;
        }

        return (string) $row['subject_id'];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function actor(array $row): string
    {
        // Staff are named; a tenant never is (the same rule as the record events above).
        if ($row['actor_name'] !== null && (string) $row['actor_role'] !== 'tenant') {
            return (string) $row['actor_name'];
        }

        return match ((string) $row['actor_role']) {
            'tenant' => 'A tenant',
            'landlord' => 'A landlord',
            'platform_admin' => 'An administrator',
            'institution.verifier' => 'A verifier',
            'institution.auditor' => 'An auditor',
            'system' => 'The system',
            default => 'Someone',
        };
    }
}
