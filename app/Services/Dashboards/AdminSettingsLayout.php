<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

/**
 * How the administrator's settings page presents the business limits: which card each setting sits
 * in, the name a person reads for it ("Longest ZRP access grant", never "Zrp max access days") and
 * the flash message after a save. Presentation only: the settings, their ranges and every audit
 * entry stay with App\Services\AdminSettingsService.
 */
final class AdminSettingsLayout
{
    /**
     * Cards in page order: key => [title, icon, lead, setting keys]. The lead explains every limit in
     * the card, so each field needs only its range and when it last changed.
     */
    public const GROUPS = [
        'certificates' => [
            'Certificates and checks',
            'certificate',
            'How long a certificate stays valid (never past its tenancy), and how long a tenant\'s Level 2 consent code works.',
            ['certificate_validity_days', 'consent_token_hours'],
        ],
        'households' => [
            'Households',
            'home-check',
            'How long a household proof of residence stays valid (never past the head of household\'s tenancy).',
            ['household_por_validity_days'],
        ],
        'accounts' => [
            'Accounts',
            'users',
            'When an account nobody signs in to is flagged for the access review, and how long a new tenant has to follow their registration link.',
            ['inactive_account_days', 'registration_verify_hours'],
        ],
        'zrp' => [
            'ZRP investigative access',
            'police-badge',
            'The longest single grant or extension, how long after access ends a tenant is told their record was viewed '
                . '(0 means at once), and the longest a supervisor may defer that notice at a time.',
            ['zrp_max_access_days', 'zrp_tenant_notice_days', 'zrp_notice_max_deferral_days'],
        ],
        'ratings' => [
            'Ratings',
            'star',
            'Ratings older than this are left out of the summaries landlords see in a tenant lookup.',
            ['rating_retention_months'],
        ],
    ];

    /** Setting key => the name the page and the flash message use. */
    public const LABELS = [
        'certificate_validity_days' => 'Certificate validity',
        'consent_token_hours' => 'Consent code lifetime',
        'inactive_account_days' => 'Access review after',
        'registration_verify_hours' => 'Registration link lifetime',
        'zrp_max_access_days' => 'Longest ZRP access grant',
        'zrp_tenant_notice_days' => 'ZRP tenant notice after',
        'zrp_notice_max_deferral_days' => 'Longest ZRP notice deferral',
        'rating_retention_months' => 'Rating retention',
        'household_por_validity_days' => 'Household proof validity',
    ];

    public static function label(string $key): string
    {
        return self::LABELS[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /**
     * The settings rows sorted into their cards, in page order. A setting no card names (a limit
     * added later) lands in a final "Other limits" card, so nothing editable is ever hidden.
     *
     * @param list<array<string, mixed>> $settings rows from AdminSettingsService::all()
     * @return list<array{key: string, title: string, icon: string, lead: string, settings: list<array<string, mixed>>}>
     */
    public static function groups(array $settings): array
    {
        $byKey = [];
        foreach ($settings as $row) {
            $byKey[(string) $row['key']] = $row + ['label' => self::label((string) $row['key'])];
        }
        $groups = [];
        foreach (self::GROUPS as $key => [$title, $icon, $lead, $keys]) {
            $rows = [];
            foreach ($keys as $settingKey) {
                if (isset($byKey[$settingKey])) {
                    $rows[] = $byKey[$settingKey];
                    unset($byKey[$settingKey]);
                }
            }
            if ($rows !== []) {
                $groups[] = ['key' => $key, 'title' => $title, 'icon' => $icon, 'lead' => $lead, 'settings' => $rows];
            }
        }
        if ($byKey !== []) {
            $groups[] = [
                'key' => 'other',
                'title' => 'Other limits',
                'icon' => 'settings',
                'lead' => 'Further business limits.',
                'settings' => array_values($byKey),
            ];
        }

        return $groups;
    }

    /**
     * Whether an administrator has ever changed a limit. A settings row nobody has changed still has no
     * updated_by (SettingsRepository::update() always records who saved it): it holds the value it was
     * installed with, and its updated_at is when it was installed. So the page says "never changed"
     * instead of stamping an installation date as a change.
     *
     * - changed: the settings an administrator has saved, newest first ([key, label, at]).
     * - unchanged: how many never were; installed: the earliest installation among those, or null.
     *
     * @param list<array<string, mixed>> $settings rows from AdminSettingsService::all()
     * @return array{changed: list<array{key: string, label: string, at: string}>, unchanged: int, total: int,
     *     installed: string|null, sentence: string}
     */
    public static function history(array $settings): array
    {
        $changed = [];
        $installed = null;
        foreach ($settings as $row) {
            $at = (string) ($row['updated_at'] ?? '');
            if (($row['updated_by'] ?? null) !== null) {
                $changed[] = ['key' => (string) $row['key'], 'label' => self::label((string) $row['key']), 'at' => $at];
            } elseif ($at !== '' && ($installed === null || $at < $installed)) {
                $installed = $at;
            }
        }
        usort($changed, static fn (array $a, array $b): int => [$b['at'], $a['label']] <=> [$a['at'], $b['label']]);
        $total = count($settings);
        $unchanged = $total - count($changed);
        // A date never breaks across lines ("15 May 2023" stays together on a phone).
        $day = static fn (string $at): string => str_replace(' ', "\u{00A0}", (new \DateTimeImmutable($at))->format('j M Y'));

        $sentence = match (true) {
            $total === 0 => '',
            $changed === [] => 'No limit has been changed since installation'
                . ($installed !== null ? ' on ' . $day($installed) : '') . ': each holds its default.',
            default => $changed[0]['label'] . ' was changed last, on ' . $day($changed[0]['at']) . '.'
                . ($unchanged > 0 ? ' ' . $unchanged . ' of ' . $total . ' limits have never been changed.' : ''),
        };

        return ['changed' => $changed, 'unchanged' => $unchanged, 'total' => $total, 'installed' => $installed, 'sentence' => $sentence];
    }

    /**
     * The flash message after a save: "Saved 2 changes: Certificate validity and the kyc purpose."
     *
     * @param array{settings: list<string>, purposes: list<string>} $changed
     */
    public static function savedMessage(array $changed): string
    {
        $names = array_map(static fn (string $key): string => self::label($key), $changed['settings']);
        foreach ($changed['purposes'] as $code) {
            $names[] = 'the ' . $code . ' purpose';
        }
        $n = count($names);
        if ($n === 0) {
            return 'No settings were changed.';
        }
        $list = $n === 1 ? $names[0] : implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[$n - 1];

        return 'Saved ' . ($n === 1 ? '1 change' : $n . ' changes') . ': ' . $list . '.';
    }
}
