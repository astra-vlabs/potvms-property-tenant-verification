<?php
/**
 * Summary of all validation errors from the previous request (place at the top of a form).
 */
$all = errors();
if ($all === []) {
    return;
}
?>
<div class="alert alert-error" role="alert">
    <p><strong>Please correct the following:</strong></p>
    <ul>
        <?php foreach ($all as $messages): ?>
            <?php foreach ($messages as $message): ?>
                <li><?= e($message) ?></li>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </ul>
</div>
