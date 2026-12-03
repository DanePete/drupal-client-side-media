<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\FunctionalJavascript;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\editor\Entity\Editor;
use Drupal\filter\Entity\FilterFormat;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests images uploaded through CKEditor 5's own image button, in a browser.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class CkeditorTest extends ClientSideMediaTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'image',
    'file',
    'filter',
    'editor',
    'ckeditor5',
    'client_side_media',
    'client_side_media_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    FilterFormat::create([
      'format' => 'test_format',
      'name' => 'Test format',
      'filters' => [
        'filter_html' => [
          'status' => TRUE,
          'settings' => ['allowed_html' => '<p> <br> <img src alt data-entity-uuid data-entity-type height width>'],
        ],
      ],
    ])->save();
    Editor::create([
      'editor' => 'ckeditor5',
      'format' => 'test_format',
      'settings' => [
        'toolbar' => ['items' => ['drupalInsertImage']],
        'plugins' => ['ckeditor5_imageResize' => ['allow_resize' => FALSE]],
      ],
      'image_upload' => [
        'status' => TRUE,
        'scheme' => 'public',
        'directory' => 'inline-images',
        'max_size' => '',
        'max_dimensions' => ['width' => 1000, 'height' => NULL],
      ],
    ])->save();
    // The server never decodes here, so a resized, upright file can only
    // have come from the browser.
    $this->config('client_side_media.settings')->set('server_max_megapixels', 0)->save();
    $this->grantCurrentUser(['use text format test_format']);
  }

  /**
   * A photo dropped into the editor is turned upright, fitted and cleaned.
   */
  public function testEditorUploadIsProcessed(): void {
    $this->drupalGet('node/add/article');
    $this->assertNotEmpty($this->assertSession()->waitForElement('css', '.ck-editor__editable'));
    $settings = $this->getSession()->evaluateScript('drupalSettings.editor.formats.test_format.clientSideMedia');
    $this->assertSame(1000, $settings['maxWidth']);
    $this->assertSame(['jpg', 'jpeg', 'png', 'gif'], $settings['extensions']);

    $input = $this->assertSession()->elementExists('css', '.ck-file-dialog-button input[type="file"]');
    $input->attachFile($this->fixture(TestImages::phoneJpeg(3000, 2000, 6), 'pasted.jpg'));
    $this->assertNotEmpty($this->assertSession()->waitForElementVisible('css', '.ck-widget img[src*="inline-images"]', 60000));

    $file = $this->newestFile();
    $this->assertStringStartsWith('public://inline-images/', (string) $file->getFileUri());
    $stored = $this->describeFile($file);
    $this->assertSame('jpeg', $stored['format']);
    // Upright 2000 x 3000, fitted to the editor's 1000 wide.
    $this->assertSame([1000, 1500], [$stored['width'], $stored['height']]);
    $this->assertSame([], $stored['found']);
    $this->assertSame(1, $stored['orientation']);
    [$r, , $b] = $this->pixel($stored['bytes'], 20, 20);
    $this->assertGreaterThan($r + 80, $b, 'The stored bottom-left quadrant, blue, is at the top left.');
    // Drupal.announce() writes to the live region after a short debounce,
    // so the sentence is waited for rather than read at once.
    $this->assertJsCondition("(document.getElementById('drupal-live-announce') || {}).textContent?.includes('pasted.jpg: resized from 2000 × 3000 to 1000 × 1500 pixels')", 10000);
  }

  /**
   * With CKEditor processing off, the editor gets nothing from this module.
   */
  public function testEditorProcessingOff(): void {
    $this->config('client_side_media.settings')->set('editor_images', FALSE)->save();
    $this->drupalGet('node/add/article');
    $this->assertNotEmpty($this->assertSession()->waitForElement('css', '.ck-editor__editable'));
    $this->assertNull($this->getSession()->evaluateScript('drupalSettings.editor.formats.test_format.clientSideMedia || null'));

    $clean = (string) (new MetadataStripper())->strip(TestImages::jpeg(400, 300));
    $input = $this->assertSession()->elementExists('css', '.ck-file-dialog-button input[type="file"]');
    $input->attachFile($this->fixture($clean, 'plain.jpg'));
    $this->assertNotEmpty($this->assertSession()->waitForElementVisible('css', '.ck-widget img[src*="inline-images"]', 60000));
    $this->assertSame([400, 300], array_slice((array) getimagesize((string) $this->newestFile()->getFileUri()), 0, 2));
  }

}
