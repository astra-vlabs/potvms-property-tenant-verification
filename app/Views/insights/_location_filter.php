<?php
/**
 * The location filter of an insights page (TC56): where the figures are from (a breadcrumb back up the hierarchy)
 * and a GET form to choose a province, district, city and ward or locality. Each select lists only the areas
 * under the selection above it and inside what the viewer may see (a council: its own city's wards and
 * localities; a landlord: the places of their own properties). Without JavaScript the form submits with its
 * button; app.js submits it on change and clears the levels below the one changed. Included, not rendered alone.
 *
 * @var array{crumbs: list<array{id: string, level: string, label: string, query: array<string, string>}>,
 *     selects: array<string, array{selected: string, options: list<array<string, string>>, enabled: bool}>,
 *     keep: array<string, string>, council: bool, rootLabel?: string} $filter
 * @var array{label: string, level: string, filtered: bool, query: array<string, string>} $scope
 * @var string $basePath
 */

$labels = ['province' => 'Province', 'district' => 'District', 'city' => 'City', 'area' => 'Ward or locality'];
$any = ['province' => 'All provinces', 'district' => 'All districts', 'city' => 'All cities', 'area' => 'The whole city'];
$crumbs = $filter['crumbs'];
$choices = array_sum(array_map(static fn (array $sel): int => count($sel['options']), $filter['selects']));
if ($choices === 0 && count($crumbs) < 2) {
    return; // nothing to choose from (no areas recorded yet)
}
?>
<section class="ws-an-loc" aria-label="Location">
    <nav class="ws-an-crumbs" aria-label="Where these figures are from">
        <span class="ws-an-crumbs-icon"><?= icon('map-pin') ?></span>
        <ol>
            <?php foreach ($crumbs as $i => $crumb): ?>
                <?php $last = $i === count($crumbs) - 1; ?>
                <?php $text = $i === 0 && isset($filter['rootLabel']) ? $filter['rootLabel'] : $crumb['label']; ?>
                <li>
                    <?php if ($last): ?>
                        <span aria-current="location"><?= e($text) ?></span>
                    <?php else: ?>
                        <a href="<?= e(url($basePath, $crumb['query'] + $filter['keep'])) ?>"><?= e($text) ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    </nav>

    <form method="get" action="<?= e(url($basePath)) ?>" class="filters ws-an-loc-form" data-location-filter>
        <?php foreach ($filter['selects'] as $level => $select): ?>
            <?php if ($select['options'] === [] && $level !== 'area') {
                continue;
            } ?>
            <div class="field">
                <label for="loc-<?= e($level) ?>"><?= e($labels[$level]) ?></label>
                <select id="loc-<?= e($level) ?>" name="<?= e($level) ?>" data-location-level="<?= e($level) ?>"<?= $select['enabled'] ? '' : ' disabled' ?>>
                    <option value=""><?= e($select['enabled'] ? $any[$level] : 'Choose a city first') ?></option>
                    <?php if ($level === 'area'): ?>
                        <?php $groups = []; ?>
                        <?php foreach ($select['options'] as $option) {
                            $groups[$option['group']][] = $option;
                        } ?>
                        <?php foreach ($groups as $group => $options): ?>
                            <optgroup label="<?= e($group) ?>">
                                <?php foreach ($options as $option): ?>
                                    <option value="<?= e($option['value']) ?>"<?= $option['value'] === $select['selected'] ? ' selected' : '' ?>><?= e($option['label']) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <?php foreach ($select['options'] as $option): ?>
                            <option value="<?= e($option['value']) ?>"<?= $option['value'] === $select['selected'] ? ' selected' : '' ?>><?= e($option['label']) ?></option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
        <?php endforeach; ?>
        <?php foreach (['rank', 'trend'] as $kept): ?>
            <?php if (isset($filter['keep'][$kept])): ?>
                <input type="hidden" name="<?= e($kept) ?>" value="<?= e($filter['keep'][$kept]) ?>">
            <?php endif; ?>
        <?php endforeach; ?>
        <div class="ws-an-loc-actions">
            <button type="submit" class="btn">Show</button>
            <?php if ($scope['filtered']): ?>
                <a class="btn btn-ghost" href="<?= e(url($basePath)) ?>">Clear</a>
            <?php endif; ?>
        </div>
    </form>
</section>
