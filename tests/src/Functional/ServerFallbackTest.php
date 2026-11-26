<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Functional;

use Drupal\client_side_media\Metadata\MetadataReport;
use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\SettingsResolver;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\client_side_media\TestImages;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests uploads that the browser did not process: the server does the work.
 *
 * BrowserTestBase runs no JavaScript, which is exactly the position of a
 * browser without support, with scripts turned off, or a hand-made request.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class ServerFallbackTest extends BrowserTestBase {

  use ClientSideMediaTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'image', 'file', 'client_side_media', 'client_side_media_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createArticleWithFields();
    $this->drupalLogin($this->drupalCreateUser(['create article content', 'edit own article content', 'access content']));
  }

  /**
   * Saves an article with one uploaded file and returns it.
   */
  private function saveArticle(string $field, string $path): NodeInterface {
    $this->drupalGet('node/add/article');
    $this->submitForm(['title[0][value]' => 'Acme report', 'files[' . $field . '_0]' => $path], 'Save');
    $this->assertSession()->statusMessageContains('Article Acme report has been created.');
    $node = $this->drupalGetNodeByTitle('Acme report');
    $this->assertInstanceOf(NodeInterface::class, $node);
    return $node;
  }

  /**
   * The file stored in a node's file or image field.
   */
  private function fieldFile(NodeInterface $node, string $field): FileInterface {
    $file = $node->get($field)->entity;
    $this->assertInstanceOf(FileInterface::class, $file);
    return $file;
  }

  /**
   * The form carries the settings and tells editors what will happen.
   */
  public function testFormMarkup(): void {
    $this->drupalGet('node/add/article');
    $image = $this->assertSession()->elementExists('css', 'input[name="files[field_image_0]"]');
    $settings = json_decode((string) $image->getAttribute('data-client-side-media'), TRUE);
    $this->assertSame(2560, $settings['maxWidth']);
    $this->assertSame('original', $settings['format']);
    $this->assertTrue($settings['stripMetadata']);
    $this->assertContains('avif', $settings['extensions']);
    $this->assertSession()->elementTextContains('css', '[data-drupal-selector="edit-field-image-wrapper"]', 'Location and camera data are removed from JPEG, PNG and WebP photos.');
    $this->assertSession()->elementTextContains('css', '[data-drupal-selector="edit-field-image-wrapper"]', 'Images larger than 2560 × 2560 pixels are scaled down.');
    // Core's own resize is not added to a field that never asked for one.
    $this->assertSession()->responseNotContains('will be resized');
    // What reaches the browser is invalidated with the settings and the field.
    $tags = (string) $this->getSession()->getResponseHeader('X-Drupal-Cache-Tags');
    $this->assertStringContainsString('config:client_side_media.settings', $tags);
    $this->assertStringContainsString('config:field.field.node.article.field_image', $tags);

    // File fields are left alone unless set up.
    $attachment = $this->assertSession()->elementExists('css', 'input[name="files[field_attachment_0]"]');
    $this->assertFalse($attachment->hasAttribute('data-client-side-media'));
  }

  /**
   * An unprocessed phone photo is rotated, resized and cleaned on the server.
   */
  public function testServerProcessesOriginal(): void {
    $original = TestImages::phoneJpeg(3000, 2000, 6);
    $node = $this->saveArticle('field_image', $this->fixture($original, 'sideways-photo.jpg'));
    $this->assertSession()->statusMessageContains('Its new size is 1707 × 2560 pixels.');

    // The server received the original: nothing happened in a browser.
    $received = $this->received();
    $this->assertCount(1, $received);
    $this->assertSame(sha1($original), $received[0]['sha1']);
    $this->assertContains(MetadataReport::LOCATION, $received[0]['found']);

    $stored = $this->describeFile($this->fieldFile($node, 'field_image'));
    $this->assertSame('jpeg', $stored['format']);
    // Turned upright (2000x3000), then fitted into 2560x2560.
    $this->assertSame([1707, 2560], [$stored['width'], $stored['height']]);
    $this->assertNotContains(MetadataReport::LOCATION, $stored['found']);
    $this->assertNotContains(MetadataReport::EXIF, $stored['found']);
    $this->assertNotContains(MetadataReport::XMP, $stored['found']);
    $this->assertSame(1, $stored['orientation']);
    // Upright, the stored bottom-left quadrant (blue) is at the top left.
    [$r, , $b] = $this->pixel($stored['bytes'], 40, 40);
    $this->assertGreaterThan($r + 80, $b);
  }

  /**
   * File fields keep their bytes; a disabled image field keeps them too.
   */
  public function testUnprocessedFields(): void {
    $original = TestImages::phoneJpeg(400, 300, 6);
    $node = $this->saveArticle('field_attachment', $this->fixture($original, 'original.jpg'));
    $this->assertSame(sha1($original), sha1($this->describeFile($this->fieldFile($node, 'field_attachment'))['bytes']));

    $this->articleField('field_image')->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_DISABLED)->save();
    $this->drupalGet('node/add/article');
    $this->assertFalse($this->assertSession()->elementExists('css', 'input[name="files[field_image_0]"]')->hasAttribute('data-client-side-media'));
    $this->assertSession()->elementTextNotContains('css', '[data-drupal-selector="edit-field-image-wrapper"]', 'Location and camera data are removed from JPEG, PNG and WebP photos.');
    // The gallery still follows the site default.
    $this->assertSession()->elementTextContains('css', '[data-drupal-selector="edit-field-gallery-wrapper"]', 'Location and camera data are removed from JPEG, PNG and WebP photos.');
    $node->delete();
    $node = $this->saveArticle('field_image', $this->fixture($original, 'kept.jpg'));
    $this->assertSame(sha1($original), sha1($this->describeFile($this->fieldFile($node, 'field_image'))['bytes']));
  }

  /**
   * A field with its own settings and metadata kept is only resized.
   */
  public function testCustomFieldSettings(): void {
    $field = $this->articleField('field_image');
    $field->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_CUSTOM);
    $field->setThirdPartySetting('client_side_media', 'settings', [
      'max_width' => 500,
      'max_height' => 0,
      'format' => 'original',
      'quality' => 82,
      'strip_metadata' => FALSE,
      'convert_heic' => TRUE,
    ]);
    $field->save();
    $this->drupalGet('node/add/article');
    $this->assertSession()->elementTextContains('css', '[data-drupal-selector="edit-field-image-wrapper"]', 'Images wider than 500 pixels are scaled down.');
    $this->assertSession()->responseNotContains('500x');
    $this->assertSession()->elementTextNotContains('css', '[data-drupal-selector="edit-field-image-wrapper"]', 'Location and camera data are removed from JPEG, PNG and WebP photos.');

    $node = $this->saveArticle('field_image', $this->fixture(TestImages::phoneJpeg(800, 400), 'wide.jpg'));
    $stored = $this->describeFile($this->fieldFile($node, 'field_image'));
    $this->assertSame([500, 250], [$stored['width'], $stored['height']]);
    // Kept metadata survives the server's resize.
    $this->assertContains(MetadataReport::LOCATION, $stored['found']);

    // An image within the one-sided limit is stored byte for byte, with no
    // message that it was resized.
    $node->delete();
    $fits = (string) (new MetadataStripper())->strip(TestImages::jpeg(300, 200));
    $node = $this->saveArticle('field_image', $this->fixture($fits, 'fits.jpg'));
    $this->assertSession()->pageTextNotContains('resized');
    $this->assertSame(sha1($fits), sha1($this->describeFile($this->fieldFile($node, 'field_image'))['bytes']));
  }

}
