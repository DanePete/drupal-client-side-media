<?php

/**
 * @file
 * Hooks provided by the Client-side media module.
 */

declare(strict_types=1);

use Drupal\Core\Field\FieldDefinitionInterface;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the processing settings resolved for a file or image field.
 *
 * Runs after the site defaults and the field's own settings are combined, and
 * before the field's own server-side limits are applied, so a field's maximum
 * resolution and minimum resolution still win. Values are normalized again
 * afterwards, so out-of-range values are clamped.
 *
 * The same settings drive the browser and the server-side fallback, so a
 * change here applies to every upload to the field, processed or not.
 *
 * @param array $settings
 *   The settings, keyed like the configuration:
 *   - max_width: (int) Largest width in pixels, or 0 for no limit.
 *   - max_height: (int) Largest height in pixels, or 0 for no limit.
 *   - format: (string) 'original', 'jpeg', 'webp' or 'avif'.
 *   - quality: (int) 1 to 100.
 *   - strip_metadata: (bool) Whether to remove EXIF, GPS, XMP and IPTC.
 *   - convert_heic: (bool) Whether to convert HEIC and HEIF photos.
 * @param \Drupal\Core\Field\FieldDefinitionInterface $field
 *   The field the upload is for.
 *
 * @see \Drupal\client_side_media\SettingsResolver::forField()
 */
function hook_client_side_media_settings_alter(array &$settings, FieldDefinitionInterface $field): void {
  // Product photos are shown large: allow more pixels on one field.
  if ($field->getName() === 'field_product_photo') {
    $settings['max_width'] = 4000;
    $settings['max_height'] = 4000;
  }
}

/**
 * @} End of "addtogroup hooks".
 */
