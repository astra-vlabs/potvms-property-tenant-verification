<?php
/**
 * Score helpers shared by the landlord and tenant rating views (included with
 * `$scores = require ...`). Returns closures that produce escaped markup:
 *
 * - `pips(label, score, meaning)`: a 1–5 score as five small dots, the first `score` filled
 *   (ink on the neutral chart track). One image to assistive technology ("Rent payment: 4 out of 5,
 *   Good"); the short label and the number stay visible, so the dots never carry the value alone.
 * - `meters(rating, criteria, scoreLabels, idPrefix)`: the three criterion scores as meters
 *   (Chart::meter, ink, "4 / 5" as the headline and the score's meaning as the hint).
 *
 * @return array{pips: callable(string, int, string): string, meters: callable(array<string, mixed>, array<string, string>, array<int, string>, string): string}
 */

use App\Core\Chart;

return [
    'pips' => static function (string $label, int $score, string $meaning): string {
        $score = max(0, min(5, $score));
        $dots = '';
        for ($i = 1; $i <= 5; $i++) {
            $dots .= '<span class="ws-rate-pip' . ($i <= $score ? ' is-on' : '') . '"></span>';
        }

        return '<span class="ws-rate-pips" role="img" aria-label="' . e($label . ': ' . $score . ' out of 5' . ($meaning !== '' ? ', ' . $meaning : '')) . '">'
            . '<span class="ws-rate-pips-label" aria-hidden="true">' . e($label) . '</span>'
            . '<span class="ws-rate-pips-dots" aria-hidden="true">' . $dots . '</span>'
            . '<span class="ws-rate-pips-value" aria-hidden="true">' . e((string) $score) . '</span>'
            . '</span>';
    },
    'meters' => static function (array $rating, array $criteria, array $scoreLabels, string $idPrefix): string {
        $out = '';
        foreach ($criteria as $key => $text) {
            $score = (int) $rating[$key];
            $out .= Chart::meter($text, $score, 5, [
                'valueText' => $score . ' / 5',
                'hint' => $scoreLabels[$score] ?? '',
                'id' => $idPrefix . '-' . str_replace('_', '-', $key),
            ]);
        }

        return $out;
    },
];
