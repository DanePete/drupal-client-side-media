<?php

declare(strict_types=1);

namespace Drupal\client_side_media;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The file format a processed image is saved in.
 */
enum OutputFormat: string {

  case Original = 'original';
  case Jpeg = 'jpeg';
  case Webp = 'webp';
  case Avif = 'avif';

  /**
   * The file extensions that identify this format, or none for Original.
   *
   * @return list<string>
   *   Lowercase extensions, the canonical one first.
   */
  public function extensions(): array {
    return match ($this) {
      self::Original => [],
      self::Jpeg => ['jpg', 'jpeg'],
      self::Webp => ['webp'],
      self::Avif => ['avif'],
    };
  }

  /**
   * A label for forms and status messages.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Original => new TranslatableMarkup('Keep the original format (HEIC becomes JPEG)'),
      self::Jpeg => new TranslatableMarkup('JPEG'),
      self::Webp => new TranslatableMarkup('WebP'),
      self::Avif => new TranslatableMarkup('AVIF'),
    };
  }

  /**
   * Options for a form select or radios element.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Labels keyed by format value.
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $case) {
      $options[$case->value] = $case->label();
    }
    return $options;
  }

}
