<?php
/**
 * One rating the landlord's institution gave (§5.10), with the tenant's reply and any dispute.
 *
 * @var array<string, mixed> $rating
 * @var array<string, string> $criteria
 * @var array<int, string> $scoreLabels
 */
$badges = require dirname(__DIR__, 2) . '/admin/ratings/_badges.php';
$showTenant = true;
?>
<div class="page-header">
    <div>
        <h1>Rating</h1>
        <p class="muted mb-0">Ratings cannot be edited. If the tenant disputes this rating, a POTVMS administrator decides whether it stands.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/ratings')) ?>">Back to ratings</a>
    </div>
</div>

<?php require __DIR__ . '/_detail.php'; ?>
