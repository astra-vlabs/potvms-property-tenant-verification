<?php
/**
 * Identity review queue (FR5, §5.4): pending identity checks and identity change requests.
 *
 * @var list<array<string, mixed>> $profiles  decrypted name, masked ID; open identity conflicts first
 * @var int $total
 * @var int $openConflicts
 * @var int $page
 * @var int $perPage
 * @var list<array<string, mixed>> $changes
 * @var array<string, string> $fields
 */

use App\Core\Chart;

$changeCount = count($changes);
?>
<div class="page-header">
    <div>
        <h1>Identity reviews</h1>
        <p class="muted mb-0">Check each tenant's identity against the document they uploaded. Identity numbers are masked here; open a profile to review it in full.</p>
    </div>
</div>

<div class="kpi-row">
    <?= Chart::statTile('Waiting for a check', $total, [
        'icon' => 'id-card',
        'hint' => $total > 0 ? 'a tenant cannot confirm a tenancy until checked' : 'nobody is waiting',
        'attention' => $openConflicts === 0,
    ]) ?>
    <?= Chart::statTile('Identity conflicts', $openConflicts, [
        'icon' => 'alert-triangle',
        'hint' => $openConflicts > 0 ? 'listed first below' : 'none open',
        'attention' => true,
    ]) ?>
    <?= Chart::statTile('Change requests', $changeCount, [
        'icon' => 'user-check',
        'hint' => $changeCount > 0 ? 'waiting for a decision' : 'none waiting',
    ]) ?>
</div>

<?php if ($openConflicts > 0): ?>
    <div class="alert alert-warning" role="status">
        <?= e($openConflicts) ?> registration<?= $openConflicts === 1 ? '' : 's' ?> gave an identity number that another profile already holds (identity conflict). They are listed first: compare both profiles' documents, then reject the claim or resolve it for the registrant.
    </div>
<?php endif; ?>

<section class="card" aria-labelledby="identity-checks">
    <div class="section-head">
        <div>
            <h2 id="identity-checks">Pending identity checks</h2>
            <p class="muted"><?= $total === 1 ? '1 tenant is waiting' : e($total) . ' tenants are waiting' ?>; identity conflicts first, then oldest first.</p>
        </div>
    </div>
    <?php if ($profiles === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No identities are waiting for a check. New registrations appear here once the tenant has confirmed their email.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">TVMS reference</th>
                    <th scope="col">Full name</th>
                    <th scope="col">Identity number</th>
                    <th scope="col">Documents</th>
                    <th scope="col">Registered</th>
                    <th scope="col"><span class="sr-only">Action</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($profiles as $profile): ?>
                    <tr>
                        <td class="ref"><?= e($profile['tvms_reference']) ?></td>
                        <td><?= e($profile['full_name']) ?></td>
                        <td><span class="mono"><?= e($profile['id_masked']) ?></span> <span class="muted small"><?= e($profile['id_type']) ?></span></td>
                        <td>
                            <?php if ((int) $profile['document_count'] === 0): ?>
                                <span class="badge badge-warning">None uploaded</span>
                            <?php else: ?>
                                <?= e($profile['document_count']) ?>
                            <?php endif; ?>
                            <?php if ($profile['conflict'] === 'open'): ?>
                                <span class="badge badge-danger">Identity conflict</span>
                            <?php elseif ($profile['conflict'] === 'rejected'): ?>
                                <span class="badge badge-muted">Conflict: claim rejected</span>
                            <?php elseif ($profile['review_note'] !== null): ?>
                                <span class="badge badge-warning">Sent back</span>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap"><?= e(format_date((string) $profile['created_at'], true)) ?></td>
                        <td class="text-right"><a class="btn btn-small<?= $profile['conflict'] === 'open' ? '' : ' btn-primary' ?>" href="<?= e(url('/admin/identity/' . $profile['id'])) ?>">Review</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    $path = '/admin/identity';
    $query = [];
    require __DIR__ . '/../../partials/pagination.php';
    ?>
</section>

<section class="card" aria-labelledby="identity-changes">
    <div class="section-head">
        <div>
            <h2 id="identity-changes">Identity change requests</h2>
            <p class="muted">Tenants cannot edit a checked identity themselves: every change waits for a decision here.</p>
        </div>
    </div>
    <?php if ($changes === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-documents') ?></div>
            <p>No change requests are waiting.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th scope="col">TVMS reference</th><th scope="col">Detail</th><th scope="col">Trust tier</th><th scope="col">Submitted</th><th scope="col"><span class="sr-only">Action</span></th></tr>
                </thead>
                <tbody>
                <?php foreach ($changes as $change): ?>
                    <tr>
                        <td class="ref"><?= e($change['tvms_reference']) ?></td>
                        <td><?= e($fields[$change['field']] ?? label((string) $change['field'])) ?></td>
                        <td>
                            <?php if (in_array($change['trust_tier'], ['tenancy_confirmed', 'biometric_verified'], true)): ?>
                                <span class="muted"><?= e(label((string) $change['trust_tier'])) ?></span>
                            <?php else: ?>
                                <?= status_badge('trust', (string) $change['trust_tier']) ?>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap"><?= e(format_date((string) $change['created_at'], true)) ?></td>
                        <td class="text-right"><a class="btn btn-small" href="<?= e(url('/admin/identity/changes/' . $change['id'])) ?>">Decide</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
