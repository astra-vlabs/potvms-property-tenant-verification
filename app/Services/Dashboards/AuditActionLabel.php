<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

/**
 * Readable labels for audit action codes (pure): "zrp.request.submit" reads "ZRP request submitted",
 * "security.access_denied" reads "Access denied". The code itself is always shown beside the label
 * on screen and is what filters and exports use; the label only helps a reader scan the list.
 */
final class AuditActionLabel
{
    /** Exact phrases for the commonest and least guessable actions. */
    private const ACTIONS = [
        'auth.login' => 'Signed in',
        'auth.login_failed' => 'Sign-in failed',
        'auth.lockout' => 'Account locked after failed sign-ins',
        'auth.logout' => 'Signed out',
        'auth.recovery_request' => 'Password recovery requested',
        'security.access_denied' => 'Access denied',
        'security.csrf_rejected' => 'Form rejected (expired security token)',
        'security.throttled' => 'Too many attempts (rate limited)',
        'audit.search' => 'Audit log searched',
        'audit.export' => 'Audit log exported',
        'report.view' => 'Report viewed',
        'report.export' => 'Report exported',
        'public_verify.lookup' => 'Public certificate check',
        'cron.run' => 'Scheduled job ran',
    ];

    /** How the first segment of a code reads. */
    private const AREAS = [
        'account' => 'Account',
        'admin' => 'Administration',
        'audit' => 'Audit log',
        'auth' => 'Sign-in',
        'backup' => 'Backup',
        'certificate' => 'Certificate',
        'consent' => 'Consent code',
        'cron' => 'Scheduled job',
        'document' => 'Document',
        'identity' => 'Identity',
        'institution' => 'Institution',
        'landlord' => 'Landlord',
        'mfa' => 'Two-step sign-in',
        'property' => 'Property',
        'public_verify' => 'Public check',
        'rating' => 'Rating',
        'report' => 'Report',
        'security' => 'Security',
        'settings' => 'Settings',
        'system' => 'System',
        'tenancy' => 'Tenancy',
        'tenant' => 'Tenant',
        'user' => 'User',
        'verification' => 'Verification',
        'verification_record' => 'Verification record',
        'verification_request' => 'Certificate request',
        'zrp' => 'ZRP',
    ];

    /** Final segments that are verbs (or page names), in the past tense. */
    private const VERBS = [
        'activate' => 'activated', 'approve' => 'approved', 'close' => 'closed', 'confirm' => 'confirmed',
        'create' => 'created', 'dashboard' => 'dashboard viewed', 'decide' => 'decided', 'defer' => 'deferred',
        'delete' => 'deleted', 'deny' => 'denied', 'dispute' => 'disputed', 'download' => 'downloaded',
        'end' => 'ended', 'endorse' => 'endorsed', 'enrol' => 'enrolled', 'export' => 'exported',
        'extend' => 'extended', 'flag' => 'flagged', 'invite' => 'invited', 'issue' => 'issued',
        'list' => 'list viewed', 'lookup' => 'looked up', 'moderate' => 'moderated', 'note' => 'note added',
        'register' => 'registered', 'reject' => 'rejected', 'request' => 'requested', 'resend' => 'resent',
        'reset' => 'reset', 'resolve' => 'resolved', 'revoke' => 'revoked', 'run' => 'ran', 'search' => 'searched',
        'send' => 'sent', 'show' => 'viewed', 'submit' => 'submitted', 'suspend' => 'suspended',
        'update' => 'updated', 'upload' => 'uploaded', 'verify' => 'verified', 'view' => 'viewed',
    ];

    public static function label(string $action): string
    {
        $action = strtolower(trim($action));
        if (isset(self::ACTIONS[$action])) {
            return self::ACTIONS[$action];
        }
        $parts = array_values(array_filter(explode('.', $action), static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            return 'Unknown action';
        }
        $area = array_shift($parts);
        $words = [self::AREAS[$area] ?? str_replace('_', ' ', $area)];
        $last = array_pop($parts);
        foreach ($parts as $part) {
            $words[] = str_replace('_', ' ', $part);
        }
        if ($last !== null) {
            $words[] = self::VERBS[$last] ?? str_replace('_', ' ', $last);
        }
        $text = implode(' ', $words);

        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
