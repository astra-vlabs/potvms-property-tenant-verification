<?php
/**
 * Category B and C of the analytics plan, said honestly (TC53): what this dashboard would need a data source
 * POTVMS does not hold for (no figure is shown or estimated), and what it will never build. Included, not
 * rendered alone.
 *
 * @var list<array{key: string, topic: string, needs: string, source: string}> $gaps
 * @var array{what: string, why: string, instead: string} $declined
 * @var string|null $gapsClass  the .dash span (default span-12)
 */

$gapsClass ??= 'span-12';
?>
<section class="card <?= e($gapsClass) ?> ws-an-gaps" aria-labelledby="an-gaps">
    <div class="section-head">
        <div>
            <h2 id="an-gaps">Not captured by POTVMS</h2>
            <p class="muted">These figures need a source POTVMS does not hold. None is shown and none is estimated.</p>
        </div>
    </div>
    <div class="ws-an-gaps-body">
        <ul class="ws-an-gap-list">
            <?php foreach ($gaps as $gap): ?>
                <li>
                    <span class="ws-an-gap-icon"><?= icon('eye-off') ?></span>
                    <div>
                        <p class="ws-an-gap-topic"><?= e($gap['topic']) ?></p>
                        <p class="ws-an-gap-needs"><?= e($gap['needs']) ?></p>
                        <p class="ws-an-gap-source"><span>Would need</span> <?= e($gap['source']) ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <aside class="ws-an-declined" aria-labelledby="an-declined">
            <p class="eyebrow eyebrow-plain" id="an-declined">Not built, by design</p>
            <p class="ws-an-declined-what"><?= e($declined['what']) ?></p>
            <p><?= e($declined['why']) ?></p>
            <p class="ws-an-declined-instead"><?= icon('check-circle') ?><span><strong>Instead:</strong> <?= e($declined['instead']) ?></span></p>
        </aside>
    </div>
</section>
