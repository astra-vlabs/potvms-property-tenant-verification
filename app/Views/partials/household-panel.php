<?php
/**
 * The household panel (HouseholdPanelService; styles workspace.css §H ws-hp-*; docs/design-system.md §8): the
 * household a tenant belongs to now, on every stakeholder's view of that tenant or tenancy. It always renders, in one
 * of the service's states (none, pending, here, elsewhere, registered), and shows only the keys the service filled
 * for the viewer's detail level (full, member, summary, named, unnamed, composition).
 *
 * @var array<string, mixed> $panel        HouseholdPanelService result
 * @var string|null $panelId               unique id prefix (default "hp")
 * @var string|null $panelClass            extra classes on the card, e.g. "span-12"
 * @var bool|null $panelEmbedded           inside another card: no card of its own, h3 headings
 * @var (callable(array<string, mixed>): string)|null $panelAction  per-member control (the admin's delisting), HTML
 */

$panelId = (string) ($panelId ?? 'hp');
$panelEmbedded = (bool) ($panelEmbedded ?? false);
$panelAction ??= null;
$hpState = (string) $panel['state'];
$hpDetail = $panel['detail'];
$hpAudience = (string) $panel['audience'];
$hpHousehold = $panel['household'];
$hpRef = $hpHousehold['reference'] ?? null;
$hTag = $panelEmbedded ? 'h3' : 'h2';
$hSub = $panelEmbedded ? 'h4' : 'h3';
$hpInitials = static function (string $name): string {
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $first = mb_substr((string) ($parts[0] ?? ''), 0, 1);
    $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

    return mb_strtoupper($first . $last);
};
$hpPeople = static fn (int $n): string => $n . ($n === 1 ? ' person' : ' people');

$hpOwnPage = ($panel['subject'] ?? null) === 'household';
$hpTitle = $hpOwnPage ? 'Members' : match ($hpState) {
    'none' => 'No household registered',
    'pending' => 'Pending verification',
    'here' => 'Household registered at this residence',
    'elsewhere' => $hpAudience === 'tenant' ? 'Your household is registered at another residence' : 'Tenant’s household is registered at another residence',
    default => $hpDetail === 'composition' ? 'Household now' : 'Household registered',
};
$hpWhere = match ($hpHousehold['where'] ?? null) {
    'here' => ' at this residence',
    'elsewhere' => ' at another residence',
    default => '',
};
$hpLede = $hpOwnPage ? 'Every person registered in this household, current and former. A mandated delisting needs a written reason, kept with the record.' : match (true) {
    $hpState === 'none' && $panel['reason'] === 'invited' => 'The tenant has not registered on POTVMS yet, so no household can be linked to this tenancy.',
    $hpState === 'none' && $hpAudience === 'landlord' => 'The tenant has not registered anyone as living with them, here or at another residence.',
    $hpState === 'none' && $hpAudience === 'tenant' => 'Register the people who live with you. Once an administrator verifies the household, one proof of residence covers all of you.',
    $hpState === 'none' && $hpAudience === 'verifier' => 'No household is registered for this customer.',
    $hpState === 'none' && $hpAudience === 'landlord_lookup' => 'No household is registered for this tenant.',
    $hpState === 'none' => 'This person is not an active member of any household.',
    $hpState === 'pending' => ($hpRef !== null ? 'Household ' . $hpRef : 'A household') . ' is registered' . $hpWhere
        . ' and waits for an administrator to verify it. It cannot give a proof of residence until then.',
    $hpDetail === 'summary' => 'It lives in a tenancy another landlord manages, so only its reference, size and city are shown.',
    $hpState === 'elsewhere' && $hpAudience === 'landlord' => 'It lives in tenancy ' . $hpHousehold['tenancy_reference'] . ', which your institution also manages.',
    $hpState === 'elsewhere' && $hpDetail === 'member' => 'You are a member of a household registered in someone else’s tenancy.',
    $hpState === 'elsewhere' => 'It lives in tenancy ' . $hpHousehold['tenancy_reference'] . '.',
    $hpState === 'here' && $hpAudience === 'tenant' => 'The people registered as living with you in this tenancy.',
    $hpState === 'here' => 'The people the tenant registered as living with them in this tenancy.',
    $hpDetail === 'composition' => 'Who lives with ' . ($hpAudience === 'verifier' ? 'the customer' : 'the tenant') . ' now, by relationship and age band.',
    $hpDetail === 'member' => 'You are registered as a member of this household. Only its head of household can change it.',
    default => 'The household this person belongs to now.',
};
$hpNote = match ($hpDetail) {
    'full' => 'Identity numbers are masked to their last three characters and dates of birth are shown as ages.'
        . (($panel['admin'] ?? false) ? ' Delisting reasons are shown to administrators only.' : ''),
    'member' => 'Only the head of household sees every member.',
    'summary' => 'Names, ages and the address are shown only to the landlord who manages the residence where the household is registered.',
    'named' => 'Identity numbers are masked to their last three characters and dates of birth are shown as ages.',
    'unnamed' => 'Members are named only when the identity summary scope is approved as well.',
    'composition' => $hpAudience === 'verifier'
        ? 'No member is named and no date or identity number is shown: the consent is the customer’s own, not their household’s.'
        : 'No member is named before you let to this tenant: who lives with them is shown by relationship and age band only.',
    default => null,
};
$hpStatusNote = match ($hpHousehold['status'] ?? null) {
    'suspended' => 'Suspended' . (($hpHousehold['suspension_reason'] ?? null) !== null ? ' (' . label((string) $hpHousehold['suspension_reason']) . ')' : '')
        . ': its proof of residence reads as expired until the head moves it to a current tenancy.',
    'dissolved' => 'Dissolved: this is the household that lived here. Its history is kept.',
    default => null,
};
$hpProof = $hpHousehold['proof'] ?? null;
$hpProofText = match ($hpProof['state'] ?? 'none') {
    'valid' => 'Valid until ' . format_date((string) $hpProof['until']),
    'expired' => 'Expired ' . format_date((string) $hpProof['until']),
    default => 'None generated',
};
// Address, suburb and city, each once (an address often already names its suburb or city).
$hpPlace = '';
foreach ([$hpHousehold['address'] ?? null, $hpHousehold['locality'] ?? null, $hpHousehold['city'] ?? null] as $hpPart) {
    if (is_string($hpPart) && $hpPart !== '' && mb_stripos($hpPlace, $hpPart) === false) {
        $hpPlace .= ($hpPlace === '' ? '' : ', ') . $hpPart;
    }
}
?>
<?php if (!$panelEmbedded): ?>
<section class="card ws-hp is-<?= e($hpState) ?> <?= e((string) ($panelClass ?? '')) ?>" aria-labelledby="<?= e($panelId) ?>-title" data-household-state="<?= e($hpState) ?>">
<?php else: ?>
<div class="ws-hp ws-hp-embedded is-<?= e($hpState) ?>" data-household-state="<?= e($hpState) ?>">
<?php endif; ?>
    <div class="section-head ws-hp-head">
        <div>
            <p class="ws-hp-eyebrow"><?= icon('users', 'icon-sm') ?>Household<?php if ($hpRef !== null): ?> · <span class="ref"><?= e($hpRef) ?></span><?php endif; ?></p>
            <<?= $hTag ?> id="<?= e($panelId) ?>-title" class="ws-hp-title"><?= e($hpTitle) ?></<?= $hTag ?>>
            <p class="muted ws-hp-lede"><?= e($hpLede) ?></p>
        </div>
        <?php if ($hpHousehold !== null || $panel['cta'] !== null): ?>
            <div class="ws-hp-head-side">
                <?php if ($hpHousehold !== null): ?><?= status_badge('household', (string) $hpHousehold['status'], null, 'badge-lg') ?><?php endif; ?>
                <?php if ($panel['cta'] !== null): ?>
                    <a class="btn btn-small<?= $hpState === 'none' ? ' btn-primary' : '' ?>" href="<?= e(url((string) $panel['cta']['href'])) ?>"><?= e((string) $panel['cta']['label']) ?> <?= icon('arrow-right') ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($hpState === 'none'): ?>
        <?php if (!$panelEmbedded): ?>
            <div class="ws-hp-none">
                <div class="ws-hp-none-art"><?= illustration('household') ?></div>
                <p class="mb-0"><?= $hpAudience === 'tenant' ? 'Nobody is registered as living with you yet.' : 'Nobody is registered as living with this tenant.' ?></p>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <?php if ($hpStatusNote !== null): ?>
            <p class="ws-hp-status-note"><?= icon('info', 'icon-sm') ?><span><?= e($hpStatusNote) ?></span></p>
        <?php endif; ?>

        <?php if ($hpDetail === 'composition'): ?>
            <?php $mix = $panel['composition']; ?>
            <div class="ws-hp-mix">
                <div class="ws-hp-size">
                    <span class="ws-hp-size-n"><?= e((string) $mix['size']) ?></span>
                    <span class="ws-hp-size-l"><?= $mix['size'] === 1 ? 'person lives' : 'people live' ?> in the household now</span>
                    <span class="ws-hp-size-sub">
                        <?= $hpHousehold['verified_at'] !== null ? 'Verified ' . e(format_date((string) $hpHousehold['verified_at'])) : 'Not verified yet' ?>
                        · household proof: <?= e(lcfirst($hpProofText)) ?>
                    </span>
                </div>
                <div class="ws-hp-group">
                    <<?= $hSub ?> class="ws-hp-group-title">By relationship</<?= $hSub ?>>
                    <ul class="ws-hp-chips" aria-label="Members by relationship">
                        <?php foreach ($mix['relationships'] as $row): ?>
                            <li><span><?= e($row['label']) ?></span><strong><?= e((string) $row['count']) ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div class="ws-hp-group">
                    <<?= $hSub ?> class="ws-hp-group-title">By age</<?= $hSub ?>>
                    <ul class="ws-hp-chips" aria-label="Members by age band">
                        <?php foreach ($mix['ages'] as $row): ?>
                            <li><span><?= e($row['label']) ?></span><strong><?= e((string) $row['count']) ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php else: ?>
            <dl class="ws-hp-facts">
                <div>
                    <dt>Verified</dt>
                    <dd><?= $hpHousehold['verified_at'] !== null ? e(format_date((string) $hpHousehold['verified_at'])) : '<span class="muted">Not yet</span>' ?></dd>
                </div>
                <?php if ($hpHousehold['head_name'] !== null): ?>
                    <div>
                        <dt>Head of household</dt>
                        <dd><?= e((string) $hpHousehold['head_name']) ?><?php if ($hpHousehold['head_reference'] !== null): ?><span class="ws-hp-sub ref"><?= e((string) $hpHousehold['head_reference']) ?></span><?php endif; ?></dd>
                    </div>
                <?php endif; ?>
                <div class="ws-hp-fact-wide">
                    <dt><?= $hpHousehold['address'] !== null ? 'Registered at' : 'City' ?></dt>
                    <dd>
                        <?= e($hpPlace) ?>
                        <?php if ($hpHousehold['tenancy_reference'] !== null): ?><span class="ws-hp-sub">Tenancy <span class="ref"><?= e((string) $hpHousehold['tenancy_reference']) ?></span></span><?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Members now</dt>
                    <dd><?= e($hpPeople((int) $hpHousehold['member_count'])) ?><?php if ((int) $hpHousehold['former_count'] > 0 && $hpDetail !== 'member'): ?><span class="ws-hp-sub"><?= e((string) $hpHousehold['former_count']) ?> former</span><?php endif; ?></dd>
                </div>
                <div>
                    <dt>Household proof of residence</dt>
                    <dd><?= e($hpProofText) ?><?php if (($hpProof['reference'] ?? null) !== null): ?><span class="ws-hp-sub ref"><?= e((string) $hpProof['reference']) ?></span><?php endif; ?></dd>
                </div>
            </dl>

            <?php
            $renderMembers = static function (array $members, string $label) use ($hpInitials, $panelAction): void {
                ?>
                <ul class="ws-hh-members ws-hp-members" aria-label="<?= e($label) ?>">
                    <?php foreach ($members as $member): ?>
                        <?php
                        $past = $member['status'] !== 'active';
                        $classes = 'ws-hh-member ws-hp-member' . ($member['is_head'] ? ' is-head' : '') . ($past ? ' is-past' : '');
                        $action = $panelAction !== null && !$past ? (string) $panelAction($member) : '';
                        ?>
                        <li class="<?= e($classes) ?>">
                            <span class="ws-hh-avatar" aria-hidden="true"><?= $member['name'] !== null ? e($hpInitials((string) $member['name'])) : icon('user', 'icon-sm') ?></span>
                            <div class="ws-hp-who">
                                <p class="ws-hh-member-name">
                                    <span><?= e((string) ($member['name'] ?? $member['relationship_label'])) ?></span>
                                    <?php if ($member['is_you']): ?><span class="badge badge-ink">You</span><?php endif; ?>
                                    <?php if ($past): ?><?= status_badge('member', (string) $member['status']) ?><?php endif; ?>
                                </p>
                                <p class="ws-hh-member-meta">
                                    <?php if ($member['name'] !== null): ?><span><?= e((string) $member['relationship_label']) ?></span><?php endif; ?>
                                    <?php if ($member['age_known'] !== null): ?>
                                        <span><?= $member['age'] !== null ? 'Age ' . e((string) $member['age']) : 'Age not recorded' ?></span>
                                    <?php endif; ?>
                                    <?php if ($member['id_masked'] !== null): ?>
                                        <span><?= e((string) $member['id_type_label']) ?> <span class="mono"><?= e((string) $member['id_masked']) ?></span></span>
                                    <?php endif; ?>
                                    <span>Joined <?= e(format_date((string) $member['joined'])) ?></span>
                                    <?php if ($member['left'] !== null): ?><span>Left <?= e(format_date((string) $member['left'])) ?></span><?php endif; ?>
                                    <?php if ($member['has_account']): ?><span>Has a POTVMS account</span><?php endif; ?>
                                </p>
                                <?php if ($member['ended_by'] !== null): ?>
                                    <p class="ws-hp-ended">Ended by <?= e((string) $member['ended_by']) ?><?= $member['reason'] !== null ? ': “' . e((string) $member['reason']) . '”' : '' ?></p>
                                <?php endif; ?>
                            </div>
                            <?php if ($action !== ''): ?><?= $action ?><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php
            };
            ?>
            <?php if ($panel['members'] !== []): ?>
                <?php $renderMembers($panel['members'], 'Members of household ' . (string) $hpRef); ?>
            <?php elseif ($hpDetail !== 'summary'): ?>
                <p class="muted ws-hp-empty">No active members.</p>
            <?php endif; ?>
            <?php if ($panel['former'] !== []): ?>
                <details class="details-flush ws-hp-former">
                    <summary>Former members (<?= e((string) count($panel['former'])) ?>)</summary>
                    <?php $renderMembers($panel['former'], 'Former members of household ' . (string) $hpRef); ?>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($hpNote !== null): ?>
        <p class="ws-hp-note"><?= icon('shield', 'icon-sm') ?><span><?= e($hpNote) ?></span></p>
    <?php endif; ?>
<?php if (!$panelEmbedded): ?>
</section>
<?php else: ?>
</div>
<?php endif; ?>
