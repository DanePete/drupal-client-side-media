<?php

declare(strict_types=1);

namespace Drupal\client_side_media;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The resolved processing settings for one upload element.
 *
 * Built by SettingsResolver from the site defaults, the field's own settings
 * and the field's server-side limits, so the browser and the server work
 * towards the same result whichever of them ends up processing the image.
 */
final class ProcessingSettings {

  /**
   * Creates the settings.
   *
   * @param int $maxWidth
   *   Largest width in pixels, or 0 for no limit.
   * @param int $maxHeight
   *   Largest height in pixels, or 0 for no limit.
   * @param \Drupal\client_side_media\OutputFormat $format
   *   The format processed images are saved in.
   * @param int $quality
   *   Quality for lossy formats, from 1 to 100.
   * @param bool $stripMetadata
   *   Whether to remove EXIF, GPS, XMP, IPTC and comments.
   * @param bool $convertHeic
   *   Whether to convert HEIC and HEIF photos.
   * @param list<string> $extensions
   *   The lowercase extensions the upload element accepts; empty for any.
   * @param int $minWidth
   *   The field's minimum width, which resizing never goes below.
   * @param int $minHeight
   *   The field's minimum height, which resizing never goes below.
   */
  public function __construct(
    public readonly int $maxWidth,
    public readonly int $maxHeight,
    public readonly OutputFormat $format,
    public readonly int $quality,
    public readonly bool $stripMetadata,
    public readonly bool $convertHeic,
    public readonly array $extensions = [],
    public readonly int $minWidth = 0,
    public readonly int $minHeight = 0,
  ) {}

  /**
   * The maximum dimensions in the 'WxH' form core's validator reads.
   *
   * @return string
   *   For example '2560x2560', '2560x' or 'x1080'; empty for no limit.
   */
  public function maxDimensions(): string {
    if ($this->maxWidth === 0 && $this->maxHeight === 0) {
      return '';
    }
    return ($this->maxWidth ?: '') . 'x' . ($this->maxHeight ?: '');
  }

  /**
   * The maximum size, for people.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   For example "up to 2560 × 2560 pixels" or "up to 1000 pixels wide".
   */
  public function maximumLabel(): TranslatableMarkup {
    $args = ['@width' => $this->maxWidth, '@height' => $this->maxHeight];
    return match (TRUE) {
      $this->maxWidth > 0 && $this->maxHeight > 0 => new TranslatableMarkup('up to @width × @height pixels', $args),
      $this->maxWidth > 0 => new TranslatableMarkup('up to @width pixels wide', $args),
      $this->maxHeight > 0 => new TranslatableMarkup('up to @height pixels tall', $args),
      default => new TranslatableMarkup('any size'),
    };
  }

  /**
   * The settings handed to the browser.
   *
   * @return array<string, mixed>
   *   A JSON-serializable array read by js/client_side_media.js.
   */
  public function toClientSettings(): array {
    return [
      'maxWidth' => $this->maxWidth,
      'maxHeight' => $this->maxHeight,
      'minWidth' => $this->minWidth,
      'minHeight' => $this->minHeight,
      'format' => $this->format->value,
      'quality' => $this->quality,
      'stripMetadata' => $this->stripMetadata,
      'convertHeic' => $this->convertHeic,
      'extensions' => $this->extensions,
    ];
  }

}
