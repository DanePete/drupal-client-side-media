<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings page, its access, the status report and the help page.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class SettingsFormTest extends BrowserTestBase {

  use ClientSideMediaTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'image', 'file', 'field_ui', 'help', 'client_side_media'];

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
  }

  /**
   * Only users with the permission reach the page.
   */
  public function testAccess(): void {
    $this->drupalGet('admin/config/media/client-side-media');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet('admin/config/media/client-side-media');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['administer client side media']));
    $this->drupalGet('admin/config/media/client-side-media');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Default settings');
  }

  /**
   * Saving stores typed values; invalid values are refused.
   */
  public function testSave(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer client side media', 'administer node fields']));
    $this->drupalGet('admin/config/media/client-side-media');
    $this->assertSession()->checkboxChecked('image_fields');
    $this->assertSession()->fieldValueEquals('defaults[dimensions][max_width]', '2560');
    // The overview lists each field and what happens to it.
    $this->assertSession()->elementTextContains('css', 'table', 'Image (node: article)');
    $this->assertSession()->elementTextContains('css', 'table', 'up to 2560 × 2560 pixels, original format, quality 82, metadata removed');
    $this->assertSession()->elementTextContains('css', 'table', 'Not processed');
    $this->assertSession()->linkByHrefExists('/admin/structure/types/manage/article/fields/node.article.field_image');

    $this->submitForm([
      'defaults[dimensions][max_width]' => '1920',
      'defaults[dimensions][max_height]' => '0',
      'defaults[format]' => 'webp',
      'defaults[quality]' => '75',
      'defaults[strip_metadata]' => FALSE,
      'image_fields' => TRUE,
    ], 'Save configuration');
    $this->assertSession()->statusMessageContains('The configuration options have been saved.');
    $config = $this->config('client_side_media.settings');
    $this->assertSame(1920, $config->get('defaults.max_width'));
    $this->assertSame(0, $config->get('defaults.max_height'));
    $this->assertSame('webp', $config->get('defaults.format'));
    $this->assertSame(75, $config->get('defaults.quality'));
    $this->assertFalse($config->get('defaults.strip_metadata'));
    $this->assertSession()->elementTextContains('css', 'table', 'up to 1920 pixels wide, WebP, quality 75');

    $this->submitForm(['defaults[quality]' => '0'], 'Save configuration');
    $this->assertSession()->statusMessageContains('Quality must be higher than or equal to 1.', 'error');
    $this->assertSame(75, $this->config('client_side_media.settings')->get('defaults.quality'));
  }

  /**
   * The status report and the help page describe the module.
   */
  public function testStatusAndHelp(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer site configuration',
      'access help pages',
      'access administration pages',
    ]));
    $this->drupalGet('admin/reports/status');
    // Mink's text assertions ignore case; the name's capitals are the point.
    $this->assertStringContainsString('Client-Side Media', $this->getSession()->getPage()->getText());
    $this->assertSession()->pageTextContains('up to 2560 × 2560 pixels');
    // Tests run over HTTP, so the codec warning shows. It says what really
    // happens: AVIF falls back, and only Safari's own decoder converts HEIC.
    $this->assertSession()->pageTextContains('Browsers offer their video codecs only on HTTPS, so on HTTP images set to AVIF are saved as WebP or JPEG instead, and HEIC photos are converted only by Safari, which reads HEIC itself; other browsers refuse them with a message.');

    $this->drupalGet('admin/help/client_side_media');
    $this->assertSession()->statusCodeEquals(200);
    $help = $this->getSession()->getPage()->getText();
    $this->assertStringContainsString('Client-Side Media prepares images in the browser', $help);
    $this->assertStringContainsString('Client-Side Media settings', $help);
    $this->assertSession()->pageTextContains('the server removes the same metadata from JPEG, PNG and WebP files');
    // The server cannot read HEIC, so the help must not promise a fallback.
    $this->assertSession()->pageTextContains('The server cannot read HEIC, so there is no server fallback for it');
  }

  /**
   * The module calls itself Client-Side Media wherever it names itself.
   */
  public function testName(): void {
    $this->assertSame('Client-Side Media', $this->container->get('extension.list.module')->getName('client_side_media'));
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertSame('Administer Client-Side Media', (string) $permissions['administer client side media']['title']);

    $this->drupalLogin($this->drupalCreateUser(['administer client side media', 'access administration pages']));
    // The named link selector matches case-sensitively.
    $this->drupalGet('admin/config/media');
    $this->assertSession()->linkExists('Client-Side Media');
    $this->drupalGet('admin/config/media/client-side-media');
    $this->assertSession()->titleEquals('Client-Side Media | Drupal');
  }

}
