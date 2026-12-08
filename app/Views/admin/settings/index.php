<?php
/**
 * Platform settings and reference data: the business limits in cards (certificates and checks,
 * accounts, ZRP investigative access, ratings with the fixed rating criteria), then the verification
 * purposes. One form and one save bar: the limits and the purposes are checked together and nothing
 * is saved unless every value passes.
 *
 * @var list<array{key: string, title: string, icon: string, lead: string, settings: list<array<string, mixed>>}> $groups
 *     AdminSettingsLayout::groups(): each setting has key, label, value, description, min, max, unit, updated_by, updated_at
 * @var array{changed: list<array<string, string>>, unchanged: int, total: int, installed: string|null, sentence: string} $history
 *     AdminSettingsLayout::history()
 * @var list<array<string, mixed>> $purposes  code, label, requires_text, active, sort_order
 * @var string $otherPurpose  code of the purpose that always needs a stated purpose
 */

// Card widths: two cards of two limits side by side, then the three ZRP limits and the ratings card
// (its limit beside the fixed criteria) across the page.
$spans = ['certificates' => 'span-6', 'accounts' => 'span-6'];
$thisYear = date('Y');
$changedOn = static function (string $at) use ($thisYear): string {
    $date = new DateTimeImmutable($at);

    return $date->format($date->format('Y') === $thisYear ? 'j M' : 'j M Y');
};
// Only a limit an administrator saved says when it changed; one nobody changed holds its installed
// default, and the history line under the heading says so once for all of them.
?>
<div class="page-header">
    <div>
        <h1>Settings</h1>
        <p class="muted mb-0">Business limits and reference data used across POTVMS. Every change is recorded in the audit log with its old and new value.</p>
        <?php if ($history['sentence'] !== ''): ?>
            <p class="ws-admin-set-history"><?= icon('clock') ?><span><?= e($history['sentence']) ?></span></p>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<form method="post" action="<?= e(url('/admin/settings')) ?>" class="form-wide ws-admin-settings" novalidate>
    <?= csrf_field() ?>
    <?= method_field('PUT') ?>

    <div class="dash">
        <?php foreach ($groups as $group): ?>
            <section class="card ws-admin-set-card <?= e($spans[$group['key']] ?? 'span-12') ?>" aria-labelledby="set-<?= e($group['key']) ?>">
                <div class="ws-admin-set-head">
                    <span class="ws-admin-set-icon"><?= icon($group['icon']) ?></span>
                    <div>
                        <h2 id="set-<?= e($group['key']) ?>"><?= e($group['title']) ?></h2>
                        <p class="muted"><?= e($group['lead']) ?></p>
                    </div>
                </div>
                <div class="ws-admin-set-body<?= $group['key'] === 'ratings' ? ' ws-admin-set-split' : '' ?>">
                    <div class="ws-admin-set-fields">
                        <?php foreach ($group['settings'] as $setting): ?>
                            <?php
                            $key = (string) $setting['key'];
                            $changed = ($setting['updated_by'] ?? null) !== null;
                            ?>
                            <div class="field ws-admin-set-field<?= error($key) !== null ? ' has-error' : '' ?>">
                                <label for="<?= e($key) ?>"><?= e($setting['label']) ?></label>
                                <div class="ws-admin-num">
                                    <input id="<?= e($key) ?>" name="<?= e($key) ?>" type="number" inputmode="numeric" required
                                           min="<?= e($setting['min']) ?>" max="<?= e($setting['max']) ?>" step="1"
                                           value="<?= e(old($key, (string) $setting['value'])) ?>" aria-describedby="<?= e($key) ?>_hint">
                                    <span class="ws-admin-unit" aria-hidden="true"><?= e($setting['unit']) ?></span>
                                </div>
                                <span class="hint" id="<?= e($key) ?>_hint"><span class="sr-only"><?= e($setting['description']) ?>. Measured in <?= e($setting['unit']) ?>. </span>Allowed <?= e($setting['min']) ?>–<?= e($setting['max']) ?><?php if ($changed): ?> · <span class="ws-admin-set-changed">changed <?= e($changedOn((string) $setting['updated_at'])) ?></span><?php else: ?><span class="sr-only"> · never changed</span><?php endif; ?></span>
                                <?php if (error($key) !== null): ?><span class="error-text"><?= e(error($key)) ?></span><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($group['key'] === 'ratings'): ?>
                        <div class="ws-admin-set-note">
                            <h3>Rating criteria</h3>
                            <ul class="ws-admin-criteria">
                                <li>Rent payment</li>
                                <li>Property care</li>
                                <li>Lease compliance</li>
                            </ul>
                            <p>Each scored from 1 to 5. The criteria are fixed by design: each one is a column of the ratings table, so ratings stay comparable over time, and changing them needs a database migration.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <section class="card span-12 ws-admin-set-card" aria-labelledby="set-purposes">
            <div class="ws-admin-set-head">
                <span class="ws-admin-set-icon"><?= icon('clipboard-check') ?></span>
                <div>
                    <h2 id="set-purposes">Verification purposes</h2>
                    <p class="muted">
                        What an institution verifier chooses from before checking a certificate. A purpose switched off disappears from the
                        verification form but stays on past records. At least one stays on, and "<?= e($otherPurpose) ?>" always asks the
                        verifier to state the purpose in words.
                    </p>
                </div>
            </div>
            <?php if (error('purposes') !== null): ?>
                <p class="error-text"><?= e(error('purposes')) ?></p>
            <?php endif; ?>
            <div class="table-wrap">
                <table class="table ws-admin-purposes">
                    <thead>
                    <tr>
                        <th scope="col">Code</th>
                        <th scope="col">Label shown to verifiers</th>
                        <th scope="col">Stated purpose</th>
                        <th scope="col">Active</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($purposes as $purpose): ?>
                        <?php
                        $code = (string) $purpose['code'];
                        $field = 'purpose_' . $code;
                        $active = (int) $purpose['active'] === 1;
                        ?>
                        <tr>
                            <td><code><?= e($code) ?></code></td>
                            <td>
                                <div class="field mb-0<?= error($field) !== null ? ' has-error' : '' ?>">
                                    <label for="<?= e($field) ?>_label" class="sr-only">Label for <?= e($code) ?></label>
                                    <input id="<?= e($field) ?>_label" name="purposes[<?= e($code) ?>][label]" type="text" required maxlength="100"
                                           value="<?= e($purpose['label']) ?>">
                                    <?php if (error($field) !== null): ?><span class="error-text"><?= e(error($field)) ?></span><?php endif; ?>
                                </div>
                            </td>
                            <td class="muted"><?= $code === $otherPurpose || (int) $purpose['requires_text'] === 1 ? 'Required' : 'Not asked' ?></td>
                            <td>
                                <label class="ws-admin-switch">
                                    <input type="checkbox" role="switch" name="purposes[<?= e($code) ?>][active]" value="1"<?= $active ? ' checked' : '' ?>>
                                    <span class="ws-admin-switch-track" aria-hidden="true"></span>
                                    <span class="sr-only">Offer <?= e($code) ?> to verifiers</span>
                                    <span class="ws-admin-switch-on" aria-hidden="true">On</span>
                                    <span class="ws-admin-switch-off" aria-hidden="true">Off</span>
                                </label>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <div class="ws-admin-savebar">
        <p class="ws-admin-savebar-note"><?= icon('shield-check') ?><span>Changes apply at once. Nothing is saved unless every value is valid.</span></p>
        <button type="submit" class="btn btn-primary">Save changes</button>
    </div>
</form>
