<?php
/** One KPI tile. @var string $label @var string $value @var string $icon @var string|null $tone @var string|null $hint @var string|null $url */
$tag = !empty($url) ? 'a' : 'div';
?>
<<?= $tag ?> class="stat-card"<?= !empty($url) ? ' href="' . e($url) . '"' : '' ?>><span class="stat-icon <?= e($tone ?? 'tone-blue') ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($label) ?></span><span class="stat-value"><?= e($value) ?></span><?php if (!empty($hint)): ?><span class="stat-hint small text-secondary"><?= e($hint) ?></span><?php endif; ?></<?= $tag ?>>
