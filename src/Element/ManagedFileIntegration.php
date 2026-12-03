<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Element;

use Drupal\client_side_media\ProcessingSettings;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormStateInterface;

/**
 * Connects a managed_file element to client-side processing.
 *
 * Two steps, because Form API reads them at different times. apply() runs
 * while the element is defined, so its server-side validators are in place
 * when the element's value callback saves the upload (which happens before
 * any #process callback). processElement() runs as a #process callback, once
 * the element has its file input, and hands the settings to the browser.
 *
 * To process uploads on a managed_file element of your own:
 * @code
 * $settings = \Drupal::service(SettingsResolver::class)->build([
 *   'max_width' => 1600,
 *   'max_height' => 1600,
 *   'format' => 'webp',
 * ], ['jpg', 'jpeg', 'png', 'webp']);
 * ManagedFileIntegration::apply($form['photo'], $settings);
 * @endcode
 */
final class ManagedFileIntegration {

  /**
   * The element property that carries the browser settings.
   */
  public const PROPERTY = '#client_side_media';

  /**
   * Prepares an element definition for client-side processing.
   *
   * @param array<string, mixed> $element
   *   A managed_file element definition.
   * @param \Drupal\client_side_media\ProcessingSettings $settings
   *   The settings to apply.
   * @param list<string> $cache_tags
   *   Cache tags of whatever the settings came from, such as the field.
   */
  public static function apply(array &$element, ProcessingSettings $settings, array $cache_tags = []): void {
    $client = $settings->toClientSettings();
    $validators = $element['#upload_validators'] ?? [];
    if ($client['extensions'] === [] && !empty($validators['FileExtension']['extensions'])) {
      $client['extensions'] = preg_split('/[\s,]+/', strtolower((string) $validators['FileExtension']['extensions']), -1, PREG_SPLIT_NO_EMPTY);
    }
    // The browser never sends a re-encoded file larger than core accepts.
    $client['maxBytes'] = (int) ($validators['FileSizeLimit']['fileLimit'] ?? 0);
    $element[self::PROPERTY] = $client;
    $element['#upload_validators'] = self::validators($validators, $settings);
    // The browser settings and the upload help change with the settings.
    $element['#cache']['tags'] = array_values(array_unique(array_merge(
      $element['#cache']['tags'] ?? [],
      ['config:client_side_media.settings'],
      $cache_tags,
    )));
  }

  /**
   * Adds the server-side guard to a validator list.
   *
   * The guard mirrors the browser's work for uploads it did not process:
   * metadata removal, rotation and the dimension cap. It does its own
   * resizing, within a memory budget, rather than adding core's
   * FileImageDimensions: that validator decodes every image it sees, and
   * fields that never asked for a resize would pay for one. A field's own
   * maximum resolution keeps core's validator exactly as core sets it.
   *
   * The guard runs before core's FileImageDimensions, so a sideways photo is
   * turned upright before core resizes it.
   *
   * @param array<string, array<string, mixed>> $validators
   *   The element's validators.
   * @param \Drupal\client_side_media\ProcessingSettings $settings
   *   The settings.
   *
   * @return array<string, array<string, mixed>>
   *   The validators with the guard in place.
   */
  public static function validators(array $validators, ProcessingSettings $settings): array {
    $guard = [
      'stripMetadata' => $settings->stripMetadata,
      'fixOrientation' => $settings->stripMetadata,
      'maxWidth' => $settings->maxWidth,
      'maxHeight' => $settings->maxHeight,
      'minWidth' => $settings->minWidth,
      'minHeight' => $settings->minHeight,
      // Core's size and quota checks run first, on the upload as it came;
      // the guard keeps its own result within the same limits.
      'maxBytes' => (int) ($validators['FileSizeLimit']['fileLimit'] ?? 0),
      'userLimit' => (int) ($validators['FileSizeLimit']['userLimit'] ?? 0),
    ];
    $ordered = [];
    foreach ($validators as $name => $options) {
      if ($name === 'FileImageDimensions') {
        $ordered['ClientSideMediaGuard'] = $guard;
        if (is_string($options['maxDimensions'] ?? NULL)) {
          $options['maxDimensions'] = self::normalizeDimensions($options['maxDimensions']);
        }
      }
      if ($name !== 'ClientSideMediaGuard') {
        $ordered[$name] = $options;
      }
    }
    $ordered += ['ClientSideMediaGuard' => $guard];
    return $ordered;
  }

  /**
   * Fills the empty side of a one-sided 'WxH' maximum.
   *
   * Core's validator compares each side with the string it was given, and
   * any number is greater than an empty string, so '1000x' (which CKEditor 5
   * produces when an editor sets only a width) re-encodes every image and
   * flattens animated GIFs. A side larger than any toolkit can open makes the
   * same limit behave as intended.
   *
   * @param string $dimensions
   *   For example '1000x', 'x800', '1000x0' or '1200x900'.
   *
   * @return string
   *   For example '1000x100000'; unchanged when both or neither side is set.
   */
  public static function normalizeDimensions(string $dimensions): string {
    if (!str_contains($dimensions, 'x')) {
      return $dimensions;
    }
    [$width, $height] = array_map(static fn(string $side): int => (int) trim($side), explode('x', $dimensions, 2));
    if (($width > 0) === ($height > 0)) {
      return $dimensions;
    }
    return ($width ?: 100000) . 'x' . ($height ?: 100000);
  }

  /**
   * Form API #process callback for managed_file elements.
   *
   * Registered for every managed_file element through hook_element_info_alter
   * and does nothing unless apply() prepared the element.
   *
   * @param array<string, mixed> $element
   *   The element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $complete_form
   *   The complete form.
   *
   * @return array<string, mixed>
   *   The processed element.
   */
  public static function processElement(array $element, FormStateInterface $form_state, array &$complete_form): array {
    if (empty($element[self::PROPERTY]) || !is_array($element[self::PROPERTY]) || !isset($element['upload'])) {
      return $element;
    }
    $element['upload']['#attributes']['data-client-side-media'] = Json::encode($element[self::PROPERTY]);
    $element['#attached']['library'][] = 'client_side_media/widget';
    return $element;
  }

}
