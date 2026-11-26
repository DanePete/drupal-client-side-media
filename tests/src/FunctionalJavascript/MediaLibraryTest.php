<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\FunctionalJavascript;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\client_side_media\TestImages;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests uploads through Media Library's own upload form.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class MediaLibraryTest extends ClientSideMediaTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'image',
    'file',
    'media',
    'media_library',
    'client_side_media',
    'client_side_media_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createMediaType('image', ['id' => 'photo', 'label' => 'Photo']);
    FieldStorageConfig::create([
      'field_name' => 'field_media',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'media'],
      'cardinality' => 1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_media',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Media',
      'settings' => ['handler' => 'default:media', 'handler_settings' => ['target_bundles' => ['photo' => 'photo']]],
    ])->save();
    $display = EntityFormDisplay::load('node.article.default');
    $this->assertInstanceOf(EntityFormDisplay::class, $display);
    $display->setComponent('field_media', ['type' => 'media_library_widget'])->save();
    $this->drupalLogin($this->drupalCreateUser([
      'create article content',
      'create photo media',
      'view media',
      'access media overview',
    ]));
  }

  /**
   * A photo uploaded in the Media Library dialog is processed first.
   */
  public function testMediaLibraryUpload(): void {
    $this->drupalGet('node/add/article');
    $this->getSession()->getPage()->pressButton('Add media');
    $this->assertSession()->waitForElement('css', '.media-library-widget-modal input[type="file"]');
    $input = $this->assertSession()->elementExists('css', '.media-library-widget-modal input[type="file"]');
    $this->assertTrue($input->hasAttribute('data-client-side-media'));
    // The dialog's upload help includes this module's lines.
    $this->assertSession()->elementTextContains('css', '.media-library-widget-modal', 'Location and camera data are removed from JPEG, PNG and WebP photos.');

    $this->choose((string) $input->getAttribute('name'), [$this->fixture(TestImages::phoneJpeg(3000, 2000), 'library.jpg')]);
    $upload = $this->waitForReceived()[0];
    $this->assertSame(['jpeg', 2560, 1707], [$upload['format'], $upload['width'], $upload['height']]);
    $this->assertSame([], $upload['found']);
    $this->assertSession()->waitForElement('css', '.media-library-add-form__added-media');
    // Media Library names the new item after the uploaded file.
    $this->assertSession()->fieldValueEquals('media[0][fields][name][0][value]', 'library.jpg');
    // The status line outlives the dialog's form being rebuilt by AJAX.
    $this->assertStringContainsString('library.jpg: resized from 3000 × 2000 to 2560 × 1707 pixels', $this->statusLines()[0]);
  }

}
