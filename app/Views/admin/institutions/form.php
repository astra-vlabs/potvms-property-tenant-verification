<?php
/**
 * Create or edit an institution (§4.3, §5.2): the form, and beside it what each access level lets the
 * institution's staff see and which types may hold it.
 *
 * @var array<string, mixed>|null $institution  null when creating
 * @var array<string, string> $types
 * @var array<string, string> $levels
 * @var array<string, list<string>> $levelsByType
 */
$editing = $institution !== null;
$value = static fn (string $field, string $default = ''): string => (string) old($field, $editing ? (string) ($institution[$field] ?? '') : $default);
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$action = $editing ? '/admin/institutions/' . $institution['id'] : '/admin/institutions';

// What each access level shows the institution's staff (§4.3), and which types may hold it.
$levelGuide = [
    'none' => ['home', 'Landlords and the platform', 'Manage their own properties and tenancies. No certificate checks.'],
    'validity' => ['certificate', 'Level 1 · Validity', 'Whether a certificate is valid, expired or revoked, with its reference and dates.'],
    'confirmation' => ['user-check', 'Level 2 · Confirmation', 'Level 1, and whether a named person lives at the certified property: only with the tenant\'s consent code.'],
    'investigative' => ['police-badge', 'Level 3 · Investigative', 'Nothing by default. Data only through a scoped, time-limited grant a supervisor approves; the tenant is told afterwards.'],
    'oversight' => ['shield-check', 'Oversight', 'The audit log and aggregate reports, never a personal record.'],
];
$levelGuide = array_intersect_key($levelGuide, $levels);
$typesFor = [];
foreach ($levelsByType as $type => $allowed) {
    foreach ($allowed as $level) {
        $typesFor[$level][] = $types[$type] ?? $type;
    }
}
?>
<div class="page-header">
    <div>
        <h1><?= $editing ? 'Edit ' . e($institution['name']) : 'New institution' ?></h1>
        <p class="muted mb-0">
            <?= $editing
                ? 'Code <span class="ref">' . e($institution['code']) . '</span> · onboarded ' . e(format_date((string) $institution['created_at'])) . '. Every change is recorded in the audit log.'
                : 'Onboard a landlord, a checking institution, a ZRP unit or an audit body. Every change is recorded in the audit log.' ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url($editing ? '/admin/institutions/' . $institution['id'] : '/admin/institutions')) ?>">Cancel</a>
    </div>
</div>

<div class="dash">
    <section class="card span-8" aria-labelledby="institution-form-title">
        <div class="section-head">
            <div>
                <h2 id="institution-form-title"><?= $editing ? 'Institution details' : 'About the institution' ?></h2>
                <p class="muted">For a landlord, choose Individual landlord or Managing agency, then create the landlord accounts under it.</p>
            </div>
        </div>
        <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <form method="post" action="<?= e(url($action)) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if ($editing): ?><?= method_field('PUT') ?><?php endif; ?>

            <div class="form-row">
                <div class="<?= e($fieldClass('name')) ?>">
                    <label for="name">Name <span class="req" aria-hidden="true">*</span></label>
                    <input id="name" name="name" type="text" required maxlength="150" value="<?= e($value('name')) ?>">
                    <?php if (error('name') !== null): ?><span class="error-text"><?= e(error('name')) ?></span><?php endif; ?>
                </div>
                <div class="<?= e($fieldClass('code')) ?>">
                    <label for="code">Unique code <span class="req" aria-hidden="true">*</span></label>
                    <input id="code" name="code" type="text" required maxlength="20" autocomplete="off" value="<?= e($value('code')) ?>" aria-describedby="code_hint">
                    <span class="hint" id="code_hint">2–20 letters, digits or hyphens, e.g. CBZ or LL-CHIPO. Stored in capitals.</span>
                    <?php if (error('code') !== null): ?><span class="error-text"><?= e(error('code')) ?></span><?php endif; ?>
                </div>
            </div>

            <div class="form-row">
                <div class="<?= e($fieldClass('type')) ?>">
                    <label for="type">Type <span class="req" aria-hidden="true">*</span></label>
                    <select id="type" name="type" required>
                        <?php foreach ($types as $key => $text): ?>
                            <option value="<?= e($key) ?>"<?= $value('type', 'managing_agency') === $key ? ' selected' : '' ?>><?= e($text) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (error('type') !== null): ?><span class="error-text"><?= e(error('type')) ?></span><?php endif; ?>
                </div>
                <div class="<?= e($fieldClass('access_level')) ?>">
                    <label for="access_level">Access level <span class="req" aria-hidden="true">*</span></label>
                    <select id="access_level" name="access_level" required aria-describedby="access_level_hint">
                        <?php foreach ($levels as $key => $text): ?>
                            <option value="<?= e($key) ?>"<?= $value('access_level', 'none') === $key ? ' selected' : '' ?>><?= e($text) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hint" id="access_level_hint">Each type allows only some levels: see Access levels.</span>
                    <?php if (error('access_level') !== null): ?><span class="error-text"><?= e(error('access_level')) ?></span><?php endif; ?>
                </div>
            </div>

            <div class="form-row">
                <div class="<?= e($fieldClass('contact_email')) ?>">
                    <label for="contact_email">Contact email</label>
                    <input id="contact_email" name="contact_email" type="email" maxlength="190" value="<?= e($value('contact_email')) ?>">
                    <?php if (error('contact_email') !== null): ?><span class="error-text"><?= e(error('contact_email')) ?></span><?php endif; ?>
                </div>
                <div class="<?= e($fieldClass('contact_phone')) ?>">
                    <label for="contact_phone">Contact phone</label>
                    <input id="contact_phone" name="contact_phone" type="tel" maxlength="20" value="<?= e($value('contact_phone')) ?>">
                    <?php if (error('contact_phone') !== null): ?><span class="error-text"><?= e(error('contact_phone')) ?></span><?php endif; ?>
                </div>
            </div>

            <div class="<?= e($fieldClass('jurisdiction_city')) ?>">
                <label for="jurisdiction_city">Jurisdiction city <span class="muted small">(councils only)</span></label>
                <input id="jurisdiction_city" name="jurisdiction_city" type="text" maxlength="80" value="<?= e($value('jurisdiction_city')) ?>"
                       aria-describedby="jurisdiction_city_hint">
                <span class="hint" id="jurisdiction_city_hint">The city whose population statistics the council's staff see on Population insights, e.g. Harare. Ignored for other types.</span>
                <?php if (error('jurisdiction_city') !== null): ?><span class="error-text"><?= e(error('jurisdiction_city')) ?></span><?php endif; ?>
            </div>

            <div class="ws-admin-form-foot">
                <p class="muted small mb-0">Fields marked <span class="req">*</span> are required.</p>
                <button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Create institution' ?></button>
            </div>
        </form>
    </section>

    <aside class="card span-4 ws-admin-guide" aria-labelledby="institution-guide">
        <div class="ws-admin-guide-art"><?= illustration('role-institution') ?></div>
        <h2 id="institution-guide">Access levels</h2>
        <p class="muted">What the institution's staff can see, and the types that may hold each level.</p>
        <ul class="ws-admin-guide-list">
            <?php foreach ($levelGuide as $level => [$icon, $title, $text]): ?>
                <li>
                    <span class="ws-admin-guide-icon"><?= icon($icon) ?></span>
                    <div>
                        <strong><?= e($title) ?></strong>
                        <p><?= e($text) ?></p>
                        <?php if (($typesFor[$level] ?? []) !== []): ?>
                            <p class="ws-admin-guide-for"><?= e(implode(', ', $typesFor[$level])) ?></p>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </aside>
</div>
