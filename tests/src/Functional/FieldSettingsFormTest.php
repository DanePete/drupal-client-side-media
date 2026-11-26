<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Functional;

use Drupal\client_side_media\SettingsResolver;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the per-field section of the field settings form.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class FieldSettingsFormTest extends BrowserTestBase {

  use ClientSideMediaTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'image', 'file', 'field_ui', 'client_side_media', 'client_side_media_test'];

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
    $this->drupalLogin($this->drupalCreateUser(['administer node fields', 'administer content types']));
  }

  /**
   * Custom settings are stored as third-party settings, typed.
   */
  public function testCustomSettings(): void {
    $field = $this->articleField('field_image');
    $field->setThirdPartySetting('client_side_media_test', 'marker', 'belongs to another module')->save();

    $this->drupalGet('admin/structure/types/manage/article/fields/node.article.field_image');
    $this->assertSession()->pageTextContains('Client-side image processing');
    $this->assertSession()->pageTextContains('Use the site default: up to 2560 × 2560 pixels, original format, quality 82, metadata removed');
    $this->assertSession()->checkboxChecked('edit-third-party-settings-client-side-media-mode-default');

    $this->submitForm([
      'third_party_settings[client_side_media][mode]' => 'custom',
      'third_party_settings[client_side_media][settings][dimensions][max_width]' => '1600',
      'third_party_settings[client_side_media][settings][dimensions][max_height]' => '1200',
      'third_party_settings[client_side_media][settings][format]' => 'webp',
      'third_party_settings[client_side_media][settings][quality]' => '70',
      'third_party_settings[client_side_media][settings][strip_metadata]' => FALSE,
    ], 'Save settings');
    $this->assertSession()->statusMessageContains('Saved Image configuration.');

    $field = $this->articleField('field_image');
    $this->assertSame(SettingsResolver::MODE_CUSTOM, $field->getThirdPartySetting('client_side_media', 'mode'));
    $this->assertSame([
      'max_width' => 1600,
      'max_height' => 1200,
      'format' => 'webp',
      'quality' => 70,
      'strip_metadata' => FALSE,
      'convert_heic' => TRUE,
    ], $field->getThirdPartySetting('client_side_media', 'settings'));
    $this->assertSame('belongs to another module', $field->getThirdPartySetting('client_side_media_test', 'marker'));
    $this->assertContains('client_side_media', $field->getDependencies()['module']);

    // Back to the default: nothing of this module is left on the field.
    $this->drupalGet('admin/structure/types/manage/article/fields/node.article.field_image');
    $this->assertSession()->checkboxChecked('edit-third-party-settings-client-side-media-mode-custom');
    $this->submitForm(['third_party_settings[client_side_media][mode]' => 'default'], 'Save settings');
    $field = $this->articleField('field_image');
    $this->assertSame([], $field->getThirdPartySettings('client_side_media'));
    $this->assertNotContains('client_side_media', $field->getDependencies()['module'] ?? []);
    $this->assertSame('belongs to another module', $field->getThirdPartySetting('client_side_media_test', 'marker'));

    $this->drupalGet('admin/structure/types/manage/article/fields/node.article.field_image');
    $this->submitForm(['third_party_settings[client_side_media][mode]' => 'disabled'], 'Save settings');
    $this->assertSame(SettingsResolver::MODE_DISABLED, $this->articleField('field_image')->getThirdPartySetting('client_side_media', 'mode'));
    $this->assertNull($this->articleField('field_image')->getThirdPartySetting('client_side_media', 'settings'));
  }

  /**
   * A format the field does not accept is refused with a way out.
   */
  public function testFormatMustBeAllowed(): void {
    $this->drupalGet('admin/structure/types/manage/article/fields/node.article.field_gallery');
    $this->submitForm([
      'third_party_settings[client_side_media][mode]' => 'custom',
      'third_party_settings[client_side_media][settings][format]' => 'avif',
    ], 'Save settings');
    $this->assertSession()->statusMessageContains('AVIF files are not allowed on this field. Add avif to the allowed file extensions, or choose another format.', 'error');
    $this->assertSame([], $this->articleField('field_gallery')->getThirdPartySettings('client_side_media'));

    // Allowing the extension in the same submission is enough.
    $this->submitForm([
      'settings[file_extensions]' => 'png jpg jpeg avif',
      'third_party_settings[client_side_media][mode]' => 'custom',
      'third_party_settings[client_side_media][settings][format]' => 'avif',
    ], 'Save settings');
    $this->assertSession()->statusMessageNotExists('error');
    $this->assertSame('avif', $this->articleField('field_gallery')->getThirdPartySetting('client_side_media', 'settings')['format']);
  }

  /**
   * File fields say they are off by default; other field types get nothing.
   */
  public function testFileFieldSummary(): void {
    $this->drupalGet('admin/structure/types/manage/article/fields/node.article.field_attachment');
    $this->assertSession()->pageTextContains('Use the site default: off, because file fields are only processed when set up here');
    $this->drupalGet('admin/structure/types/manage/article/fields/node.article.body');
    $this->assertSession()->pageTextNotContains('Client-side image processing');
  }

}
