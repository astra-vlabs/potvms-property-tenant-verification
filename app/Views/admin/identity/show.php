<?php
/**
 * Review one tenant identity against its uploaded documents (FR5, §5.4), and decide an
 * identity conflict (a registration whose number another profile already held).
 *
 * @var array<string, mixed> $profile
 * @var array<string, string> $fields
 */
$pending = $profile['trust_tier'] === 'pending';
$conflict = $profile['conflict'];
$conflictBlocks = $conflict !== null && in_array($conflict['status'], ['open', 'rejected'], true);
$conflictText = ['open' => 'Open', 'rejected' => 'Claim rejected', 'resolved' => 'Resolved for this registrant'];
$kindLabel = static fn (string $kind): string => $kind === 'passport' ? 'Passport number' : 'National ID number';
?>
<div class="page-header">
    <div>
        <h1>Identity review</h1>
        <p class="muted mb-0"><?= status_badge('trust', (string) $profile['trust_tier']) ?> Profile <span class="ref"><?= e($profile['tvms_reference']) ?></span> · registered <?= e(format_date((string) $profile['created_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/identity')) ?>">Back to queue</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($profile['awaiting_email']): ?>
    <div class="alert alert-info" role="status">
        This self-registration has not confirmed its email address yet, so it is not in the review queue and its identity cannot be checked. It is deleted automatically if the address is never confirmed.
    </div>
<?php endif; ?>

<?php if ($conflict !== null): ?>
    <section class="card">
        <div class="card-header">
            <h2>Identity conflict</h2>
            <?= status_badge('conflict', (string) $conflict['status'], $conflictText[$conflict['status']] ?? null) ?>
        </div>
        <p class="muted">When this tenant registered, the <?= e(strtolower($kindLabel($conflict['kind']))) ?> they gave was already registered to another profile. The registrant has not been told: until you decide, their account looks like any other pending registration. Compare both profiles' identity documents before deciding.</p>
        <div class="grid grid-2">
            <div>
                <h3>This registration</h3>
                <dl class="dl">
                    <dt><?= e($kindLabel($conflict['kind'])) ?> claimed</dt>
                    <dd class="mono"><?= e($conflict['claimed_masked']) ?></dd>
                    <dt>TVMS reference</dt>
                    <dd class="ref"><?= e($profile['tvms_reference']) ?></dd>
                    <dt>Registered</dt>
                    <dd><?= e(format_date((string) $profile['account_created_at'], true)) ?></dd>
                    <dt>Trust tier</dt>
                    <dd><?= e(label((string) $profile['trust_tier'])) ?></dd>
                    <dt>Account</dt>
                    <dd><?= e(label((string) $profile['account_status'])) ?><?= $profile['awaiting_email'] ? ' · email not confirmed' : '' ?></dd>
                    <dt>Identity documents</dt>
                    <dd><?= e(count($profile['documents'])) ?> uploaded (listed below)</dd>
                </dl>
            </div>
            <div>
                <h3>Profile that held the number</h3>
                <?php if ($conflict['holder'] === null): ?>
                    <p>The holder registration no longer exists (an unconfirmed registration that was purged), so it no longer holds the number.</p>
                <?php else: ?>
                    <?php $holder = $conflict['holder']; ?>
                    <dl class="dl">
                        <dt>TVMS reference</dt>
                        <dd><a class="ref" href="<?= e(url('/admin/identity/' . $holder['id'])) ?>"><?= e($holder['tvms_reference']) ?></a></dd>
                        <dt>Registered</dt>
                        <dd><?= e(format_date((string) $holder['registered_at'], true)) ?></dd>
                        <dt>Trust tier</dt>
                        <dd><?= e(label((string) $holder['trust_tier'])) ?></dd>
                        <dt>Account</dt>
                        <dd><?= e(label((string) $holder['account_status'])) ?><?= $holder['awaiting_email'] ? ' · email not confirmed' : '' ?></dd>
                        <dt>Still holds the number</dt>
                        <dd><?= $holder['holds_number'] ? 'Yes' : 'No — its number has changed since' ?></dd>
                        <dt>Identity documents</dt>
                        <dd>
                            <?php if ($holder['documents'] === []): ?>
                                <span class="muted">None uploaded</span>
                            <?php else: ?>
                                <ul class="stack">
                                    <?php foreach ($holder['documents'] as $document): ?>
                                        <li>
                                            <a href="<?= e(url('/admin/documents/' . $document['id'])) ?>"><?= e($document['original_name']) ?></a>
                                            <span class="muted small"><?= e(label((string) $document['document_type'])) ?> · <?= e(format_date((string) $document['created_at'], true)) ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </dd>
                    </dl>
                <?php endif; ?>
                <?php if ($conflict['other_holder_reference'] !== null): ?>
                    <p class="muted small">The number is now held by profile <span class="ref"><?= e($conflict['other_holder_reference']) ?></span>.</p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($conflictBlocks): ?>
            <div class="grid grid-2">
                <?php if ($conflict['status'] === 'open'): ?>
                    <div>
                        <h3>Reject the claim</h3>
                        <p class="muted">The profile stays pending. The registrant is emailed that their identity could not be confirmed because the number is registered to another account, and is told how to contact you. Nothing about the other account is disclosed.</p>
                        <form method="post" action="<?= e(url('/admin/identity/' . $profile['id'] . '/conflict/reject')) ?>"
                              data-confirm="Reject this registration's claim to the identity number?">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-danger">Reject the claim</button>
                        </form>
                    </div>
                <?php endif; ?>
                <div>
                    <h3>Resolve for this registrant</h3>
                    <?php if ($conflict['resolvable']): ?>
                        <p class="muted">No other profile holds the number now. The number becomes this profile's; then check the identity against the document as usual.</p>
                        <form method="post" action="<?= e(url('/admin/identity/' . $profile['id'] . '/conflict/resolve')) ?>"
                              data-confirm="Give this profile the identity number?">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-primary">Resolve for this registrant</button>
                        </form>
                    <?php else: ?>
                        <p class="muted">Not available: another profile still holds the number. A conflict can be resolved for the registrant only once the holder no longer holds it (for example, an unconfirmed holder registration was purged or an approved change request replaced its number).</p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<div class="grid grid-2">
    <section class="card">
        <h2>Identity as registered</h2>
        <dl class="dl">
            <dt>Full name</dt>
            <dd><?= e($profile['full_name']) ?></dd>
            <dt>National ID</dt>
            <dd class="mono"><?= e($profile['national_id'] ?? '—') ?></dd>
            <dt>Passport</dt>
            <dd class="mono"><?= e($profile['passport'] ?? '—') ?></dd>
            <dt>Account</dt>
            <dd><?= e($profile['display_name']) ?> · <?= e($profile['identifier']) ?> (<?= e(label((string) $profile['account_status'])) ?>)</dd>
            <dt>Trust tier</dt>
            <dd><?= status_badge('trust', (string) $profile['trust_tier']) ?></dd>
            <dt>Identity checked</dt>
            <dd><?= e(format_date($profile['identity_checked_at'] !== null ? (string) $profile['identity_checked_at'] : null, true)) ?></dd>
            <dt>Active tenancy</dt>
            <dd><?= $profile['has_active_tenancy'] ? 'Yes — a check moves the tier straight to tenancy confirmed' : 'No' ?></dd>
            <?php if ($profile['identity_review_note'] !== null): ?>
                <dt>Last review note</dt>
                <dd><?= e($profile['identity_review_note']) ?> (<?= e(format_date((string) $profile['identity_reviewed_at'], true)) ?>)</dd>
            <?php endif; ?>
        </dl>
        <p class="muted small mt-1">Shown in full so you can compare it with the document. This view is recorded in the audit log.</p>
    </section>

    <section class="card">
        <h2>Uploaded identity documents</h2>
        <?php if ($profile['documents'] === []): ?>
            <p class="empty">The tenant has not uploaded an identity document yet. Do not mark the identity checked without one.</p>
        <?php else: ?>
            <ul class="stack">
                <?php foreach ($profile['documents'] as $document): ?>
                    <li>
                        <a href="<?= e(url('/admin/documents/' . $document['id'])) ?>"><?= e($document['original_name']) ?></a>
                        <span class="muted small"><?= e(label((string) $document['document_type'])) ?> · <?= e(number_format((int) $document['size_bytes'] / 1024, 0)) ?> KB · <?= e(format_date((string) $document['created_at'], true)) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php if ($pending): ?>
    <div class="grid grid-2">
        <section class="card">
            <h2>Identity confirmed</h2>
            <?php if ($conflictBlocks): ?>
                <p class="muted">Not available while the identity conflict is <?= $conflict['status'] === 'open' ? 'open' : 'rejected' ?>: resolve it for this registrant first.</p>
            <?php elseif ($profile['awaiting_email']): ?>
                <p class="muted">Not available until the account has confirmed its email address.</p>
            <?php else: ?>
                <p class="muted">The name and number match the uploaded document. Landlord invitations waiting for this national ID are linked to the profile at the same time.</p>
                <form method="post" action="<?= e(url('/admin/identity/' . $profile['id'] . '/check')) ?>"
                      data-confirm="Mark this identity as checked?">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary">Mark identity checked</button>
                </form>
            <?php endif; ?>
        </section>
        <section class="card">
            <h2>Send back to the tenant</h2>
            <p class="muted">The profile stays pending; the tenant sees your note on their profile.</p>
            <form method="post" action="<?= e(url('/admin/identity/' . $profile['id'] . '/reject')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="field<?= error('note') !== null ? ' has-error' : '' ?>">
                    <label for="note">Note to the tenant <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="note" name="note" required maxlength="255" data-min-length="10" data-counter="note_counter"><?= e(old('note')) ?></textarea>
                    <span class="counter" id="note_counter" aria-live="polite"></span>
                    <?php if (error('note') !== null): ?><span class="error-text"><?= e(error('note')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-danger">Send back</button>
            </form>
        </section>
    </div>
<?php endif; ?>

<?php
// The tenant's household now (HouseholdPanelService::forAdmin), whatever its state.
$panel = $profile['household'];
$panelId = 'id-household';
$panelClass = '';
$panelEmbedded = false;
$panelAction = null;
require __DIR__ . '/../../partials/household-panel.php';
?>

<?php if ($profile['requests'] !== []): ?>
    <section class="card">
        <h2>Change requests</h2>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Detail</th><th scope="col">Submitted</th><th scope="col">Status</th><th scope="col"></th></tr></thead>
                <tbody>
                <?php foreach ($profile['requests'] as $request): ?>
                    <tr>
                        <td><?= e($fields[$request['field']] ?? label((string) $request['field'])) ?></td>
                        <td class="nowrap"><?= e(format_date((string) $request['created_at'], true)) ?></td>
                        <td><?= status_badge('review', (string) $request['status']) ?></td>
                        <td><a href="<?= e(url('/admin/identity/changes/' . $request['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
