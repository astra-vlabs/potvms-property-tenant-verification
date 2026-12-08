<?php
/**
 * The brand stripe: four hard-edged solid blocks in flag order (green, gold, red, black).
 * Use once per surface as an identity mark (the layout puts one under the top bar).
 *
 *   <?php $stripeClass = 'brand-stripe-sm'; require __DIR__ . '/../partials/brand-stripe.php'; ?>
 *
 * @var string|null $stripeClass extra classes, e.g. "brand-stripe-sm" (64px wide)
 */
$stripeClass = trim('brand-stripe ' . ($stripeClass ?? ''));
?>
<div class="<?= e($stripeClass) ?>" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
