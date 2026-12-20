<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

/**
 * render.php for famehelsinki/campaign-progress
 *
 * Renders an empty shell. The view script gets the numbers from the backend, so
 * a full-page cache in front of WordPress cannot freeze them.
 *
 * @var array<string, mixed>|null $attributes
 */

$attributes = $attributes ?? [];

$campaign = trim((string) ($attributes['campaign'] ?? ''));
if ($campaign === '') {
  return;
}

$options = [];
foreach (['showName', 'showAmounts', 'showPercent', 'showDonors', 'showEndDate'] as $option) {
  $options[$option] = (bool) ($attributes[$option] ?? true);
}

$wrapper_attrs = get_block_wrapper_attributes([
  'class'         => 'fame-progress fame-progress--loading',
  'data-campaign' => $campaign,
  'data-options'  => (string) wp_json_encode($options),
]);

?>
<div <?php echo $wrapper_attrs; ?>></div>
