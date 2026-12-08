<?php
/**
 * Household Proof of Residence — rendered to PDF by dompdf (HouseholdPorPdfBuilder), never served
 * to a browser, so the inline <style> below is not subject to the site's CSP. Identity numbers are
 * masked (plan §3 rule 5); the full numbers are never printed.
 *
 * @var string $reference
 * @var string $household_reference
 * @var string $head_name
 * @var string $address
 * @var string $city
 * @var list<array{name: string, relationship_label: string, id_type_label: string, id_masked: string, registered_at: string}> $members
 * @var string $valid_from
 * @var string $valid_to
 * @var string $issued_at
 * @var string $verify_url
 * @var string $qr  PNG data URI of the QR code for $verify_url
 */

// The house mark as on the certificate (pdf/certificate.php): #000000 = --ink, #0f7a36 = --zw-green,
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
    <title>Household Proof of Residence <?= e($reference) ?></title>
    <style>
        /* dompdf cannot read tokens.css, so the token values are written out here (docs/design-system.md §2):
           #0f7a36 = --zw-green, #000000 = --ink, #4b4b4b = --text-body, #6b6b6b = --text-muted,
           #cfcfcc = --line-strong, #f6f6f4 = --canvas. Keep them in step with tokens.css. */
        @page { margin: 12mm 14mm 12mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5pt; color: #000000; line-height: 1.35; }
        .frame { border: 2.5pt solid #0f7a36; padding: 12pt 16pt 10pt; }
        .band { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
        .band td { vertical-align: middle; }
        .mark { width: 36pt; }
        .mark img { display: block; width: 36pt; height: 36pt; }
        .org { padding-left: 6pt; font-size: 9pt; color: #6b6b6b; }
        .org strong { display: block; font-size: 13pt; color: #000000; }
        .refbox { text-align: right; font-size: 8.5pt; color: #6b6b6b; }
        .refbox span { display: block; font-family: "DejaVu Sans Mono", monospace; font-size: 11pt; color: #000000; font-weight: bold; }
        h1 { font-size: 16.5pt; text-align: center; letter-spacing: 1.2pt; color: #0f7a36; margin: 4pt 0 2pt; }
        .subtitle { text-align: center; color: #6b6b6b; font-size: 8.5pt; margin: 0 0 8pt; }
        .lead { text-align: center; margin: 0; }
        .address { text-align: center; font-size: 12.5pt; font-weight: bold; margin: 3pt 0 2pt; }
        .household { text-align: center; color: #4b4b4b; margin: 0 0 8pt; }
        .members { width: 100%; border-collapse: collapse; margin: 6pt 0 8pt; }
        .members th { text-align: left; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.6pt; color: #6b6b6b; border-bottom: 1pt solid #cfcfcc; padding: 3pt 5pt; }
        .members td { border-bottom: 0.5pt solid #cfcfcc; padding: 4pt 5pt; vertical-align: top; }
        .members tr.head td { background: #f6f6f4; font-weight: bold; }
        .members .mono { font-family: "DejaVu Sans Mono", monospace; font-size: 8.5pt; }
        .dates { width: 100%; border-collapse: collapse; margin: 6pt 0 8pt; }
        .dates td { width: 33%; border: 1pt solid #cfcfcc; padding: 4pt 8pt; text-align: center; }
        .dates .label { display: block; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.8pt; color: #6b6b6b; }
        .dates .value { font-size: 11pt; font-weight: bold; }
        .verify { width: 100%; border-collapse: collapse; margin-bottom: 6pt; }
        .verify td { vertical-align: top; }
        .verify .qr { width: 104pt; }
        .verify img { width: 96pt; height: 96pt; }
        .verify h2 { font-size: 10.5pt; margin: 2pt 0 4pt; color: #0f7a36; }
        .verify p { margin: 0 0 4pt; }
        .link { font-family: "DejaVu Sans Mono", monospace; font-size: 7pt; word-wrap: break-word; }
        .statement { border-top: 1pt solid #cfcfcc; padding-top: 5pt; font-size: 7.5pt; color: #4b4b4b; line-height: 1.3; }
        .statement h3 { font-size: 8pt; margin: 3pt 0 1pt; }
        .statement ul { margin: 0 0 2pt 12pt; padding: 0; }
        .footer { margin: 6pt 0 0; font-size: 7pt; color: #6b6b6b; text-align: center; }
    </style>
</head>
<body>
<div class="frame">
    <table class="band">
        <tr>
            <td class="mark"><img src="<?= e($houseMark) ?>" alt="POTVMS"></td>
            <td class="org"><strong>POTVMS</strong>Property Owners and Tenants Verification Management System</td>
            <td class="refbox">Proof reference<span><?= e($reference) ?></span></td>
        </tr>
    </table>

    <h1>HOUSEHOLD PROOF OF RESIDENCE</h1>
    <p class="subtitle">Issued electronically for a verified household in the POTVMS register</p>

    <p class="lead">The people listed below are registered as the household residing at</p>
    <p class="address"><?= e($address) ?>, <?= e($city) ?></p>
    <p class="household">Household <?= e($household_reference) ?> · head of household <?= e($head_name) ?></p>

    <table class="members">
        <thead><tr><th>Name</th><th>Relationship</th><th>Identity document</th><th>Member since</th></tr></thead>
        <tbody>
        <?php foreach ($members as $member): ?>
            <tr class="<?= $member['relationship_label'] === 'Head of household' ? 'head' : '' ?>">
                <td><?= e($member['name']) ?></td>
                <td><?= e($member['relationship_label']) ?></td>
                <td><?= e($member['id_type_label']) ?> <span class="mono"><?= e($member['id_masked']) ?></span></td>
                <td><?= e(format_date($member['registered_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <table class="dates">
        <tr>
            <td><span class="label">Issued on</span><span class="value"><?= e(format_date($issued_at)) ?></span></td>
            <td><span class="label">Valid until</span><span class="value"><?= e(format_date($valid_to)) ?></span></td>
            <td><span class="label">Members</span><span class="value"><?= e(count($members)) ?></span></td>
        </tr>
    </table>

    <table class="verify">
        <tr>
            <td class="qr"><img src="<?= e($qr) ?>" alt="QR code linking to the verification page"></td>
            <td>
                <h2>Verify this proof</h2>
                <p>Scan the QR code, or open the link below. The verification page shows live whether this proof is
                    valid or expired, with its reference, dates and number of members. It never shows names, the address
                    or identity numbers: compare the names above with the people presenting it.</p>
                <p class="link"><?= e($verify_url) ?></p>
            </td>
        </tr>
    </table>

    <div class="statement">
        <h3>What this proof confirms</h3>
        <ul>
            <li>On the issue date, the head of household held an active tenancy at this address, recorded by the managing landlord and confirmed by the head of household, and an administrator had verified the household.</li>
            <li>Each person listed was an active member of this household, and of no other household in POTVMS, on the issue date.</li>
        </ul>
        <h3>What it does not confirm</h3>
        <ul>
            <li>Ownership of the property, or anything about any member's conduct or income.</li>
            <li>Residence after the tenancy ends: the proof expires when the household is suspended or dissolved, and never after the date above.</li>
        </ul>
        <p>Identity numbers are masked on purpose. A printed copy proves nothing on its own: always check the live status online.</p>
    </div>

    <p class="footer">Household proof <?= e($reference) ?> · Generated by POTVMS · Authenticity is established only by online verification.</p>
</div>
</body>
</html>
