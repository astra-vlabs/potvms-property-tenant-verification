<?php
/**
 * An investigative scope as the InvestigativeAccess contract holds it: a bitmask badge (docs/CHAIN-ZRP.md).
 * Three cells, highest bit first (4 tenancy history, 2 current residence, 1 identity summary), each reading 1
 * or 0, then the mask's value. Sighted users read the bits; assistive technology hears the scopes in words.
 *
 * @var list<array{bit: int, on: bool, scope: string}> $maskBits ZrpChainService::scopeBits()
 */
$maskValue = array_sum(array_map(static fn (array $b): int => $b['on'] ? $b['bit'] : 0, $maskBits));
// In words, in the order the rest of POTVMS lists scopes (lowest bit first).
$maskWords = array_reverse(array_values(array_map(
    static fn (array $b): string => strtolower(label($b['scope'])),
    array_filter($maskBits, static fn (array $b): bool => $b['on']),
)));
$maskTitle = implode(' · ', array_map(static fn (array $b): string => $b['bit'] . ' ' . strtolower(label($b['scope'])), $maskBits));
?>
<span class="zrp-mask" title="Scope bits: <?= e($maskTitle) ?>">
    <span class="zrp-mask-bits" aria-hidden="true"><?php foreach ($maskBits as $maskBit): ?><span class="zrp-mask-bit<?= $maskBit['on'] ? ' is-on' : '' ?>"><?= $maskBit['on'] ? '1' : '0' ?></span><?php endforeach; ?></span>
    <span class="zrp-mask-value" aria-hidden="true"><?= e($maskValue) ?></span>
    <span class="sr-only">Scope bits <?= e(implode('', array_map(static fn (array $b): string => $b['on'] ? '1' : '0', $maskBits))) ?>: <?= e($maskWords === [] ? 'none' : implode(', ', $maskWords)) ?></span>
</span>
