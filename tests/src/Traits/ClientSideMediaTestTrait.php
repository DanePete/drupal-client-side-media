<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Traits;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\FieldConfigInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;

/**
 * Shared setup for browser tests: an article type with image and file fields.
 */
trait ClientSideMediaTestTrait {

  /**
   * Creates the article type with an image, a gallery and an attachment field.
   */
  protected function createArticleWithFields(): void {
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $this->addFileField('image', 'field_image', 1, [
      'file_extensions' => 'png gif jpg jpeg webp avif',
      'alt_field_required' => FALSE,
    ]);
    $this->addFileField('image', 'field_gallery', -1, [
      'file_extensions' => 'png gif jpg jpeg webp',
      'alt_field_required' => FALSE,
    ]);
    $this->addFileField('file', 'field_attachment', 1, ['file_extensions' => 'pdf jpg png gif']);
  }

  /**
   * Adds a file or image field to articles, with its default widget.
   *
   * @param string $type
   *   The field type: 'image' or 'file'.
   * @param string $name
   *   The field name.
   * @param int $cardinality
   *   The cardinality.
   * @param array<string, mixed> $settings
   *   Field settings.
   */
  protected function addFileField(string $type, string $name, int $cardinality, array $settings): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => $type,
      'cardinality' => $cardinality,
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => ucfirst(str_replace(['field_', '_'], ['', ' '], $name)),
      'settings' => $settings,
    ])->save();
    $display = EntityFormDisplay::load('node.article.default') ?? EntityFormDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'article',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $display->setComponent($name, ['type' => $type === 'image' ? 'image_image' : 'file_generic'])->save();
  }

  /**
   * Loads one of the article fields.
   */
  protected function articleField(string $name): FieldConfigInterface {
    $field = FieldConfig::load('node.article.' . $name);
    assert($field instanceof FieldConfigInterface);
    return $field;
  }

  /**
   * Writes a fixture to the temporary directory and returns its real path.
   */
  protected function fixture(string $bytes, string $name): string {
    $directory = $this->container->get('file_system')->getTempDirectory() . '/client_side_media_fixtures';
    if (!is_dir($directory)) {
      mkdir($directory, 0777, TRUE);
    }
    $path = $directory . '/' . $name;
    file_put_contents($path, $bytes);
    return $path;
  }

  /**
   * What the server received, as recorded by client_side_media_test.
   *
   * @return list<array<string, mixed>>
   *   One entry per upload.
   */
  protected function received(): array {
    $this->container->get('state')->resetCache();
    return $this->container->get('state')->get('client_side_media_test.received', []);
  }

  /**
   * The most recently created file entity.
   */
  protected function newestFile(): FileInterface {
    $this->container->get('entity_type.manager')->getStorage('file')->resetCache();
    $ids = $this->container->get('entity_type.manager')->getStorage('file')->getQuery()
      ->accessCheck(FALSE)
      ->sort('fid', 'DESC')
      ->range(0, 1)
      ->execute();
    $file = File::load((int) reset($ids));
    assert($file instanceof FileInterface);
    return $file;
  }

  /**
   * Reads a stored file and reports on it.
   *
   * @return array{bytes: string, format: string|null, width: int, height: int, found: list<string>, orientation: int}
   *   The facts tests assert on.
   */
  protected function describeFile(FileInterface $file): array {
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $size = @getimagesizefromstring($bytes);
    $report = (new MetadataStripper())->inspect($bytes);
    return [
      'bytes' => $bytes,
      'format' => MetadataStripper::detectFormat($bytes),
      'width' => $size ? (int) $size[0] : 0,
      'height' => $size ? (int) $size[1] : 0,
      'found' => $report->found,
      'orientation' => $report->orientation,
    ];
  }

  /**
   * The RGB color of a pixel in an image file's bytes.
   *
   * @return array{int, int, int, int}
   *   Red, green, blue and GD alpha (0 opaque to 127 transparent).
   */
  protected function pixel(string $bytes, int $x, int $y): array {
    $image = imagecreatefromstring($bytes);
    assert($image instanceof \GdImage);
    $rgba = imagecolorat($image, $x, $y);
    return [($rgba >> 16) & 0xFF, ($rgba >> 8) & 0xFF, $rgba & 0xFF, ($rgba >> 24) & 0x7F];
  }

}
