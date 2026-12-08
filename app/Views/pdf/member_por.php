<?php
/**
 * Individual Proof of Residence — one member of a verified household (HouseholdMemberPorPdfBuilder).
 * Rendered to PDF by dompdf, never served to a browser, so the inline <style> below is not subject to
 * the site's CSP. The design follows the certificate and the household proof (pdf/certificate.php,
 * pdf/household_por.php): the house mark, the green frame, the four-colour flag rule, the QR block.
 * The identity number is masked; the full number is never printed.
 *
 * @var string $reference
 * @var string $name
 * @var string $relationship         code: head_of_household, spouse, child, extended_family, dependent
 * @var string $relationship_label
 * @var string|null $dependent_role
 * @var string $id_type_label
 * @var string $id_masked
 * @var string $member_since         Y-m-d
 * @var string $head_name
 * @var string $household_reference
 * @var string $tenancy_reference
 * @var string $address
 * @var string $city
 * @var string $valid_from
 * @var string $valid_to
 * @var string $issued_at
 * @var string $verify_url
 * @var string $qr  PNG data URI of the QR code for $verify_url
 */

// The house mark as on the certificate: #000000 = --ink, #0f7a36 = --zw-green, #ffd200 = --zw-gold,
// #c8102e = --zw-red. Keep them in step with tokens.css and the logo partial.
$houseMark = 'data:image/svg+xml;base64,' . base64_encode(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" width="40" height="40">'
    . '<g fill="none" stroke="#000000" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round">'
    . '<path d="M6.5 17.5 L20 6 L33.5 17.5"/><path d="M10 14.5 V29.5 M30 14.5 V29.5"/><path d="M14.5 21.5 L18.5 25.5 L25.5 18"/></g>'
    . '<rect x="6" y="32" width="7" height="4.5" fill="#0f7a36"/><rect x="13" y="32" width="7" height="4.5" fill="#ffd200"/>'
    . '<rect x="20" y="32" width="7" height="4.5" fill="#c8102e"/><rect x="27" y="32" width="7" height="4.5" fill="#000000"/>'
    . '</svg>'
);
$isHead = $relationship === 'head_of_household';
$role = is_string($dependent_role ?? null) && $dependent_role !== '' ? $dependent_role : null;
$as = match ($relationship) {
    'spouse' => 'the spouse of',
    'child' => 'a child of',
    'extended_family' => 'a member of the extended family of',
    'dependent' => 'a dependant' . ($role !== null ? ' (' . $role . ')' : '') . ' of',
    default => 'a member of the household of',
};
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Individual Proof of Residence <?= e($reference) ?></title>
    <style>
        /* dompdf cannot read tokens.css, so the token values are written out here (docs/design-system.md §2):
           #0f7a36 = --zw-green, #ffd200 = --zw-gold, #c8102e = --zw-red, #000000 = --ink, #4b4b4b = --text-body,
           #6b6b6b = --text-muted, #cfcfcc = --line-strong, #f6f6f4 = --canvas. Keep them in step with tokens.css. */
        @page { margin: 12mm 14mm 12mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #000000; line-height: 1.35; }
        .frame { border: 2.5pt solid #0f7a36; padding: 12pt 16pt 10pt; }
        .band { width: 100%; border-collapse: collapse; margin-bottom: 6pt; }
        .band td { vertical-align: middle; }
        .mark { width: 36pt; }
        .mark img { display: block; width: 36pt; height: 36pt; }
        .org { padding-left: 6pt; font-size: 9pt; color: #6b6b6b; }
        .org strong { display: block; font-size: 13pt; color: #000000; letter-spacing: -0.2pt; }
        .refbox { text-align: right; font-size: 8.5pt; color: #6b6b6b; }
        .refbox span { display: block; font-family: "DejaVu Sans Mono", monospace; font-size: 11.5pt; color: #000000; font-weight: bold; }
        .flag { width: 100%; border-collapse: collapse; margin: 0 0 10pt; }
        .flag td { height: 3pt; padding: 0; font-size: 1pt; line-height: 1pt; }
        .flag .g { background: #0f7a36; } .flag .y { background: #ffd200; } .flag .r { background: #c8102e; } .flag .k { background: #000000; }
        h1 { font-size: 17pt; text-align: center; letter-spacing: 1.4pt; color: #0f7a36; margin: 2pt 0 2pt; }
        .subtitle { text-align: center; color: #6b6b6b; font-size: 9pt; margin: 0 0 10pt; }
        .lead { text-align: center; margin: 0; }
        .holder { text-align: center; font-size: 18pt; font-weight: bold; margin: 4pt 0 5pt; }
        .address { text-align: center; font-size: 12.5pt; font-weight: bold; margin: 3pt 0 4pt; }
        .tie { text-align: center; margin: 0 0 2pt; }
        .tie strong { color: #000000; }
        .refs { text-align: center; color: #4b4b4b; font-size: 9pt; margin: 0 0 10pt; }
        .mono { font-family: "DejaVu Sans Mono", monospace; }
        .facts { width: 100%; border-collapse: collapse; margin: 4pt 0 8pt; }
        .facts td { width: 25%; border: 1pt solid #cfcfcc; padding: 5pt 7pt; vertical-align: top; }
        .facts .label { display: block; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.8pt; color: #6b6b6b; }
        .facts .value { font-size: 10pt; font-weight: bold; }
        .facts td.rel { background: #f6f6f4; }
        .dates { width: 100%; border-collapse: collapse; margin: 0 0 10pt; }
        .dates td { width: 50%; border: 1pt solid #cfcfcc; padding: 5pt 8pt; text-align: center; }
        .dates .label { display: block; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.8pt; color: #6b6b6b; }
        .dates .value { font-size: 12pt; font-weight: bold; }
        .verify { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
        .verify td { vertical-align: top; }
        .verify .qr { width: 118pt; }
        .verify img { width: 108pt; height: 108pt; }
        .verify h2 { font-size: 11pt; margin: 2pt 0 4pt; color: #0f7a36; }
        .verify p { margin: 0 0 5pt; }
        .link { font-family: "DejaVu Sans Mono", monospace; font-size: 7.5pt; word-wrap: break-word; }
        .statement { border-top: 1pt solid #cfcfcc; padding-top: 6pt; font-size: 8pt; color: #4b4b4b; line-height: 1.3; }
        .statement h3 { font-size: 8.5pt; margin: 4pt 0 1pt; }
        .statement ul { margin: 0 0 2pt 12pt; padding: 0; }
        .statement p { margin: 4pt 0 0; }
        .footer { margin: 8pt 0 0; font-size: 7pt; color: #6b6b6b; text-align: center; }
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
    <table class="flag" role="presentation"><tr><td class="g">&nbsp;</td><td class="y">&nbsp;</td><td class="r">&nbsp;</td><td class="k">&nbsp;</td></tr></table>

    <h1>INDIVIDUAL PROOF OF RESIDENCE</h1>
    <p class="subtitle">Issued electronically for one member of a verified household in the POTVMS register</p>

    <p class="lead">This is to certify that</p>
    <p class="holder"><?= e($name) ?></p>
    <p class="lead">resides at</p>
    <p class="address"><?= e($address) ?>, <?= e($city) ?></p>
    <?php if ($isHead): ?>
        <p class="tie">as <strong>head of household</strong> <span class="mono"><?= e($household_reference) ?></span>,</p>
        <p class="refs">holding tenancy <span class="mono"><?= e($tenancy_reference) ?></span></p>
    <?php else: ?>
        <p class="tie">as <?= e($as) ?> <strong><?= e($head_name) ?></strong>, head of household <span class="mono"><?= e($household_reference) ?></span>,</p>
        <p class="refs">under tenancy <span class="mono"><?= e($tenancy_reference) ?></span></p>
    <?php endif; ?>

    <table class="facts">
        <tr>
            <td class="rel"><span class="label">Relationship</span><span class="value"><?= e($isHead ? 'Self (head)' : $relationship_label) ?></span></td>
            <td><span class="label">Head of household</span><span class="value"><?= e($head_name) ?></span></td>
            <td><span class="label"><?= e($id_type_label) ?></span><span class="value mono"><?= e($id_masked) ?></span></td>
            <td><span class="label">Member since</span><span class="value"><?= e(format_date($member_since)) ?></span></td>
        </tr>
    </table>

    <table class="dates">
        <tr>
            <td><span class="label">Issued on</span><span class="value"><?= e(format_date($issued_at)) ?></span></td>
            <td><span class="label">Valid until</span><span class="value"><?= e(format_date($valid_to)) ?></span></td>
        </tr>
    </table>

    <table class="verify">
        <tr>
            <td class="qr"><img src="<?= e($qr) ?>" alt="QR code linking to the verification page"></td>
            <td>
                <h2>Verify this proof</h2>
                <p>Scan the QR code, or open the link below. The verification page shows live whether this proof is
                    valid, expired or revoked, with its reference, the household reference, its dates and the
                    relationship type. It never shows a name, the address or an identity number: compare the name
                    above with the identity document of the person presenting it.</p>
                <p class="link"><?= e($verify_url) ?></p>
            </td>
        </tr>
    </table>

    <div class="statement">
        <h3>What this proof confirms</h3>
        <ul>
            <li>On the issue date, the head of household held an active tenancy at this address, recorded by the managing landlord and confirmed by the head of household, and an administrator had verified the household.</li>
            <li>The person named above was an active member of this household, registered as stated, and of no other household in POTVMS, on the issue date.</li>
        </ul>
        <h3>What it does not confirm</h3>
        <ul>
            <li>Ownership of the property, or anything about the person's conduct or income.</li>
            <li>Residence after the person leaves the household (the proof is then revoked), or after the household's tenancy ends (it then expires), and never after the date above.</li>
        </ul>
        <p>The identity number is masked on purpose. A printed copy proves nothing on its own: always check the live status online. The household's own proof of residence lists every member.</p>
    </div>

    <p class="footer">Individual proof <?= e($reference) ?> · Household <?= e($household_reference) ?> · Generated by POTVMS · Authenticity is established only by online verification.</p>
</div>
</body>
</html>
