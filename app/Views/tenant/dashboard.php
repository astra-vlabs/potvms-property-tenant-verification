<?php
/**
 * Tenant workspace home (§7). The focal point is the tenant's proof of residence: the valid
 * certificate as a record, or else the path to one with the tenant's real progress and the one
 * next step. Then where the tenant has lived, the trust tier, invitations and notices.
 *
 * @var array{tvms_reference: string, trust_tier: string, full_name: string}|null $profile
 * @var list<array<string, mixed>> $pending   invitations awaiting the tenant's confirmation
 * @var list<array<string, mixed>> $current   confirmed tenancies that have started
 * @var list<array<string, mixed>> $upcoming  confirmed tenancies whose start date is in the future
 * @var bool $identityPending  identity unchecked: invitations cannot be confirmed yet (§12.3)
 * @var string $retrievedAt
 * @var array<string, mixed>|null $certificate  the certificate valid now (TenantDashboardService)
 * @var array{valid: int, expired: int, revoked: int} $certificateCounts
 * @var array<string, mixed>|null $journey  stage, steps, invitation, upcoming, request, had_certificate
 * @var list<array<string, mixed>> $places  confirmed tenancies, oldest first (past, current, upcoming)
 * @var int $pastCount
 * @var array{tier: string, checked_at: string|null, review_note: string|null, id_documents: int}|null $trust
 * @var array{sent: int, unread: int, latest: array{id: string, institution_name: string, sent_at: string, read: bool}|null} $notices
 * @var \App\Core\AuthUser $user
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$tierNotice = [
    'pending' => 'Your identity has not been checked yet. Upload your ID document so an administrator can review it; you need a checked identity before you can confirm a tenancy or be issued a certificate.',
    'identity_checked' => 'Your identity has been checked. Confirm a tenancy your landlord created to reach the "tenancy confirmed" tier.',
    'tenancy_confirmed' => 'Your identity is checked and you have a tenancy confirmed by both sides. You can request a proof of residence certificate.',
    'biometric_verified' => 'Your identity has been verified biometrically.',
];
// A stand reads as a name ("Stand 889, Belvedere · Flat 2, Harare"); its registry spelling stays in .ref chips.
$where = static fn (array $row): string => LandlordPropertyName::withUnit((string) $row['stand_number'], $row['unit_label'] ?? null) . ', ' . $row['city'];
$month = static fn (?string $date): string => $date === null ? '' : date('M Y', strtotime($date));
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
?>
<div class="page-header">
    <div>
        <h1>Welcome, <?= e($profile['full_name'] ?? $user->displayName) ?></h1>
        <p class="muted mb-0">
            <?php if ($profile !== null): ?>
                POTVMS reference <span class="ref"><?= e($profile['tvms_reference']) ?></span> ·
            <?php endif; ?>
            retrieved <?= e(format_date($retrievedAt, true)) ?>
        </p>
    </div>
    <?php if ($certificate !== null): ?>
        <div class="actions">
            <a class="btn" href="<?= e(url('/tenant/certificates')) ?>">All certificates</a>
        </div>
    <?php endif; ?>
</div>

<?php if ($profile === null): ?>
    <div class="alert alert-warning" role="status">
        Your identity profile is not set up yet. <a href="<?= e(url('/tenant/profile')) ?>">Complete your profile</a> so landlords can invite you.
    </div>
<?php else: ?>
<div class="dash">
    <?php if ($certificate !== null): ?>
        <?php
        // The signature: the tenant's own certificate drawn as the PDF shows it (their name, the certified
        // address, the dates and its real QR code) beside the phone that has just checked it, on an ink band,
        // the way the landing shows the product. The facts, the validity meter and the actions sit beside it.
        $stage = [
            'reference' => $certificate['reference'],
            'holder' => $certificate['holder_name'],
            'address' => $certificate['address'],
            'city' => $certificate['city'],
            'issued' => $certificate['issued_at'],
            'validUntil' => $certificate['expires_at'],
            'status' => 'valid',
            'qr' => $certificate['qr'],
            'id' => 'tn-stage',
        ];
        ?>
        <section class="focus-panel focus-panel-ink span-12 ws-tn-stage" aria-labelledby="tn-cert-title">
            <div class="focus-copy">
                <p class="eyebrow">Your proof of residence</p>
                <h2 class="focus-title" id="tn-cert-title"><?= $certificate['renew_soon']
                    ? e('Your certificate expires in ' . $plural($certificate['days_left'], 'day', 'days') . '.')
                    : 'Your certificate is valid.' ?></h2>
                <p class="focus-lead">
                    <?php if ($certificate['renew_soon']): ?>
                        Request a new one now, so there is no gap in your proof of residence.
                    <?php elseif ($certificate['address'] !== null): ?>
                        It proves you live at <?= e($certificate['address'] . ', ' . $certificate['city']) ?>. Anyone who scans its QR code sees that it is genuine, never your name, address or ID number.
                    <?php else: ?>
                        It proves you live in <?= e($certificate['city']) ?>; your street address is left off it, as you asked. Anyone who scans its QR code sees that it is genuine.
                    <?php endif; ?>
                </p>
                <div class="ws-tn-stage-meter">
                    <?= Chart::meter('Validity left', $certificate['days_left'], $certificate['days_total'], ($certificate['renew_soon'] ? [
                        'status' => 'warning',
                        'statusLabel' => 'Renew soon',
                    ] : []) + [
                        'valueText' => $plural($certificate['days_left'], 'day', 'days'),
                        'hint' => 'of ' . $certificate['days_total'] . ', until ' . format_date($certificate['expires_at']),
                        'unit' => 'days',
                        'id' => 'tn-validity',
                    ]) ?>
                </div>
                <dl class="ws-tn-stage-facts">
                    <div><dt>Tenancy</dt><dd class="ref"><?= e($certificate['tenancy_reference']) ?></dd></div>
                    <div><dt>Landlord</dt><dd><?= e($certificate['landlord']) ?></dd></div>
                </dl>
                <?php // Its chain of custody, compact, while the chain layer is on (chain/provenance/_compact.php). ?>
                <?php $provenanceHref = url('/tenant/certificates/' . $certificate['id']) . '#provenance'; require dirname(__DIR__) . '/chain/provenance/_compact.php'; ?>
                <div class="actions">
                    <?php if ($certificate['renew_soon']): ?>
                        <a class="btn btn-primary" href="<?= e(url('/tenant/certificates/new')) ?>">Request a new certificate <?= icon('arrow-right') ?></a>
                        <a class="btn" href="<?= e(url('/tenant/certificates/' . $certificate['id'] . '/download')) ?>"><?= icon('download') ?>Download PDF</a>
                    <?php else: ?>
                        <a class="btn btn-primary" href="<?= e(url('/tenant/certificates/' . $certificate['id'] . '/download')) ?>"><?= icon('download') ?>Download PDF</a>
                        <a class="btn" href="<?= e(url('/tenant/certificates/' . $certificate['id'])) ?>"><?= icon('link') ?>Share it</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="focus-media ws-tn-stage-media">
                <?php require dirname(__DIR__) . '/partials/certificate-stage.php'; ?>
            </div>
        </section>
    <?php elseif ($journey !== null): ?>
        <?php
        $stage = (string) $journey['stage'];
        $invitation = $journey['invitation'];
        $starting = $journey['upcoming'];
        $request = $journey['request'];
        $living = $current[0] ?? null;
        [$title, $lead, $primary, $secondary, $art] = match ($stage) {
            'fix_id' => [
                'Your ID document needs another look.',
                'The reviewer could not confirm your identity from the document you uploaded: "' . (string) $trust['review_note'] . '" Upload a clearer copy and it is reviewed again.',
                ['Upload your ID document', url('/tenant/documents')],
                ['View your profile', url('/tenant/profile')],
                'id-upload',
            ],
            'upload_id' => [
                'Start by uploading your ID.',
                'An administrator checks your national ID or passport against your details. A checked identity lets you confirm your tenancy and be issued a certificate.',
                ['Upload your ID document', url('/tenant/documents')],
                ['What the tiers mean', url('/tenant/profile')],
                'id-upload',
            ],
            'id_in_review' => [
                'Your identity is being checked.',
                'You have uploaded ' . $plural((int) $trust['id_documents'], 'identity document', 'identity documents') . '. An administrator reviews it against your details; you do not need to do anything until then.',
                null,
                ['View your profile', url('/tenant/profile')],
                'id-upload',
            ],
            'confirm_invitation' => [
                (string) $invitation['landlord_institution_name'] . ' has recorded you as its tenant.',
                'Confirm that you live, or will live, at ' . $where($invitation) . '. Once you confirm, the tenancy counts towards proof of residence.',
                ['Review the invitation', url('/tenant/tenancies/' . $invitation['id'])],
                null,
                'step-invite-tenant',
            ],
            'await_start' => [
                'Your tenancy starts on ' . format_date((string) $starting['start_date']) . '.',
                'You have confirmed your tenancy at ' . $where($starting) . '. Once you have moved in you can request a certificate for it.',
                null,
                ['View the tenancy', url('/tenant/tenancies/' . $starting['id'])],
                'step-invite-tenant',
            ],
            'find_tenancy' => [
                'Ask your landlord to record your tenancy.',
                'Give your landlord your POTVMS reference, ' . (string) $profile['tvms_reference'] . '. They record the tenancy, you confirm it here, and it counts towards proof of residence.',
                null,
                ['View your profile', url('/tenant/profile')],
                'step-invite-tenant',
            ],
            'answer_reviewer' => [
                'The reviewer needs more information.',
                'Answer the question on request ' . (string) $request['reference'] . ' so it can be decided.',
                ['Answer the reviewer', url('/tenant/certificates/requests/' . $request['id'])],
                null,
                'step-issue-certificate',
            ],
            'request_in_review' => [
                'Your certificate request is being reviewed.',
                'Request ' . (string) $request['reference'] . ' was submitted on ' . format_date((string) $request['created_at']) . '. The administrator checks your tenancy, the property and your identity; you do not need to do anything.',
                null,
                ['View the request', url('/tenant/certificates/requests/' . $request['id'])],
                'step-issue-certificate',
            ],
            'await_endorsement' => [
                'Your home is waiting for council endorsement.',
                'A certificate can be issued once the council endorses ' . ($living !== null ? $where($living) : 'the property') . '. Your landlord has registered it; nothing is needed from you.',
                null,
                ['All my tenancies', url('/tenant/tenancies')],
                'step-issue-certificate',
            ],
            default => [
                $journey['had_certificate'] ? 'Your last certificate is no longer valid.' : 'You can request your certificate.',
                'Your identity is checked and your tenancy' . ($living !== null ? ' at ' . $where($living) : '') . ' is confirmed. Request a proof of residence certificate and the administrator issues it after checking.',
                ['Request a certificate', url('/tenant/certificates/new')],
                $journey['had_certificate'] ? ['Past certificates', url('/tenant/certificates')] : null,
                $journey['had_certificate'] ? 'certificate-expired' : 'step-issue-certificate',
            ],
        };
        if ($invitation !== null && in_array($stage, ['fix_id', 'upload_id', 'id_in_review'], true)) {
            $lead .= ' ' . $invitation['landlord_institution_name'] . ' is waiting for you to confirm your tenancy at ' . $where($invitation) . '.';
        }
        $stepLabels = ['identity' => 'Identity checked', 'tenancy' => 'Tenancy confirmed', 'certificate' => 'Certificate issued'];
        $stepText = [
            'identity' => [
                'done' => $trust['checked_at'] !== null ? 'Checked ' . format_date($trust['checked_at']) : 'Checked',
                'current' => $stage === 'id_in_review' ? 'In review' : 'Upload your ID',
            ],
            'tenancy' => [
                'done' => $living !== null ? 'Since ' . format_date((string) $living['start_date']) : 'Confirmed',
                'current' => match ($stage) {
                    'confirm_invitation' => 'Waiting for you',
                    'await_start' => 'Starts ' . format_date((string) $starting['start_date']),
                    default => 'Your landlord invites you',
                },
                'todo' => $invitation !== null ? 'Invitation waiting for you' : 'Your landlord invites, you confirm',
            ],
            'certificate' => [
                'current' => match ($stage) {
                    'request_in_review', 'answer_reviewer' => 'Request in review',
                    'await_endorsement' => 'After council endorsement',
                    default => 'Ready to request',
                },
                'todo' => 'Checked and issued by an administrator',
            ],
        ];
        ?>
        <section class="focus-panel span-12 ws-tn-journey" aria-labelledby="tn-journey-title">
            <div class="focus-copy">
                <p class="eyebrow">Your path to proof of residence</p>
                <h2 class="focus-title" id="tn-journey-title"><?= e($title) ?></h2>
                <p class="focus-lead"><?= e($lead) ?></p>
                <ol class="timeline-rail ws-tn-steps" aria-label="Progress">
                    <?php foreach ($journey['steps'] as $step => $state): ?>
                        <li<?= $state === 'done' ? ' class="is-done"' : ($state === 'current' ? ' class="is-current" aria-current="step"' : '') ?>>
                            <span class="rail-label"><?= e($stepLabels[$step]) ?></span>
                            <span class="rail-date"><?= e($stepText[$step][$state] ?? '') ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($primary !== null || $secondary !== null): ?>
                    <div class="actions">
                        <?php if ($primary !== null): ?>
                            <a class="btn btn-primary" href="<?= e($primary[1]) ?>"><?= e($primary[0]) ?> <?= icon('arrow-right') ?></a>
                        <?php endif; ?>
                        <?php if ($secondary !== null): ?>
                            <a class="btn" href="<?= e($secondary[1]) ?>"><?= e($secondary[0]) ?></a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php // An unchecked identity gets the pending drawing: the identity-check art ends in a green check. ?>
            <div class="focus-media"><?= illustration($art) ?></div>
        </section>
    <?php endif; ?>

    <?php ob_start(); ?>
    <section class="card <?= $places === [] ? 'span-4' : 'span-8' ?> ws-tn-places" aria-labelledby="tn-places">
        <div class="section-head">
            <div>
                <h2 id="tn-places">Where you've lived</h2>
                <p class="kv-inline">
                    <span><strong><?= e(count($current)) ?></strong> current</span>
                    <span><strong><?= e(count($upcoming)) ?></strong> upcoming</span>
                    <span><strong><?= e($pastCount) ?></strong> past</span>
                </p>
            </div>
            <a class="section-link" href="<?= e(url('/tenant/tenancies')) ?>">All my tenancies <?= icon('arrow-right') ?></a>
        </div>
        <?php if ($places === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-search') ?></div>
                <p>No confirmed tenancy yet. A tenancy appears here after you confirm your landlord's invitation.</p>
            </div>
        <?php else: ?>
            <ol class="timeline-rail ws-tn-rail" aria-label="Your homes, oldest first">
                <?php foreach ($places as $place): ?>
                    <?php
                    $until = $place['until'] !== null ? $month($place['until']) : 'now';
                    [$class, $when] = match ($place['state']) {
                        'past' => ['is-done', $month($place['start_date']) . ' – ' . $until],
                        'upcoming' => ['', 'Starts ' . format_date($place['start_date'])],
                        default => ['is-current', 'Since ' . $month($place['start_date'])],
                    };
                    ?>
                    <li<?= $class !== '' ? ' class="' . e($class) . '"' : '' ?><?= $place['state'] === 'current' ? ' aria-current="step"' : '' ?>>
                        <span class="rail-label"><?= e(LandlordPropertyName::withUnit($place['stand_number'], $place['unit_label'])) ?></span>
                        <span class="rail-date"><?= e($when) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>

        <?php if ($current !== []): ?>
            <h3 class="ws-tn-subhead">Living now</h3>
            <ul class="ws-tn-homes">
                <?php foreach ($current as $row): ?>
                    <li>
                        <a class="ref" href="<?= e(url('/tenant/tenancies/' . $row['id'])) ?>"><?= e($row['reference']) ?></a>
                        <span class="ws-tn-home-where"><?= e($where($row)) ?> · <?= e($row['landlord_institution_name']) ?></span>
                        <span class="ws-tn-home-when">Since <?= e(format_date($row['start_date'])) ?></span>
                        <?= status_badge('tenancy', (string) $row['status']) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php elseif ($places !== []): ?>
            <p class="muted mb-0 mt-1">No current tenancy yet.<?= $upcoming !== [] ? ' Your confirmed tenancy is listed below with the date it starts.' : '' ?></p>
        <?php endif; ?>

        <?php if ($upcoming !== []): ?>
            <h3 class="ws-tn-subhead">Moving in soon</h3>
            <ul class="ws-tn-homes">
                <?php foreach ($upcoming as $row): ?>
                    <li>
                        <a class="ref" href="<?= e(url('/tenant/tenancies/' . $row['id'])) ?>"><?= e($row['reference']) ?></a>
                        <span class="ws-tn-home-where"><?= e($where($row)) ?> · <?= e($row['landlord_institution_name']) ?></span>
                        <span class="badge badge-info">Starts <?= e(format_date($row['start_date'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php $hh = $household ?? null; ?>
        <?php if ($hh !== null): ?>
            <?php $hhInfo = $hh['household']; ?>
            <a class="ws-hp-link" href="<?= e(url('/tenant/household')) ?>">
                <span class="ws-hp-link-icon"><?= icon('users') ?></span>
                <span class="ws-hp-link-text">
                    <strong><?= $hhInfo === null ? 'No household registered' : 'Household ' . e((string) $hhInfo['reference']) ?></strong>
                    <span><?= $hhInfo === null
                        ? 'Register the people who live with you'
                        : e($hhInfo['member_count'] . ($hhInfo['member_count'] === 1 ? ' person' : ' people') . ' · ' . label((string) $hhInfo['status'])
                            . ($hhInfo['proof']['state'] === 'valid' ? ' · proof valid until ' . format_date((string) $hhInfo['proof']['until']) : '')) ?></span>
                </span>
                <?= icon('arrow-right') ?>
            </a>
        <?php endif; ?>
    </section>

    <?php $placesCard = (string) ob_get_clean(); ?>
    <?php ob_start(); ?>
    <section class="card <?= $places === [] ? 'span-8' : 'span-4' ?> ws-tn-inbox" aria-labelledby="tn-inbox">
        <div class="section-head">
            <div>
                <h2 id="tn-inbox">Invitations and notices</h2>
                <p class="muted"><?= $pending === [] && $notices['unread'] === 0 ? 'Nothing is waiting for you.' : 'Waiting for you to read or confirm.' ?></p>
            </div>
        </div>
        <?php if ($pending === [] && $notices['latest'] === null): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No invitations to confirm. When a landlord records a tenancy for you, it appears here.</p>
            </div>
        <?php else: ?>
            <?php if ($pending !== []): ?>
                <h3 class="ws-tn-subhead">To confirm</h3>
                <?php if ($identityPending): ?>
                    <p class="ws-tn-hold"><?= icon('alert-triangle') ?><span>Your identity must be checked by an administrator before you can confirm a tenancy.
                        <a href="<?= e(url('/tenant/documents')) ?>">Upload your ID document</a> for review. You can still decline an invitation that is not yours.</span></p>
                <?php endif; ?>
                <ol class="activity-feed mb-0">
                    <?php foreach ($pending as $row): ?>
                        <li>
                            <span class="feed-icon"><?= icon('mail') ?></span>
                            <p class="feed-text">
                                <strong><?= e($where($row)) ?></strong>
                                <span class="ws-tn-feed-meta"><?= e($row['landlord_institution_name']) ?> · from <?= e(format_date($row['start_date'])) ?></span>
                                <a href="<?= e(url('/tenant/tenancies/' . $row['id'])) ?>">Review <span class="ref"><?= e($row['reference']) ?></span></a>
                            </p>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>

            <h3 class="ws-tn-subhead">Notices</h3>
            <?php if ($notices['latest'] === null): ?>
                <p class="ws-tn-quiet">No notices. If the police view your record during an investigation, you are told here once the access has ended.</p>
            <?php else: ?>
                <?php $latest = $notices['latest']; ?>
                <ol class="activity-feed mb-0">
                    <li>
                        <span class="feed-icon"><?= icon('bell') ?></span>
                        <p class="feed-text">
                            <strong><?= e($latest['institution_name']) ?></strong> viewed information from your record.
                            <a href="<?= e(url('/tenant/notices/' . $latest['id'])) ?>"><?= $latest['read'] ? 'Read again' : 'Read the notice' ?></a>
                        </p>
                        <time class="feed-time" datetime="<?= e(date('c', strtotime($latest['sent_at']))) ?>"><?= e(format_date($latest['sent_at'])) ?></time>
                    </li>
                </ol>
                <p class="kv-inline ws-tn-inbox-foot">
                    <span><strong><?= e($notices['sent']) ?></strong> <?= $notices['sent'] === 1 ? 'notice' : 'notices' ?></span>
                    <span><strong><?= e($notices['unread']) ?></strong> unread</span>
                    <a class="section-link" href="<?= e(url('/tenant/notices')) ?>">All notices <?= icon('arrow-right') ?></a>
                </p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php $inboxCard = (string) ob_get_clean(); ?>
    <?= $places === [] ? $inboxCard . $placesCard : $placesCard . $inboxCard ?>

    <?php // The path hero above already walks the tiers; the trust-tier rail is shown only beside a certificate. ?>
    <?php if ($journey === null): ?>
    <section class="card span-12 ws-tn-trust" aria-labelledby="tn-trust">
        <div class="section-head">
            <div><h2 id="tn-trust">Your trust tier</h2></div>
            <?= status_badge('trust', $profile['trust_tier']) ?>
        </div>
        <?php
        // The tiers a tenant can reach today (biometric verification is a later integration, §5.4).
        $level = ['pending' => 0, 'identity_checked' => 1, 'tenancy_confirmed' => 2, 'biometric_verified' => 3][$profile['trust_tier']] ?? 0;
        $tierSteps = [
            ['Registered', 'Account created'],
            ['Identity checked', match (true) {
                $trust['checked_at'] !== null => format_date($trust['checked_at']),
                $level >= 1 => 'Checked',
                default => 'Next step',
            }],
            ['Tenancy confirmed', $level >= 2 ? 'Reached' : ($level === 1 ? 'Next step' : 'After the identity check')],
        ];
        ?>
        <div class="ws-tn-trust-body">
            <ol class="timeline-rail ws-tn-tiers" aria-label="Trust tiers">
                <?php foreach ($tierSteps as $index => [$text, $when]): ?>
                    <li<?= $index <= $level ? ' class="is-done"' : ($index === $level + 1 ? ' class="is-current" aria-current="step"' : '') ?>>
                        <span class="rail-label"><?= e($text) ?></span>
                        <span class="rail-date"><?= e($when) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
            <div>
                <p class="ws-tn-tier-note"><?= e($tierNotice[$profile['trust_tier']] ?? '') ?></p>
                <a class="section-link" href="<?= e(url('/tenant/profile')) ?>">Your profile and identity <?= icon('arrow-right') ?></a>
            </div>
        </div>
    </section>
    <?php endif; ?>
</div>
<?php endif; ?>
