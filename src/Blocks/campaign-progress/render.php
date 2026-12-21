<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

/**
 * render.php for famehelsinki/campaign-progress
 *
 * Reserves the enabled rows. The view script gets the numbers from the backend, so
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
<div <?php echo $wrapper_attrs; ?>>
  <div class="fame-progress__skeleton" aria-hidden="true">
    <?php if ($options['showName']) : ?>
      <div class="fame-progress__name"></div>
    <?php endif; ?>
    <?php if ($options['showAmounts'] || $options['showPercent']) : ?>
      <div class="fame-progress__summary">
        <?php if ($options['showAmounts']) : ?>
          <div class="fame-progress__amounts">
            <div class="fame-progress__raised"></div>
            <div class="fame-progress__goal"></div>
          </div>
        <?php endif; ?>
        <?php if ($options['showPercent']) : ?>
          <div class="fame-progress__percent"></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <div class="fame-progress__bar"></div>
    <?php if ($options['showDonors'] || $options['showEndDate']) : ?>
      <div class="fame-progress__details">
        <?php if ($options['showDonors']) : ?>
          <div class="fame-progress__donors"></div>
        <?php endif; ?>
        <?php if ($options['showEndDate']) : ?>
          <div class="fame-progress__end-date"></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
