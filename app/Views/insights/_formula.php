<?php
/**
 * The Residential Stability Index, explained where it is shown (plan §3: a documented index, not a black box).
 * Included, not rendered alone.
 *
 * @var array{text: string, components: array<string, string>, weights: array<string, float>} $formula
 * @var string $formulaClass  the .dash span
 */

?>
<section class="card <?= e($formulaClass) ?> ws-an-formula" id="stability-index" aria-labelledby="an-formula">
    <div class="section-head">
        <div>
            <h2 id="an-formula">How the stability index is calculated</h2>
            <p class="muted">An area score from 0 to 100, never a score of a person.</p>
        </div>
    </div>
    <p class="ws-an-formula-text"><?= e($formula['text']) ?></p>
    <dl class="ws-an-terms">
        <?php foreach ($formula['components'] as $term => $meaning): ?>
            <div>
                <dt><?= e($term) ?><span class="ws-an-weight"><?= e((int) round($formula['weights'][$term] * 100)) ?>%</span></dt>
                <dd><?= e($meaning) ?></dd>
            </div>
        <?php endforeach; ?>
    </dl>
    <p class="muted small mb-0">Scored only where an area has at least 5 verified households and 5 current tenancies, and rounded to a whole
        number. 75 and over reads as settled, 55 to 74 as steady, below 55 as changing.</p>
</section>
