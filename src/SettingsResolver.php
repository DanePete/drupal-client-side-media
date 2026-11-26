<?php

declare(strict_types=1);

namespace Drupal\client_side_media;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\editor\EditorInterface;
use Drupal\file\Plugin\Field\FieldType\FileItem;
use Drupal\image\Plugin\Field\FieldType\ImageItem;

/**
 * Works out what processing applies to a file or image field.
 *
 * The site defaults apply to every image field that has no settings of its
 * own. File fields are never processed unless a field asks for it, because a
 * file field that accepts JPEGs is often a download where the original bytes
 * matter. The field's own server-side limits always win over the module's
 * settings: the browser must never produce an image the server would reject or
 * resize again.
 */
final class SettingsResolver {

  /**
   * The field follows the site defaults (image fields) or is off (files).
   */
  public const MODE_DEFAULT = 'default';

  /**
   * The field has its own settings.
   */
  public const MODE_CUSTOM = 'custom';

  /**
   * The field is never processed.
   */
  public const MODE_DISABLED = 'disabled';

  /**
   * Values used when configuration is missing or incomplete.
   *
   * @var array{max_width: int, max_height: int, format: string, quality: int, strip_metadata: bool, convert_heic: bool}
   */
  public const FALLBACK = [
    'max_width' => 2560,
    'max_height' => 2560,
    'format' => 'original',
    'quality' => 82,
    'strip_metadata' => TRUE,
    'convert_heic' => TRUE,
  ];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ImageFactory $imageFactory,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Whether the field stores files, so its uploads can be processed.
   */
  public function isSupported(FieldDefinitionInterface $field): bool {
    return is_a($field->getItemDefinition()->getClass(), FileItem::class, TRUE);
  }

  /**
   * Whether the field is an image field.
   */
  public function isImageField(FieldDefinitionInterface $field): bool {
    return is_a($field->getItemDefinition()->getClass(), ImageItem::class, TRUE);
  }

  /**
   * The field's processing mode.
   *
   * @return string
   *   One of the MODE_* constants.
   */
  public function mode(FieldDefinitionInterface $field): string {
    if ($field instanceof ThirdPartySettingsInterface) {
      $mode = $field->getThirdPartySetting('client_side_media', 'mode');
      if ($mode === self::MODE_CUSTOM || $mode === self::MODE_DISABLED) {
        return $mode;
      }
    }
    return self::MODE_DEFAULT;
  }

  /**
   * Whether image fields without their own settings are processed.
   */
  public function imageFieldsEnabled(): bool {
    return (bool) ($this->configFactory->get('client_side_media.settings')->get('image_fields') ?? TRUE);
  }

  /**
   * Whether images uploaded through CKEditor 5 are processed.
   */
  public function editorImagesEnabled(): bool {
    return (bool) ($this->configFactory->get('client_side_media.settings')->get('editor_images') ?? TRUE);
  }

  /**
   * The largest image, in pixels, the server decodes to rotate or resize.
   *
   * @return int
   *   0 when the server never decodes.
   */
  public function serverMaxPixels(): int {
    $megapixels = $this->configFactory->get('client_side_media.settings')->get('server_max_megapixels');
    return max(0, (int) ($megapixels ?? 40)) * 1000000;
  }

  /**
   * The effective settings for images uploaded through a CKEditor 5 editor.
   *
   * Inline images follow the site defaults, within the editor's own maximum
   * dimensions. NULL when inline images are not processed or the editor
   * does not allow uploads.
   */
  public function forEditor(EditorInterface $editor): ?ProcessingSettings {
    if (!$this->editorImagesEnabled() || $editor->getEditor() !== 'ckeditor5') {
      return NULL;
    }
    $upload = $editor->getImageUploadSettings();
    if (empty($upload['status'])) {
      return NULL;
    }
    $width = (int) ($upload['max_dimensions']['width'] ?? 0);
    $height = (int) ($upload['max_dimensions']['height'] ?? 0);
    $max = $width || $height ? ($width ?: '') . 'x' . ($height ?: '') : '';
    return $this->build($this->defaults(), [], $max);
  }

  /**
   * The site default processing values, completed from FALLBACK.
   *
   * @return array{max_width: int, max_height: int, format: string, quality: int, strip_metadata: bool, convert_heic: bool}
   *   The normalized values.
   */
  public function defaults(): array {
    $values = $this->configFactory->get('client_side_media.settings')->get('defaults');
    return $this->normalize(is_array($values) ? $values : []);
  }

  /**
   * The field's own values, completed from the site defaults.
   *
   * @return array{max_width: int, max_height: int, format: string, quality: int, strip_metadata: bool, convert_heic: bool}
   *   The normalized values, whatever the mode.
   */
  public function fieldValues(FieldDefinitionInterface $field): array {
    $values = [];
    if ($field instanceof ThirdPartySettingsInterface) {
      $stored = $field->getThirdPartySetting('client_side_media', 'settings');
      $values = is_array($stored) ? $stored : [];
    }
    return $this->normalize($values + $this->defaults());
  }

  /**
   * The effective settings for uploads to a field, or NULL when off.
   */
  public function forField(FieldDefinitionInterface $field): ?ProcessingSettings {
    if (!$this->isSupported($field)) {
      return NULL;
    }
    $is_image = $this->isImageField($field);
    $values = match ($this->mode($field)) {
      self::MODE_DISABLED => NULL,
      self::MODE_CUSTOM => $this->fieldValues($field),
      default => $is_image && $this->imageFieldsEnabled() ? $this->defaults() : NULL,
    };
    if ($values === NULL) {
      return NULL;
    }

    $extensions = $this->allowedExtensions($field);
    $this->moduleHandler->alter('client_side_media_settings', $values, $field);
    $values = $this->normalize($values);

    return $this->build(
      $values,
      $extensions,
      $is_image ? (string) $field->getSetting('max_resolution') : '',
      $is_image ? (string) $field->getSetting('min_resolution') : '',
    );
  }

  /**
   * Builds settings from values and the element's own limits.
   *
   * Also used for upload elements that are not fields, through the
   * '#client_side_media' element property.
   *
   * @param array<string, mixed> $values
   *   Values keyed like the configuration (max_width, format, ...).
   * @param list<string> $extensions
   *   The extensions the element accepts; empty for any.
   * @param string $maxResolution
   *   The element's own maximum, as 'WxH' (either side may be empty).
   * @param string $minResolution
   *   The element's own minimum, as 'WxH' (either side may be empty).
   */
  public function build(array $values, array $extensions = [], string $maxResolution = '', string $minResolution = ''): ProcessingSettings {
    $values = $this->normalize($values);
    [$field_max_w, $field_max_h] = self::parseDimensions($maxResolution);
    [$min_w, $min_h] = self::parseDimensions($minResolution);

    $max_w = self::tighter($values['max_width'], $field_max_w);
    $max_h = self::tighter($values['max_height'], $field_max_h);
    // A cap below the field's minimum would make the server reject the result,
    // so the minimum wins.
    if ($max_w > 0 && $max_w < $min_w) {
      $max_w = $min_w;
    }
    if ($max_h > 0 && $max_h < $min_h) {
      $max_h = $min_h;
    }

    return new ProcessingSettings(
      maxWidth: $max_w,
      maxHeight: $max_h,
      format: OutputFormat::tryFrom($values['format']) ?? OutputFormat::Original,
      quality: $values['quality'],
      stripMetadata: $values['strip_metadata'],
      convertHeic: $values['convert_heic'],
      extensions: array_values(array_unique(array_map('strtolower', $extensions))),
      minWidth: $min_w,
      minHeight: $min_h,
    );
  }

  /**
   * The extensions the field accepts, as the core widget computes them.
   *
   * Image fields only accept what the image toolkit can read, so 'heic' and,
   * without GD's AVIF support, 'avif' are dropped here exactly as
   * ImageWidget::formElement() drops them.
   *
   * @return list<string>
   *   Lowercase extensions; empty for any.
   */
  public function allowedExtensions(FieldDefinitionInterface $field): array {
    $setting = trim((string) $field->getSetting('file_extensions'));
    $extensions = $setting === '' ? [] : preg_split('/[\s,]+/', strtolower($setting), -1, PREG_SPLIT_NO_EMPTY);
    if ($this->isImageField($field)) {
      $supported = $this->imageFactory->getSupportedExtensions();
      $extensions = $extensions ? array_intersect($extensions, $supported) : $supported;
    }
    return array_values(array_unique($extensions ?: []));
  }

  /**
   * The extensions the current image toolkit can read.
   *
   * @return list<string>
   *   Lowercase extensions.
   */
  public function toolkitExtensions(): array {
    return array_values(array_map('strtolower', $this->imageFactory->getSupportedExtensions()));
  }

  /**
   * Coerces values to their types and ranges, filling gaps from FALLBACK.
   *
   * @param array<string, mixed> $values
   *   Raw values from configuration, a form or an alter hook.
   *
   * @return array{max_width: int, max_height: int, format: string, quality: int, strip_metadata: bool, convert_heic: bool}
   *   The normalized values.
   */
  public function normalize(array $values): array {
    $values += self::FALLBACK;
    $format = is_string($values['format']) && OutputFormat::tryFrom($values['format']) ? $values['format'] : self::FALLBACK['format'];
    return [
      'max_width' => max(0, min(65535, (int) $values['max_width'])),
      'max_height' => max(0, min(65535, (int) $values['max_height'])),
      'format' => $format,
      'quality' => max(1, min(100, (int) $values['quality'])),
      'strip_metadata' => (bool) $values['strip_metadata'],
      'convert_heic' => (bool) $values['convert_heic'],
    ];
  }

  /**
   * Parses 'WxH' dimensions, where either side may be empty.
   *
   * @return array{0: int, 1: int}
   *   Width and height; 0 where not set or malformed.
   */
  public static function parseDimensions(string $dimensions): array {
    if (!preg_match('/^\s*(\d*)\s*x\s*(\d*)\s*$/i', $dimensions, $matches)) {
      return [0, 0];
    }
    return [(int) $matches[1], (int) $matches[2]];
  }

  /**
   * The stricter of two limits, where 0 means no limit.
   */
  private static function tighter(int $a, int $b): int {
    if ($a === 0) {
      return $b;
    }
    if ($b === 0) {
      return $a;
    }
    return min($a, $b);
  }

}
