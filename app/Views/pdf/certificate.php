<?php
/**
 * Proof of Residence Certificate — rendered to PDF by dompdf (CertificatePdfBuilder), never
 * served to a browser, so the inline <style> below is not subject to the site's CSP.
 *
 * @var string $reference
 * @var string $holder_name
 * @var bool $disclose_address
 * @var string|null $address
 * @var string $city
 * @var string $issued_at
 * @var string $expires_at
 * @var string $verify_url
 * @var string $qr  PNG data URI of the QR code for $verify_url
 */

// The house mark (partials/logo.php: a house enclosing a check, standing on the four-colour flag stripe),
// drawn for dompdf as an SVG data URI so the downloaded certificate carries the site's mark. dompdf cannot
// read tokens.css: #000000 = --ink (the lines and the fourth segment, --zw-black), #0f7a36 = --zw-green,
// #ffd200 = --zw-gold, #c8102e = --zw-red. Keep them in step with tokens.css and the logo partial.
$houseMark = 'data:image/svg+xml;base64,' . base64_encode(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" width="40" height="40">'
    . '<g fill="none" stroke="#000000" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round">'
    . '<path d="M6.5 17.5 L20 6 L33.5 17.5"/><path d="M10 14.5 V29.5 M30 14.5 V29.5"/><path d="M14.5 21.5 L18.5 25.5 L25.5 18"/></g>'
    . '<rect x="6" y="32" width="7" height="4.5" fill="#0f7a36"/><rect x="13" y="32" width="7" height="4.5" fill="#ffd200"/>'
    . '<rect x="20" y="32" width="7" height="4.5" fill="#c8102e"/><rect x="27" y="32" width="7" height="4.5" fill="#000000"/>'
    . '</svg>'
);
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Proof of Residence Certificate <?= e($reference) ?></title>
    <style>
        /* dompdf cannot read tokens.css, so the token values are written out here (docs/design-system.md §2):
           #0f7a36 = --zw-green, #000000 = --ink, #4b4b4b = --text-body, #6b6b6b = --text-muted,
           #cfcfcc = --line-strong. Keep them in step with tokens.css. */
        @page { margin: 12mm 14mm 12mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #000000; line-height: 1.35; }
        .frame { border: 2.5pt solid #0f7a36; padding: 12pt 16pt 10pt; }
        .band { width: 100%; border-collapse: collapse; margin-bottom: 10pt; }
        .band td { vertical-align: middle; }
        .mark { width: 36pt; }
        .mark img { display: block; width: 36pt; height: 36pt; }
        .org { padding-left: 6pt; font-size: 9pt; color: #6b6b6b; }
        .org strong { display: block; font-size: 13pt; color: #000000; letter-spacing: -0.2pt; }
        .refbox { text-align: right; font-size: 8.5pt; color: #6b6b6b; }
        .refbox span { display: block; font-family: "DejaVu Sans Mono", monospace; font-size: 11.5pt; color: #000000; font-weight: bold; }
        h1 { font-size: 18pt; text-align: center; letter-spacing: 1.5pt; color: #0f7a36; margin: 4pt 0 2pt; }
        .subtitle { text-align: center; color: #6b6b6b; font-size: 9pt; margin: 0 0 10pt; }
        .lead { text-align: center; margin: 0; }
        .holder { text-align: center; font-size: 17pt; font-weight: bold; margin: 4pt 0 6pt; }
        .address { text-align: center; font-size: 12.5pt; margin: 4pt 0 2pt; }
        .withheld { text-align: center; font-style: italic; color: #6b6b6b; margin: 4pt 0 2pt; }
        .dates { width: 100%; border-collapse: collapse; margin: 10pt 0 10pt; }
        .dates td { width: 50%; border: 1pt solid #cfcfcc; padding: 5pt 8pt; text-align: center; }
        .dates .label { display: block; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.8pt; color: #6b6b6b; }
        .dates .value { font-size: 12pt; font-weight: bold; }
        .verify { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
        .verify td { vertical-align: top; }
        .verify .qr { width: 118pt; }
        .verify img { width: 108pt; height: 108pt; }
        .verify h2 { font-size: 11pt; margin: 2pt 0 4pt; color: #0f7a36; }
        .link { font-family: "DejaVu Sans Mono", monospace; font-size: 7.5pt; word-wrap: break-word; }
        .statement { border-top: 1pt solid #cfcfcc; padding-top: 6pt; font-size: 8pt; color: #4b4b4b; line-height: 1.3; }
        .verify p { margin: 0 0 5pt; }
        .statement p { margin: 4pt 0 0; }
        .statement h3 { font-size: 8.5pt; margin: 4pt 0 1pt; }
        .statement ul { margin: 0 0 2pt 12pt; padding: 0; }
        .footer { margin: 8pt 0 0; font-size: 7pt; color: #6b6b6b; text-align: center; }
    </style>
</head>
<body>
<div class="frame">
    <table class="band">
        <tr>
            <td class="mark"><img src="<?= e($houseMark) ?>" alt="POTVMS"></td>
            <td class="org"><strong>POTVMS</strong>Property Owners and Tenants Verification Management System</td>
            <td class="refbox">Certificate reference<span><?= e($reference) ?></span></td>
        </tr>
    </table>

    <h1>PROOF OF RESIDENCE CERTIFICATE</h1>
    <p class="subtitle">Issued electronically in place of a landlord affidavit</p>

    <p class="lead">This is to certify that</p>
    <p class="holder"><?= e($holder_name) ?></p>
    <p class="lead">is recorded in the POTVMS register as the confirmed tenant resident at</p>
    <?php if ($disclose_address && $address !== null): ?>
        <p class="address"><?= e($address) ?>, <?= e($city) ?></p>
    <?php else: ?>
        <p class="withheld">Address withheld at holder's request</p>
        <p class="address"><?= e($city) ?></p>
    <?php endif; ?>

    <table class="dates">
        <tr>
            <td><span class="label">Issued on</span><span class="value"><?= e(format_date($issued_at)) ?></span></td>
            <td><span class="label">Valid until</span><span class="value"><?= e(format_date($expires_at, true)) ?></span></td>
        </tr>
    </table>

    <table class="verify">
        <tr>
            <td class="qr"><img src="<?= e($qr) ?>" alt="QR code linking to the verification page"></td>
            <td>
                <h2>Verify this certificate</h2>
                <p>Scan the QR code, or open the link below. The verification page shows live whether this
                    certificate is valid, expired or revoked, with its reference and dates. It never shows the
                    holder's name, address or ID number.</p>
                <p class="link"><?= e($verify_url) ?></p>
                <p>Banks and authorities with confirmation access can also confirm current residence, with the holder's consent code.</p>
            </td>
        </tr>
    </table>

    <div class="statement">
        <h3>What this certificate confirms</h3>
        <ul>
            <li>On the issue date the holder had an active tenancy at the certified property, created by the property's managing landlord and confirmed by the holder.</li>
            <li>The property is council-endorsed in POTVMS and the holder's identity had been checked.</li>
        </ul>
        <h3>What it does not confirm</h3>
        <ul>
            <li>Legal ownership of the property (this remains with the Deeds Registry and the local authority).</li>
            <li>Residence after the tenancy ends: the certificate is revoked automatically when the tenancy ends, and never valid after the date above.</li>
            <li>Anything about the holder's conduct, income or creditworthiness.</li>
        </ul>
        <p>A printed or forwarded copy proves nothing on its own: always check the live status online. A revoked or expired certificate is not valid even if this document looks intact.</p>
    </div>

    <p class="footer">Certificate <?= e($reference) ?> · Generated by POTVMS · No signature or stamp is required: authenticity is established only by online verification.</p>
</div>
</body>
</html>
