<?php
/**
 * The upload form shared by the landlord and tenant document pages (included, not rendered
 * alone): which record the file belongs to and what it is, then the file in a drop zone.
 *
 * The file is the shared picker (label.file-drop, docs/design-system.md §8): with JavaScript the
 * native input covers the whole zone, so a click, a tap or a dropped file lands on it, and app.js
 * shows the chosen file's name; without JavaScript the native control shows inside the zone. The
 * zone is the input's label, so its title and hint are what assistive technology reads.
 *
 * @var string $action  the form's path
 * @var array<string, list<array{owner_type: string, owner_id: string, reference: string, detail: string|null}>> $groups
 * @var callable(string): string $groupLabel
 * @var callable(array<string, mixed>): string $optionText
 * @var array<string, string> $typeOptions
 * @var string $typeHint
 * @var int $max_bytes
 */
$sizeLimit = rtrim(rtrim(number_format($max_bytes / 1048576, 1), '0'), '.') . ' MB';
?>
<form method="post" action="<?= e(url($action)) ?>" enctype="multipart/form-data" novalidate class="ws-doc-form">
    <?= csrf_field() ?>
    <div class="ws-doc-form-grid">
        <div class="ws-doc-form-fields">
            <div class="field<?= error('owner') !== null ? ' has-error' : '' ?>">
                <label for="owner">Attach to <span class="req" aria-hidden="true">*</span></label>
                <select id="owner" name="owner" required>
                    <?php foreach ($groups as $ownerType => $items): ?>
                        <optgroup label="<?= e($groupLabel($ownerType)) ?>">
                            <?php foreach ($items as $target): ?>
                                <?php $value = $target['owner_type'] . ':' . $target['owner_id']; ?>
                                <option value="<?= e($value) ?>"<?= old('owner') === $value ? ' selected' : '' ?>><?= e($optionText($target)) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <?php if (error('owner') !== null): ?><span class="error-text"><?= e(error('owner')) ?></span><?php endif; ?>
            </div>
            <div class="field<?= error('document_type') !== null ? ' has-error' : '' ?>">
                <label for="document_type">Document type <span class="req" aria-hidden="true">*</span></label>
                <select id="document_type" name="document_type" required aria-describedby="document_type_hint">
                    <?php foreach ($typeOptions as $value => $text): ?>
                        <option value="<?= e($value) ?>"<?= old('document_type') === $value ? ' selected' : '' ?>><?= e($text) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="hint" id="document_type_hint"><?= e($typeHint) ?></span>
                <?php if (error('document_type') !== null): ?><span class="error-text"><?= e(error('document_type')) ?></span><?php endif; ?>
            </div>
        </div>
        <div class="field<?= error('file') !== null ? ' has-error' : '' ?>">
            <span class="label" aria-hidden="true">File <span class="req">*</span></span>
            <label class="file-drop" for="file">
                <span class="file-drop-icon"><?= icon('upload') ?></span>
                <span class="file-drop-title"><u>Choose a file</u> or drop it here</span>
                <span class="file-drop-hint">PDF, JPEG or PNG, up to <?= e($sizeLimit) ?>. The file's content is checked, not just its name.</span>
                <span class="file-drop-name" hidden></span>
                <input id="file" name="file" type="file" required
                       accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"<?= error('file') !== null ? ' aria-invalid="true"' : '' ?>>
            </label>
            <?php if (error('file') !== null): ?><span class="error-text"><?= e(error('file')) ?></span><?php endif; ?>
        </div>
    </div>
    <div class="actions">
        <button type="submit" class="btn btn-primary"><?= icon('upload') ?>Upload</button>
    </div>
</form>
