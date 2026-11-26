<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Metadata;

/**
 * What MetadataStripper found in one image file.
 */
final class MetadataReport {

  /**
   * Kinds of metadata that can be reported in $found.
   */
  public const EXIF = 'exif';
  public const LOCATION = 'location';
  public const THUMBNAIL = 'thumbnail';
  public const XMP = 'xmp';
  public const IPTC = 'iptc';
  public const COMMENT = 'comment';
  public const TEXT = 'text';
  public const EXTRA_IMAGES = 'extra_images';
  public const TRAILER = 'trailer';
  public const OTHER = 'other';

  /**
   * Creates a report.
   *
   * @param string|null $format
   *   'jpeg', 'png', 'webp', 'gif', 'avif', 'heif', or NULL when unknown.
   * @param bool $wellFormed
   *   FALSE when the container could not be walked to its end.
   * @param int $orientation
   *   The EXIF orientation, 1 to 8; 1 when absent.
   * @param list<string> $found
   *   The kinds of removable metadata present, from the constants above.
   * @param bool $animated
   *   Whether the image has more than one frame.
   * @param bool $headerComplete
   *   Whether every place metadata can sit was walked. For a JPEG that is
   *   everything before the first scan; a file cut short inside its picture
   *   data is still complete in this sense, and can still be cleaned.
   */
  public function __construct(
    public readonly ?string $format,
    public readonly bool $wellFormed = TRUE,
    public readonly int $orientation = 1,
    public readonly array $found = [],
    public readonly bool $animated = FALSE,
    public readonly bool $headerComplete = TRUE,
  ) {}

  /**
   * Whether the format is one this module cleans without re-encoding.
   */
  public function canStripLosslessly(): bool {
    return $this->headerComplete && in_array($this->format, ['jpeg', 'png', 'webp'], TRUE);
  }

  /**
   * Whether metadata may remain that a lossless walk cannot remove.
   *
   * A JPEG, PNG or WebP whose metadata section could not be walked: the
   * walk stopped before every place metadata can sit was seen.
   */
  public function needsReencode(): bool {
    return !$this->headerComplete && in_array($this->format, ['jpeg', 'png', 'webp'], TRUE);
  }

  /**
   * Whether anything removable was found.
   */
  public function hasMetadata(): bool {
    return $this->found !== [];
  }

  /**
   * Whether GPS coordinates were found, in EXIF or XMP.
   */
  public function hasLocation(): bool {
    return in_array(self::LOCATION, $this->found, TRUE);
  }

}
