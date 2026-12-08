<?php
/**
 * Landing band 03 "How it works": ONE continuous drawing in four frames. The same certificate
 * travels along one rail: an empty dashed slot while the property is registered (on the brand
 * stripe, where the story's home always stands), a record the landlord drafts and the tenant
 * confirms, the issued certificate (QR block, gold seal), and finally the scan that verifies it.
 *
 * Each frame is its own 280x224 SVG so the captions below can sit in the same grid column: on
 * wide screens the frames abut with no gap and the rail (y = 200) runs through them unbroken;
 * on phones they stack under a vertical rail (public.css .home-journey). Grammar and colours
 * follow docs/design-system.md §4 (.il-* classes only); the frames reveal left to right
 * (.il-d1 … .il-d4). Decorative: every caption says in words what its frame shows.
 *
 * @var list<array{0: string, 1: string}> $steps  [title, text] per step, in order
 */
$qrSmall = 'M172 140h12v12h-12zM174 142v8h8v-8zM176 144h4v4h-4zM188 140h12v12h-12zM190 142v8h8v-8zM192 144h4v4h-4zM172 156h12v12h-12z'
    . 'M174 158v8h8v-8zM176 160h4v4h-4zM184 140h4v4h-4zM184 148h4v4h-4zM172 152h4v4h-4zM180 152h4v4h-4zM184 152h4v4h-4zM192 152h4v4h-4z'
    . 'M188 156h4v4h-4zM196 156h4v4h-4zM184 160h4v4h-4zM192 160h4v4h-4zM196 160h4v4h-4zM188 164h4v4h-4zM196 164h4v4h-4zM184 164h4v4h-4z'
    . 'M176 152h4v4h-4z';
$seal = 'M244 51.4Q247.99 49.12 250.3 53.09Q254.89 53.11 254.91 57.7Q258.88 60.01 256.6 64Q258.88 67.99 254.91 70.3Q254.89 74.89 250.3 74.91'
    . 'Q247.99 78.88 244 76.6Q240.01 78.88 237.7 74.91Q233.11 74.89 233.09 70.3Q229.12 67.99 231.4 64Q229.12 60.01 233.09 57.7Q233.11 53.11 237.7 53.09'
    . 'Q240.01 49.12 244 51.4Z';
// The certificate body shared by frames 2-4: its lift plane, the paper and the text bars.
$certificate = '<rect class="il-shade" x="164" y="72" width="88" height="116" rx="8"/>'
    . '<rect class="il-paper" x="156" y="64" width="88" height="116" rx="8"/>'
    . '<path class="il-text-ink" d="M172 86h36"/><path class="il-text" d="M172 102h56"/><path class="il-text" d="M172 114h40"/>';
$next = '<path class="il-stroke hj-next" d="M266 194l6 6-6 6"/>';
$frames = [
    // 01 Register the property: the home on the brand stripe, its map pin; the certificate is only a dashed slot.
    '<path class="il-stroke il-draw il-d1" d="M8 200H24M136 200H280" pathLength="1"/>'
        . '<rect class="il-paper" x="102" y="84" width="12" height="36" rx="2"/>'
        . '<path class="il-paper il-draw il-d1" d="M32 124L80 84L128 124V200H32Z" pathLength="1"/>'
        . '<g class="il-fade il-d1"><rect class="il-green" x="24" y="198" width="28" height="4"/><rect class="il-gold" x="52" y="198" width="28" height="4"/>'
        . '<rect class="il-red" x="80" y="198" width="28" height="4"/><rect class="il-ink" x="108" y="198" width="28" height="4"/></g>'
        . '<g class="il-fade il-d1"><path class="il-stroke" d="M72 198V172a4 4 0 0 1 4 -4H84a4 4 0 0 1 4 4V198"/>'
        . '<rect class="il-stroke" x="44" y="140" width="16" height="16" rx="2"/><path class="il-stroke" d="M52 140v16M44 148h16"/>'
        . '<rect class="il-stroke" x="100" y="140" width="16" height="16" rx="2"/><path class="il-stroke" d="M108 140v16M100 148h16"/></g>'
        . '<rect class="il-stroke il-stroke-mute hj-dash" x="156" y="64" width="88" height="116" rx="8"/>'
        . '<path class="il-stroke il-stroke-mute" d="M200 114v12M194 120h12"/>'
        . '<g class="il-pop il-d2"><path class="il-stroke il-gold" d="M140 80C136 64.6 124 44.8 124 36A16 16 0 0 1 156 36C156 44.8 144 64.6 140 80Z"/>'
        . '<circle class="il-paper" cx="140" cy="36" r="6"/></g>'
        . $next,
    // 02 Invite the tenant: the landlord's node and the tenant's node are both tied to the record; the tenant confirms.
    '<path class="il-stroke" d="M0 200H280"/>'
        . '<path class="il-stroke il-draw il-d2" d="M74 96H156M114 156H156" pathLength="1"/>'
        . '<circle class="il-paper" cx="52" cy="96" r="22"/><path class="il-stroke" d="M42 99L52 90L62 99V107H42Z"/>'
        . '<circle class="il-paper" cx="92" cy="156" r="22"/><circle class="il-stroke" cx="92" cy="150" r="5"/><path class="il-stroke" d="M83 167a9 7 0 0 1 18 0"/>'
        . '<g class="il-shift">' . $certificate . '<rect class="il-shade" x="172" y="140" width="28" height="28" rx="2"/></g>'
        . '<g class="il-pop il-d3"><circle class="il-green" cx="110" cy="138" r="10"/><path class="il-stroke il-stroke-paper" d="M105.8 138.2L108.8 141.2L114.4 135"/></g>'
        . $next,
    // 03 Issue the certificate: the administrator's review (a checked clipboard), then the QR block and the gold seal.
    '<path class="il-stroke" d="M0 200H280"/>'
        . '<rect class="il-paper" x="40" y="92" width="72" height="96" rx="8"/><rect class="il-paper" x="60" y="84" width="32" height="16" rx="4"/>'
        . '<path class="il-text" d="M56 120h40"/><path class="il-text" d="M56 132h28"/>'
        . '<path class="il-stroke il-draw il-d3" d="M58 160l8 8 18-20" pathLength="1"/>'
        . '<g class="il-shift">' . $certificate . '<path class="il-ink" d="' . $qrSmall . '"/>'
        . '<g class="il-pop il-d3"><path class="il-stroke il-gold" d="' . $seal . '"/><path class="il-stroke il-stroke-ink" d="M238.71 64.25L242.49 68.03L249.54 60.22"/></g></g>'
        . '<path class="il-stroke il-draw il-d4" d="M255 44.95L260 36.29M264.67 56.48L274.07 53.06" pathLength="1"/>'
        . $next,
    // 04 Scan to verify: a phone reads the QR block and shows the green answer; the rail ends in a green dot.
    '<path class="il-stroke" d="M0 200H254"/><circle class="il-green" cx="264" cy="200" r="6"/>'
        . $certificate . '<path class="il-ink" d="' . $qrSmall . '"/>'
        . '<path class="il-stroke il-gold" d="' . $seal . '"/><path class="il-stroke il-stroke-ink" d="M238.71 64.25L242.49 68.03L249.54 60.22"/>'
        . '<path class="il-stroke il-stroke-green" d="M166 146V136H176M196 136H206V146M206 162V172H196M176 172H166V162"/>'
        . '<path class="il-stroke il-stroke-green hj-dash il-fade il-d4" d="M118 154H160"/>'
        . '<g class="il-shift-x"><rect class="il-paper" x="40" y="68" width="72" height="128" rx="14"/><rect class="il-ink" x="64" y="76" width="24" height="5" rx="2.5"/>'
        . '<path class="il-text-ink" d="M60 150h32"/><path class="il-text" d="M56 162h40"/><rect class="il-ink" x="56" y="174" width="40" height="10" rx="5"/></g>'
        . '<g class="il-pop il-d4"><circle class="il-green" cx="76" cy="116" r="18"/><path class="il-stroke il-stroke-paper" d="M68.4 116.4L73.8 121.8L83.8 110.6"/></g>',
];
?>
<ol class="home-journey">
    <?php foreach ($steps as $i => [$stepTitle, $stepText]): ?>
        <li class="home-journey-step il-hover">
            <div class="home-journey-frame">
                <svg class="il il-journey" viewBox="0 0 280 224" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false"><?= $frames[$i] ?></svg>
            </div>
            <h3><span class="home-journey-num"><?= e(sprintf('%02d', $i + 1)) ?></span><?= e($stepTitle) ?></h3>
            <p><?= e($stepText) ?></p>
        </li>
    <?php endforeach; ?>
</ol>
