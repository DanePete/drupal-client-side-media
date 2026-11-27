<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Form;

use Drupal\client_side_media\OutputFormat;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\field\FieldConfigInterface;

/**
 * The client-side processing section of the field settings form.
 *
 * Callbacks here are static and read everything they need from the form, so
 * the field form can be cached and rebuilt over AJAX without serializing any
 * service.
 */
final class FieldSettingsElement {

  /**
   * Builds the shared settings widgets (also used by the site settings form).
   *
   * @param array{max_width: int, max_height: int, format: string, quality: int, strip_metadata: bool, convert_heic: bool} $values
   *   The current values.
   *
   * @return array<string, mixed>
   *   Form elements keyed like the configuration.
   */
  public static function settingsElements(array $values): array {
    $elements['dimensions'] = [
      '#type' => 'fieldset',
      '#title' => new TranslatableMarkup('Maximum dimensions'),
      '#description' => new TranslatableMarkup('Larger images are scaled down to fit, keeping their proportions. Leave a side at 0 for no limit on it. A smaller maximum resolution set on the field itself always wins.'),
      '#attributes' => ['class' => ['container-inline', 'client-side-media-dimensions']],
    ];
    // Laid out like core's own "Maximum image resolution": width × height.
    $elements['dimensions']['max_width'] = [
      '#type' => 'number',
      '#title' => new TranslatableMarkup('Maximum width'),
      '#title_display' => 'invisible',
      '#default_value' => $values['max_width'],
      '#min' => 0,
      '#max' => 65535,
      '#required' => TRUE,
    ];
    $elements['dimensions']['max_height'] = [
      '#type' => 'number',
      '#title' => new TranslatableMarkup('Maximum height'),
      '#title_display' => 'invisible',
      '#default_value' => $values['max_height'],
      '#min' => 0,
      '#max' => 65535,
      '#field_prefix' => '×',
      '#field_suffix' => new TranslatableMarkup('pixels'),
      '#required' => TRUE,
    ];
    $elements['format'] = [
      '#type' => 'radios',
      '#title' => new TranslatableMarkup('Save images as'),
      '#options' => OutputFormat::options(),
      '#default_value' => $values['format'],
      '#description' => new TranslatableMarkup('Images are only re-encoded when they are resized, rotated or converted. A browser that cannot write the chosen format falls back to WebP or JPEG, and a format the field does not accept is never used. AVIF output, and HEIC conversion outside Safari, need a site served over HTTPS.'),
    ];
    $elements['quality'] = [
      '#type' => 'number',
      '#title' => new TranslatableMarkup('Quality'),
      '#default_value' => $values['quality'],
      '#min' => 1,
      '#max' => 100,
      '#required' => TRUE,
      '#description' => new TranslatableMarkup('For JPEG, WebP and AVIF, from 1 to 100. 82 matches WordPress and keeps photos visually unchanged at a fraction of the size.'),
    ];
    $elements['strip_metadata'] = [
      '#type' => 'checkbox',
      '#title' => new TranslatableMarkup('Remove location and other metadata'),
      '#default_value' => $values['strip_metadata'],
      '#description' => new TranslatableMarkup('Removes GPS coordinates, camera and editing data (EXIF, XMP, IPTC), comments and embedded thumbnails, and turns sideways photos upright. Done without re-encoding where possible. The server repeats it for JPEG, PNG and WebP uploads the browser did not process, turning photos upright only within its memory budget; HEIC, AVIF and GIF metadata is only removed when the browser converts the file. When this is off, metadata is kept only while a JPEG stays a JPEG.'),
    ];
    $elements['convert_heic'] = [
      '#type' => 'checkbox',
      '#title' => new TranslatableMarkup('Convert HEIC and HEIF photos'),
      '#default_value' => $values['convert_heic'],
      '#description' => new TranslatableMarkup('iPhones save photos as HEIC, which the server cannot read. The browser converts them to the format above (JPEG when keeping the original format), with Safari’s own decoder or, over HTTPS, the operating system’s HEVC decoder. A browser that can do neither refuses the photo with a message, since there is no server fallback for HEIC.'),
    ];
    return $elements;
  }

  /**
   * Flattens submitted widget values into configuration values.
   *
   * @param array<string, mixed> $submitted
   *   The values of the elements from settingsElements().
   *
   * @return array{max_width: int, max_height: int, format: string, quality: int, strip_metadata: bool, convert_heic: bool}
   *   Typed values.
   */
  public static function valuesFromSubmission(array $submitted): array {
    $format = (string) ($submitted['format'] ?? 'original');
    return [
      'max_width' => (int) ($submitted['dimensions']['max_width'] ?? 0),
      'max_height' => (int) ($submitted['dimensions']['max_height'] ?? 0),
      'format' => OutputFormat::tryFrom($format) ? $format : 'original',
      'quality' => max(1, min(100, (int) ($submitted['quality'] ?? 82))),
      'strip_metadata' => !empty($submitted['strip_metadata']),
      'convert_heic' => !empty($submitted['convert_heic']),
    ];
  }

  /**
   * Builds the section for one field's settings form.
   *
   * @param \Drupal\field\FieldConfigInterface $field
   *   The field being edited.
   * @param string $mode
   *   The field's current mode.
   * @param array{max_width: int, max_height: int, format: string, quality: int, strip_metadata: bool, convert_heic: bool} $values
   *   The field's values, completed from the site defaults.
   * @param string $default_summary
   *   What the site default does for this field, in one sentence.
   * @param list<string> $toolkit_extensions
   *   The extensions the image toolkit reads, for validation.
   *
   * @return array<string, mixed>
   *   The section.
   */
  public static function build(FieldConfigInterface $field, string $mode, array $values, string $default_summary, array $toolkit_extensions): array {
    $element = [
      '#type' => 'details',
      '#title' => new TranslatableMarkup('Client-side image processing'),
      '#open' => $mode !== SettingsResolver::MODE_DEFAULT,
      '#tree' => TRUE,
      '#element_validate' => [[self::class, 'validate']],
      '#client_side_media_image_field' => $field->getType() === 'image',
      '#client_side_media_toolkit_extensions' => $toolkit_extensions,
    ];
    $element['mode'] = [
      '#type' => 'radios',
      '#title' => new TranslatableMarkup('Processing'),
      '#options' => [
        SettingsResolver::MODE_DEFAULT => new TranslatableMarkup('Use the site default: @summary', ['@summary' => $default_summary]),
        SettingsResolver::MODE_CUSTOM => new TranslatableMarkup('Use settings for this field'),
        SettingsResolver::MODE_DISABLED => new TranslatableMarkup('Never process uploads to this field'),
      ],
      '#default_value' => $mode,
    ];
    $element['settings'] = [
      '#type' => 'container',
      '#states' => [
        'visible' => [
          ':input[name="third_party_settings[client_side_media][mode]"]' => ['value' => SettingsResolver::MODE_CUSTOM],
        ],
      ],
    ] + self::settingsElements($values);
    // Required only when they apply; the browser cannot know that.
    $element['settings']['dimensions']['max_width']['#required'] = FALSE;
    $element['settings']['dimensions']['max_height']['#required'] = FALSE;
    $element['settings']['quality']['#required'] = FALSE;
    return $element;
  }

  /**
   * Validates the section: the chosen format must be one the field accepts.
   *
   * @param array<string, mixed> $element
   *   The section element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validate(array &$element, FormStateInterface $form_state): void {
    $submitted = $form_state->getValue(['third_party_settings', 'client_side_media']);
    if (!is_array($submitted) || ($submitted['mode'] ?? '') !== SettingsResolver::MODE_CUSTOM) {
      return;
    }
    $settings = is_array($submitted['settings'] ?? NULL) ? $submitted['settings'] : [];
    foreach (['max_width', 'max_height'] as $side) {
      $raw = $settings['dimensions'][$side] ?? '';
      if ($raw !== '' && (!is_numeric($raw) || (int) $raw < 0 || (int) $raw > 65535)) {
        $form_state->setError($element['settings']['dimensions'][$side], new TranslatableMarkup('The maximum @side must be a whole number from 0 to 65535.', ['@side' => $side === 'max_width' ? new TranslatableMarkup('width') : new TranslatableMarkup('height')]));
      }
    }
    $quality = $settings['quality'] ?? '';
    if ($quality !== '' && (!is_numeric($quality) || (int) $quality < 1 || (int) $quality > 100)) {
      $form_state->setError($element['settings']['quality'], new TranslatableMarkup('Quality must be from 1 to 100.'));
    }

    $format = OutputFormat::tryFrom((string) ($settings['format'] ?? ''));
    if ($format === NULL || $format === OutputFormat::Original) {
      return;
    }
    $allowed = trim((string) $form_state->getValue(['settings', 'file_extensions'], ''));
    $allowed = $allowed === '' ? [] : preg_split('/[\s,]+/', strtolower($allowed), -1, PREG_SPLIT_NO_EMPTY);
    $format_extensions = $format->extensions();
    if ($allowed && !array_intersect($format_extensions, $allowed)) {
      $form_state->setError($element['settings']['format'], new TranslatableMarkup('@format files are not allowed on this field. Add %extension to the allowed file extensions, or choose another format.', [
        '@format' => $format->label(),
        '%extension' => $format_extensions[0],
      ]));
      return;
    }
    if ($element['#client_side_media_image_field'] && !array_intersect($format_extensions, $element['#client_side_media_toolkit_extensions'])) {
      $form_state->setError($element['settings']['format'], new TranslatableMarkup('The image toolkit on this server cannot read @format files, so image fields cannot accept them. Choose another format.', [
        '@format' => $format->label(),
      ]));
    }
  }

  /**
   * Entity builder: stores the section's values as third-party settings.
   *
   * Core copies the whole third_party_settings form value onto the field,
   * which would drop settings other modules keep there without a form
   * element, so those are put back from the unchanged field.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param \Drupal\field\FieldConfigInterface $field
   *   The field being built.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function entityBuilder(string $entity_type_id, FieldConfigInterface $field, array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    $original = method_exists($form_object, 'getEntity') ? $form_object->getEntity() : NULL;
    // Modules with a form element here manage their own settings; only the
    // others' settings, which the wholesale copy dropped, are put back.
    $submitted_all = $form_state->getValue('third_party_settings');
    $with_elements = is_array($submitted_all) ? array_map('strval', array_keys($submitted_all)) : [];
    if ($original instanceof FieldConfigInterface) {
      foreach ($original->getThirdPartyProviders() as $module) {
        if ($module === 'client_side_media' || in_array($module, $with_elements, TRUE)) {
          continue;
        }
        foreach ($original->getThirdPartySettings($module) as $key => $value) {
          if ($field->getThirdPartySetting($module, $key) === NULL) {
            $field->setThirdPartySetting($module, $key, $value);
          }
        }
      }
    }

    $submitted = $form_state->getValue(['third_party_settings', 'client_side_media']);
    $mode = is_array($submitted) ? (string) ($submitted['mode'] ?? '') : '';
    $field->unsetThirdPartySetting('client_side_media', 'mode');
    $field->unsetThirdPartySetting('client_side_media', 'settings');
    if ($mode === SettingsResolver::MODE_CUSTOM) {
      $field->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_CUSTOM);
      $field->setThirdPartySetting('client_side_media', 'settings', self::valuesFromSubmission(is_array($submitted['settings'] ?? NULL) ? $submitted['settings'] : []));
    }
    elseif ($mode === SettingsResolver::MODE_DISABLED) {
      $field->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_DISABLED);
    }
  }

}
