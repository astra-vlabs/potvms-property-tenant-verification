<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

/**
 * The one vocabulary for charts of institutional checks (FR9, O4, §5.12): which outcomes count as
 * verified, the words and status colour of each outcome that did not verify, and the words for
 * how a certificate was looked up. The verifier's dashboard, its verification history and the
 * verify result read these, so the same check is described the same way on every page; the
 * administrator's institution page and the reports use the same words.
 *
 * Constants only: no data, no behaviour.
 */
final class InstitutionCheckLabels
{
    /** Outcomes that count as verified: a currently valid certificate, or (Level 2) past residence confirmed. */
    public const VERIFIED = ['verified_current', 'verified_historical'];

    /**
     * Outcomes that did not verify, in stacking order (the validated status order), with their status.
     * A Level 2 consent check that could not be confirmed (not_verified) folds into the no-match series,
     * named NOT_CONFIRMED where an institution can run consent checks. Each status is the one
     * chart_status('outcome', …) derives from the badge (docs/design-system.md §3): no match is a neutral
     * pill, so its series is the neutral grey ('none'), never the vermilion 'serious' step.
     */
    public const NOT_VERIFIED = [
        'certificate_expired' => ['Certificate expired', 'warning'],
        'no_match' => ['No match', 'none'],
        'certificate_revoked' => ['Certificate revoked', 'critical'],
    ];

    public const NOT_CONFIRMED = 'No match or not confirmed';

    /**
     * Every recorded outcome in words, for filters and headings. A single check reads more precisely
     * (a verified_current check is "Certificate valid", or "Residence confirmed" with a consent code):
     * see checkText().
     */
    public const OUTCOMES = [
        'verified_current' => 'Valid or residence confirmed',
        'verified_historical' => 'Past residence only',
        'certificate_expired' => 'Certificate expired',
        'certificate_revoked' => 'Certificate revoked',
        'not_verified' => 'Not verified',
        'no_match' => 'No match',
    ];

    /** How the certificate was looked up, in the order the verify form offers them. */
    public const LOOKUPS = [
        'certificate_reference' => 'Certificate reference',
        'qr_token' => 'QR code scan',
        'consent' => 'Consent code',
    ];

    /**
     * The words for one check's outcome: "Residence confirmed" for a consented current match,
     * "Certificate valid" for any other current match, otherwise the outcome's words.
     */
    public static function checkText(string $outcome, string $lookupType): string
    {
        if ($outcome === 'verified_current') {
            return $lookupType === 'consent' ? 'Residence confirmed' : 'Certificate valid';
        }

        return self::OUTCOMES[$outcome] ?? ucfirst(str_replace('_', ' ', $outcome));
    }

    /**
     * The series key an outcome that did not verify is counted under ('verified' for VERIFIED outcomes).
     */
    public static function seriesOf(string $outcome): string
    {
        return match (true) {
            in_array($outcome, self::VERIFIED, true) => 'verified',
            isset(self::NOT_VERIFIED[$outcome]) => $outcome,
            default => 'no_match',
        };
    }
}
