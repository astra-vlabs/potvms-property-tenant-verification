<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\ValidationException;
use App\Repositories\SettingsRepository;
use App\Services\Guards\PlatformGuard;

/**
 * Platform settings and reference data editable by the administrator (§5.14): certificate
 * validity, ZRP access cap, rating retention, inactive-account threshold, consent code
 * lifetime, registration verification window (hours a self-registered tenant has to follow
 * the emailed link), ZRP tenant notice delay (0 = as soon as access ends) and the longest
 * single deferral of such a notice, plus the controlled list of verification purposes (§5.7).
 *
 * - Every setting is a whole number within a fixed range (RANGES). A change is audited as
 *   settings.update with the old and new value of each changed key.
 * - Verification purposes: the administrator edits each label and activates or deactivates
 *   it. Codes are fixed (verification records reference them), at least one purpose stays
 *   active, and "other" always requires the verifier to state the purpose in text. Each
 *   changed purpose is audited as settings.update with its code and old/new label and active
 *   flag (labels are reference data, not personal data).
 * - [Blueprint decision] The three rating criteria (rent payment, property care, lease
 *   compliance) are fixed by design: they are columns of the ratings table, not reference
 *   data, so they are documented on the settings page but not editable there.
 */
final class AdminSettingsService
{
    /** The purpose that always needs free text from the verifier. */
    public const OTHER_PURPOSE = 'other';

    /** Where a refused save returns to. */
    private const BACK = '/admin/settings';

    public const PURPOSE_LABEL_MIN = 3;
    public const PURPOSE_LABEL_MAX = 100;

    /** key => [min, max, unit] */
    public const RANGES = [
        'certificate_validity_days' => [1, 365, 'days'],
        'zrp_max_access_days' => [1, 30, 'days'],
        'rating_retention_months' => [1, 120, 'months'],
        'inactive_account_days' => [7, 3650, 'days'],
        'consent_token_hours' => [1, 720, 'hours'],
        'registration_verify_hours' => [1, 168, 'hours'],
        'zrp_tenant_notice_days' => [0, 365, 'days'],
        'zrp_notice_max_deferral_days' => [1, 365, 'days'],
        'household_por_validity_days' => [1, 365, 'days'],
    ];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Settings $cache,
        private readonly PlatformGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
    ) {
    }

    /**
     * Editable settings with their ranges, and every verification purpose. Audited as settings.view.
     *
     * @return array{settings: list<array<string, mixed>>, purposes: list<array<string, mixed>>}
     */
    public function all(AuthUser $admin): array
    {
        $this->guard->authorize($admin, 'settings.view', []);

        return $this->db->transaction(function () use ($admin): array {
            $rows = [];
            foreach ($this->settings->all() as $row) {
                $this->guard->authorize($admin, 'settings.view', $row);
                if (!isset(self::RANGES[$row['key']])) {
                    continue;
                }
                [$min, $max, $unit] = self::RANGES[$row['key']];
                $rows[] = $row + ['min' => $min, 'max' => $max, 'unit' => $unit];
            }
            $purposes = $this->settings->allPurposes();
            $this->audit->record('settings.view', context: ['count' => count($rows), 'purposes' => count($purposes)]);

            return ['settings' => $rows, 'purposes' => $purposes];
        });
    }

    /**
     * Save the whole settings page at once: business limits and verification purposes are checked
     * together and nothing is written unless every value passes. Each change is audited exactly as
     * update() and updatePurposes() audit it, all in one transaction. $purposes null (a form without
     * the purposes table) leaves the purposes untouched.
     *
     * @param array<string, mixed> $values key => submitted value
     * @param mixed $purposes code => ['label' => string, 'active' => '1' when ticked], or null
     * @return array{settings: list<string>, purposes: list<string>} the keys and codes that changed
     * @throws ValidationException when a value is out of range, a label is invalid or no purpose would stay active
     */
    public function save(AuthUser $admin, array $values, mixed $purposes): array
    {
        $this->guard->authorize($admin, 'settings.update', []);
        [$clean, $errors] = $this->cleanLimits($values);

        $changed = $this->db->transaction(function () use ($admin, $clean, $errors, $purposes): array {
            $planned = [];
            if ($purposes !== null) {
                [$planned, $purposeErrors] = $this->planPurposes($admin, is_array($purposes) ? $purposes : []);
                $errors += $purposeErrors;
            }
            if ($errors !== []) {
                throw new ValidationException($errors, self::BACK);
            }
            if ($purposes !== null) {
                self::assertOneActive($planned);
            }

            return ['settings' => $this->writeLimits($admin, $clean), 'purposes' => $this->writePurposes($planned)];
        });
        $this->cache->refresh();

        return $changed;
    }

    /**
     * Save verification purpose labels and active flags. Returns the codes that changed.
     *
     * @param mixed $input code => ['label' => string, 'active' => '1' when ticked] from the form;
     *                     codes missing from the input are left unchanged, unknown codes ignored
     * @return list<string>
     * @throws ValidationException when a label is out of range or no purpose would stay active
     */
    public function updatePurposes(AuthUser $admin, mixed $input): array
    {
        $this->guard->authorize($admin, 'settings.update', []);
        $input = is_array($input) ? $input : [];

        return $this->db->transaction(function () use ($admin, $input): array {
            [$planned, $errors] = $this->planPurposes($admin, $input);
            if ($errors !== []) {
                throw new ValidationException($errors, self::BACK);
            }
            self::assertOneActive($planned);

            return $this->writePurposes($planned);
        });
    }

    /**
     * Save changed values. Returns the keys that changed.
     *
     * @param array<string, mixed> $values key => submitted value
     * @return list<string>
     * @throws ValidationException when a value is not a whole number within its range
     */
    public function update(AuthUser $admin, array $values): array
    {
        $this->guard->authorize($admin, 'settings.update', []);
        [$clean, $errors] = $this->cleanLimits($values);
        if ($errors !== []) {
            throw new ValidationException($errors, self::BACK);
        }

        $changed = $this->db->transaction(fn (): array => $this->writeLimits($admin, $clean));
        $this->cache->refresh();

        return $changed;
    }

    /**
     * Every business limit as a whole number within its range, and an error for each that is not.
     *
     * @param array<string, mixed> $values
     * @return array{0: array<string, string>, 1: array<string, list<string>>} clean values, errors
     */
    private function cleanLimits(array $values): array
    {
        $errors = [];
        $clean = [];
        foreach (self::RANGES as $key => [$min, $max]) {
            $raw = is_scalar($values[$key] ?? null) ? trim((string) $values[$key]) : '';
            $int = filter_var($raw, FILTER_VALIDATE_INT);
            if ($int === false || $int < $min || $int > $max) {
                $errors[$key] = ["Enter a whole number from {$min} to {$max}."];
                continue;
            }
            $clean[$key] = (string) $int;
        }

        return [$clean, $errors];
    }

    /**
     * Write the limits that changed, auditing each with its old and new value. Runs inside the
     * caller's transaction.
     *
     * @param array<string, string> $clean
     * @return list<string>
     */
    private function writeLimits(AuthUser $admin, array $clean): array
    {
        $current = [];
        foreach ($this->settings->all() as $row) {
            $current[(string) $row['key']] = $row;
        }
        $changed = [];
        foreach ($clean as $key => $value) {
            $row = $current[$key] ?? null;
            if ($row === null) {
                continue;
            }
            $this->guard->authorize($admin, 'settings.update', $row);
            if ((string) $row['value'] === $value) {
                continue;
            }
            $this->settings->update($key, $value, $admin->id);
            $this->audit->record('settings.update', 'setting', $key, context: ['old' => (string) $row['value'], 'new' => $value]);
            $changed[] = $key;
        }

        return $changed;
    }

    /**
     * Each purpose's new label and active flag, and an error for each label out of range. Runs inside
     * the caller's transaction (the purpose rows are read for update).
     *
     * @param array<mixed> $input
     * @return array{0: array<string, array{row: array<string, mixed>, new: array{label: string, active: bool}}>,
     *     1: array<string, list<string>>} planned changes, errors
     */
    private function planPurposes(AuthUser $admin, array $input): array
    {
        $errors = [];
        $planned = [];
        foreach ($this->settings->allPurposes(true) as $row) {
            $code = (string) $row['code'];
            $this->guard->authorize($admin, 'settings.update', $row);
            $new = ['label' => (string) $row['label'], 'active' => (int) $row['active'] === 1];
            $submitted = $input[$code] ?? null;
            if (is_array($submitted)) {
                $raw = is_scalar($submitted['label'] ?? null) ? (string) $submitted['label'] : '';
                $label = trim((string) preg_replace('/\s+/u', ' ', $raw));
                $length = mb_strlen($label);
                if ($length < self::PURPOSE_LABEL_MIN || $length > self::PURPOSE_LABEL_MAX) {
                    $errors['purpose_' . $code] = [sprintf(
                        'Enter a label of %d to %d characters for "%s".',
                        self::PURPOSE_LABEL_MIN,
                        self::PURPOSE_LABEL_MAX,
                        $row['label'],
                    )];
                    continue;
                }
                $new = ['label' => $label, 'active' => ($submitted['active'] ?? '') === '1'];
            }
            $planned[$code] = ['row' => $row, 'new' => $new];
        }

        return [$planned, $errors];
    }

    /**
     * @param array<string, array{row: array<string, mixed>, new: array{label: string, active: bool}}> $planned
     * @throws ValidationException when no purpose would stay active
     */
    private static function assertOneActive(array $planned): void
    {
        if (array_filter($planned, static fn (array $p): bool => $p['new']['active']) === []) {
            throw ValidationException::withMessage('purposes', 'At least one verification purpose must stay active.', self::BACK);
        }
    }

    /**
     * Write the purposes that changed, auditing each with its code and old and new label and flag.
     * Runs inside the caller's transaction.
     *
     * @param array<string, array{row: array<string, mixed>, new: array{label: string, active: bool}}> $planned
     * @return list<string>
     */
    private function writePurposes(array $planned): array
    {
        $changed = [];
        foreach ($planned as $code => ['row' => $row, 'new' => $new]) {
            $old = ['label' => (string) $row['label'], 'active' => (int) $row['active'] === 1];
            // "other" always asks the verifier to state the purpose, whatever is stored.
            $requiresText = $code === self::OTHER_PURPOSE || (int) $row['requires_text'] === 1;
            if ($old === $new && $requiresText === ((int) $row['requires_text'] === 1)) {
                continue;
            }
            $this->settings->updatePurpose((string) $code, $new['label'], $new['active'], $requiresText);
            $this->audit->record('settings.update', 'verification_purpose', (string) $code, context: [
                'code' => $code,
                'old' => $old,
                'new' => $new,
            ]);
            $changed[] = (string) $code;
        }

        return $changed;
    }
}
