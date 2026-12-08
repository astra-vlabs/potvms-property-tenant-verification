<?php
/**
 * One event as a sentence, its actor in bold and its record a reference: "<b>Tenant A (Tendai Moyo)</b> confirmed tenancy
 * TN-DEMO-0001" (ChainEventDescriber::describe()). Echoed inline by _block.php and _tx.php.
 *
 * @var array<string, mixed> $sentenceEvent
 */
?><strong><?= e((string) $sentenceEvent['who']) ?></strong> <?= e((string) $sentenceEvent['verb']) ?><?php if ($sentenceEvent['ref'] !== null): ?> <span class="ref"><?= e((string) $sentenceEvent['ref']) ?></span><?php endif; ?><?= $sentenceEvent['tail'] !== '' ? ' ' . e((string) $sentenceEvent['tail']) : '' ?><?= $sentenceEvent['flags']['imported'] ? ' (pre-chain)' : '' ?>
