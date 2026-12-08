<?php
/**
 * The certificate stage: a Proof of Residence Certificate drawn like the real PDF
 * (app/Views/pdf/certificate.php: the green frame, the house mark, the reference, the holder and
 * address, the two dates, the QR block with its "Verify this certificate" note) and, beside it, a
 * phone that has just scanned the QR code and answers with the live status at display size.
 * The landing's product moment (home/_stage.php, redacted) and a tenant's own certificate
 * (real mode) share this one composition (docs/design-system.md §8 "Certificate stage").
 *
 *   <?php $stage = [...]; require __DIR__ . '/../partials/certificate-stage.php'; ?>
 *
 * @var array{
 *     reference: string,
 *     issued: string,
 *     validUntil: string,
 *     status?: string,
 *     holder?: string|null,
 *     address?: string|null,
 *     city?: string|null,
 *     redacted?: bool,
 *     qr?: array{size: int, path: string}|null,
 *     phoneText?: string|null,
 *     statusDate?: string|null,
 *     label?: string|null,
 *     layout?: string,
 *     panel?: bool,
 *     id?: string|null,
 * } $stage
 *
 *   reference   the certificate reference (POR-…), printed on the paper and on the phone
 *   issued      Y-m-d (or a datetime) the certificate was issued
 *   validUntil  Y-m-d (or a datetime) it expires
 *   status      valid | expired | revoked (default valid): drives the phone's answer (word, glyph,
 *               colour) the way the public check page shows it. The paper never changes: a printed
 *               copy looks intact whatever its status, which is the point the phone makes.
 *   redacted    true (default when no holder is given): the holder's name and address are drawn as
 *               blank bars (the landing's sample). false: the holder's own name and address, escaped.
 *   holder      the holder's name (real mode)
 *   address     the certified address on one line; null prints "Address withheld at holder's request"
 *               as the PDF does
 *   city        the certified city: after the address ("…, Harare"), or alone under the withheld note
 *   qr          QR module geometry from TenantCertificatePageService::qr() (a size in modules with the
 *               4-module quiet zone included, and one path of "M x y h w v1 h-w z" runs). The path is
 *               checked against that alphabet and escaped. Omitted in redacted mode: the landing's
 *               sample code is drawn. Null in real mode (no QR while a certificate is not valid): the
 *               QR block shows a muted placeholder instead of a code.
 *   phoneText   the line under the status word (default per status, the check page's wording)
 *   statusDate  Y-m-d the certificate was revoked (revoked only: the phone's second row says it)
 *   label       the accessible description of the whole scene (default: a sentence built from the
 *               reference, the dates and the status, never the holder's name or address)
 *   layout      'fluid' (default: the scene adapts to its own container, for workspaces) or 'landing'
 *               (the landing's viewport breakpoints in public.css keep that band pixel-identical)
 *   panel       true: the scene stands on an ink panel (.cert-stage-ink), the way the landing's band
 *               shows it; false (default) leaves the surface to the caller
 *   id          an id for the figure
 */
$stage = is_array($stage ?? null) ? $stage : [];
$stageStatus = in_array($stage['status'] ?? 'valid', ['valid', 'expired', 'revoked'], true) ? (string) ($stage['status'] ?? 'valid') : 'valid';
$stageReference = (string) ($stage['reference'] ?? '');
$stageHolder = isset($stage['holder']) && trim((string) $stage['holder']) !== '' ? (string) $stage['holder'] : null;
$stageRedacted = (bool) ($stage['redacted'] ?? ($stageHolder === null));
$stageAddress = isset($stage['address']) && trim((string) $stage['address']) !== '' ? (string) $stage['address'] : null;
$stageCity = isset($stage['city']) && trim((string) $stage['city']) !== '' ? (string) $stage['city'] : null;
$stageIssued = (string) ($stage['issued'] ?? '');
$stageUntil = (string) ($stage['validUntil'] ?? '');
$stageLayout = ($stage['layout'] ?? 'fluid') === 'landing' ? 'landing' : 'fluid';
$stageId = isset($stage['id']) ? (string) preg_replace('/[^a-z0-9-]/', '', strtolower((string) $stage['id'])) : '';

// The QR block: the caller's module geometry (validated: only the run alphabet the service emits),
// the landing's sample code in redacted mode, or a placeholder when a real certificate shows none.
$stageQr = null;
if (isset($stage['qr']) && is_array($stage['qr'])
    && is_numeric($stage['qr']['size'] ?? null) && (int) $stage['qr']['size'] > 8
    && is_string($stage['qr']['path'] ?? null) && preg_match('/^[Mmhvz0-9 .-]*$/', $stage['qr']['path']) === 1) {
    $stageQr = ['size' => (int) $stage['qr']['size'], 'path' => $stage['qr']['path']];
}
$stageSample = $stageQr === null && $stageRedacted && !array_key_exists('qr', $stage);
$stageSampleQr = 'M0 0h7v1h-7zM8 0h2v1h-2zM11 0h1v1h-1zM16 0h1v1h-1zM18 0h7v1h-7zM0 1h1v1h-1zM6 1h1v1h-1zM9 1h2v1h-2zM12 1h1v1h-1zM15 1h1v1h-1z'
    . 'M18 1h1v1h-1zM24 1h1v1h-1zM0 2h1v1h-1zM2 2h3v1h-3zM6 2h1v1h-1zM8 2h1v1h-1zM12 2h3v1h-3zM18 2h1v1h-1zM20 2h3v1h-3zM24 2h1v1h-1z'
    . 'M0 3h1v1h-1zM2 3h3v1h-3zM6 3h1v1h-1zM8 3h1v1h-1zM11 3h1v1h-1zM14 3h2v1h-2zM18 3h1v1h-1zM20 3h3v1h-3zM24 3h1v1h-1zM0 4h1v1h-1z'
    . 'M2 4h3v1h-3zM6 4h1v1h-1zM8 4h2v1h-2zM11 4h1v1h-1zM13 4h2v1h-2zM18 4h1v1h-1zM20 4h3v1h-3zM24 4h1v1h-1zM0 5h1v1h-1zM6 5h1v1h-1z'
    . 'M8 5h2v1h-2zM14 5h3v1h-3zM18 5h1v1h-1zM24 5h1v1h-1zM0 6h7v1h-7zM8 6h1v1h-1zM10 6h1v1h-1zM12 6h1v1h-1zM14 6h1v1h-1zM16 6h1v1h-1z'
    . 'M18 6h7v1h-7zM8 7h1v1h-1zM12 7h2v1h-2zM16 7h1v1h-1zM2 8h2v1h-2zM6 8h1v1h-1zM11 8h2v1h-2zM14 8h1v1h-1zM16 8h1v1h-1zM19 8h1v1h-1z'
    . 'M1 9h1v1h-1zM3 9h2v1h-2zM7 9h1v1h-1zM9 9h1v1h-1zM12 9h1v1h-1zM14 9h1v1h-1zM16 9h1v1h-1zM18 9h1v1h-1zM20 9h1v1h-1zM22 9h3v1h-3z'
    . 'M1 10h2v1h-2zM5 10h3v1h-3zM9 10h1v1h-1zM12 10h1v1h-1zM15 10h4v1h-4zM22 10h2v1h-2zM0 11h1v1h-1zM2 11h1v1h-1zM8 11h3v1h-3z'
    . 'M14 11h1v1h-1zM17 11h1v1h-1zM20 11h2v1h-2zM23 11h1v1h-1zM0 12h2v1h-2zM4 12h3v1h-3zM8 12h1v1h-1zM10 12h1v1h-1zM12 12h2v1h-2z'
    . 'M17 12h3v1h-3zM21 12h2v1h-2zM24 12h1v1h-1zM0 13h6v1h-6zM9 13h3v1h-3zM13 13h1v1h-1zM16 13h5v1h-5zM23 13h1v1h-1zM0 14h1v1h-1z'
    . 'M4 14h1v1h-1zM6 14h1v1h-1zM8 14h1v1h-1zM12 14h2v1h-2zM15 14h1v1h-1zM17 14h1v1h-1zM19 14h1v1h-1zM21 14h4v1h-4zM4 15h2v1h-2z'
    . 'M7 15h1v1h-1zM9 15h1v1h-1zM12 15h2v1h-2zM15 15h3v1h-3zM19 15h1v1h-1zM22 15h2v1h-2zM3 16h2v1h-2zM6 16h2v1h-2zM13 16h2v1h-2z'
    . 'M16 16h6v1h-6zM23 16h2v1h-2zM8 17h1v1h-1zM11 17h1v1h-1zM14 17h3v1h-3zM20 17h2v1h-2zM24 17h1v1h-1zM0 18h7v1h-7zM8 18h1v1h-1z'
    . 'M11 18h1v1h-1zM14 18h3v1h-3zM18 18h1v1h-1zM20 18h2v1h-2zM23 18h2v1h-2zM0 19h1v1h-1zM6 19h1v1h-1zM9 19h1v1h-1zM14 19h3v1h-3z'
    . 'M20 19h3v1h-3zM0 20h1v1h-1zM2 20h3v1h-3zM6 20h1v1h-1zM8 20h2v1h-2zM11 20h1v1h-1zM14 20h7v1h-7zM22 20h3v1h-3zM0 21h1v1h-1z'
    . 'M2 21h3v1h-3zM6 21h1v1h-1zM8 21h3v1h-3zM14 21h1v1h-1zM18 21h2v1h-2zM21 21h2v1h-2zM24 21h1v1h-1zM0 22h1v1h-1zM2 22h3v1h-3z'
    . 'M6 22h1v1h-1zM12 22h1v1h-1zM14 22h1v1h-1zM16 22h2v1h-2zM19 22h1v1h-1zM21 22h1v1h-1zM24 22h1v1h-1zM0 23h1v1h-1zM6 23h1v1h-1z'
    . 'M8 23h1v1h-1zM10 23h1v1h-1zM12 23h6v1h-6zM23 23h1v1h-1zM0 24h7v1h-7zM9 24h5v1h-5zM15 24h2v1h-2zM18 24h1v1h-1zM20 24h5v1h-5z';

// The phone's answer: the public check page's wording, glyph and colour for each status.
[$stagePhoneWord, $stagePhoneDefault, $stagePhoneDateLabel, $stagePhoneMark] = [
    'valid' => ['Valid', 'Genuine and in force', 'Valid until', '<circle class="cert-phone-disc" cx="24" cy="24" r="24"/><g class="cert-phone-mark"><path d="M14.5 24.75l6.25 6.25L33.75 17.5"/></g>'],
    'expired' => ['Expired', 'Genuine, but past its expiry date', 'Expired on',
        '<circle class="cert-phone-disc" cx="24" cy="24" r="24"/><g class="cert-phone-mark"><circle cx="24" cy="24" r="10.5"/><path d="M24 18v6.5l4.25 2.75"/></g>'],
    'revoked' => ['Revoked', 'Withdrawn and no longer valid', 'Revoked on', '<circle class="cert-phone-disc" cx="24" cy="24" r="24"/><g class="cert-phone-mark"><path d="M17 17l14 14M31 17L17 31"/></g>'],
][$stageStatus];
$stagePhoneText = isset($stage['phoneText']) && trim((string) $stage['phoneText']) !== '' ? (string) $stage['phoneText'] : $stagePhoneDefault;
$stagePhoneDate = $stageStatus === 'revoked' ? (string) ($stage['statusDate'] ?? '') : $stageUntil;
if ($stageStatus === 'revoked' && $stagePhoneDate === '') {
    $stagePhoneDateLabel = 'Expiry date';
    $stagePhoneDate = $stageUntil;
}

$stageLabel = isset($stage['label']) && trim((string) $stage['label']) !== ''
    ? (string) $stage['label']
    : ($stageRedacted
        ? 'A certificate that has just been verified: a sample Proof of Residence Certificate with its reference, its issue and expiry dates and its QR code, and a phone that has scanned the code and answers ' . $stagePhoneWord
        : 'Certificate ' . $stageReference . ' drawn as the PDF shows it, issued ' . format_date($stageIssued) . ' and valid until '
            . format_date($stageUntil) . ($stageQr !== null ? ', with its QR code' : '') . ', and a phone that has checked it and answers ' . $stagePhoneWord);

// The QR's corner frame and scan beam sit in the sample's 25-module space; a real code of N modules
// is scaled into that space, so the frame and the sweep are the same at every code version.
$stageQrModules = $stageQr !== null ? max(1, $stageQr['size'] - 8) : 25;
$stageQrScale = $stageQr !== null ? rtrim(rtrim(number_format(25 / $stageQrModules, 5, '.', ''), '0'), '.') : '1';

$stageSceneClass = 'cert-scene is-' . $stageStatus . ($stageRedacted ? ' is-redacted' : '');
?>
<?php if ($stageLayout !== 'landing'): ?>
<div class="cert-stage cert-stage-fluid<?= !empty($stage['panel']) ? ' cert-stage-ink' : '' ?>">
<?php endif; ?>
        <figure class="<?= e($stageSceneClass) ?>"<?= $stageId !== '' ? ' id="' . e($stageId) . '"' : '' ?> data-reveal
                role="img" aria-label="<?= e($stageLabel) ?>">
            <div class="cert-doc">
                <div class="cert-doc-frame">
                    <div class="cert-doc-head">
                        <?php $logoVariant = 'ink'; $logoWordmark = true; $logoTag = 'Property Owners and Tenants Verification Management System'; require __DIR__ . '/logo.php'; ?>
                        <p class="cert-doc-ref"><span>Certificate reference</span><span class="ref"><?= e($stageReference) ?></span></p>
                    </div>
                    <p class="cert-doc-title">Proof of Residence Certificate</p>
                    <p class="cert-doc-sub">Issued electronically in place of a landlord affidavit</p>
                    <div class="cert-doc-body">
                        <p>This is to certify that</p>
                        <?php if ($stageRedacted): ?>
                            <span class="cert-doc-bar cert-doc-bar-name"></span>
                        <?php else: ?>
                            <span class="cert-doc-holder"><?= e($stageHolder) ?></span>
                        <?php endif; ?>
                        <p>is recorded in the POTVMS register as the confirmed tenant resident at</p>
                        <?php if ($stageRedacted): ?>
                            <span class="cert-doc-bar cert-doc-bar-address"></span>
                        <?php elseif ($stageAddress !== null): ?>
                            <span class="cert-doc-address"><?= e($stageAddress . ($stageCity !== null ? ', ' . $stageCity : '')) ?></span>
                        <?php else: ?>
                            <span class="cert-doc-withheld">Address withheld at holder’s request</span>
                            <?php if ($stageCity !== null): ?><span class="cert-doc-address"><?= e($stageCity) ?></span><?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="cert-doc-dates">
                        <p><span>Issued on</span><strong><?= e(format_date($stageIssued)) ?></strong></p>
                        <p><span>Valid until</span><strong><?= e(format_date($stageUntil)) ?></strong></p>
                    </div>
                    <div class="cert-doc-verify">
                        <svg class="cert-doc-qr" viewBox="-4 -4 33 33" xmlns="http://www.w3.org/2000/svg" focusable="false">
                            <?php if ($stageSample): ?>
                                <path class="cert-doc-qr-code" d="<?= e($stageSampleQr) ?>" shape-rendering="crispEdges"/>
                            <?php elseif ($stageQr !== null): ?>
                                <g transform="scale(<?= e($stageQrScale) ?>) translate(-4 -4)"><path class="cert-doc-qr-code" d="<?= e($stageQr['path']) ?>" shape-rendering="crispEdges"/></g>
                            <?php else: ?>
                                <rect class="cert-doc-qr-void" x="0" y="0" width="25" height="25" rx="1.5"/>
                                <path class="cert-doc-qr-slash" d="M8.5 8.5l8 8M16.5 8.5l-8 8"/>
                            <?php endif; ?>
                            <path class="cert-doc-qr-frame" d="M-2.5 3.5V-2.5H3.5M21.5 -2.5H27.5V3.5M27.5 21.5V27.5H21.5M3.5 27.5H-2.5V21.5"/>
                            <?php if ($stageSample || $stageQr !== null): ?>
                                <path class="cert-doc-qr-beam" d="M-3.25 12.5H28.25"/>
                            <?php endif; ?>
                        </svg>
                        <div>
                            <p class="cert-doc-verify-title">Verify this certificate</p>
                            <p>Scan the QR code. The check page shows live whether this certificate is valid, expired or revoked. It never shows the holder’s name, address or ID number.</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="cert-phone">
                <div class="cert-phone-screen">
                    <span class="cert-phone-notch"></span>
                    <p class="cert-phone-label"><?= icon('qr') ?>Certificate check</p>
                    <div class="cert-phone-answer">
                        <svg class="cert-phone-glyph" viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg" focusable="false">
                            <?= $stagePhoneMark ?>
                        </svg>
                        <p class="cert-phone-word"><?= e($stagePhoneWord) ?></p>
                        <p class="cert-phone-text"><?= e($stagePhoneText) ?></p>
                    </div>
                    <dl class="cert-phone-dl">
                        <div><dt>Reference</dt><dd class="ref"><?= e($stageReference) ?></dd></div>
                        <div><dt><?= e($stagePhoneDateLabel) ?></dt><dd><?= e(format_date($stagePhoneDate)) ?></dd></div>
                    </dl>
                    <p class="cert-phone-note"><?= icon('eye-off') ?>No name, address or ID number is ever shown.</p>
                    <span class="cert-phone-bar"></span>
                </div>
            </div>
        </figure>
<?php if ($stageLayout !== 'landing'): ?>
</div>
<?php endif; ?>
