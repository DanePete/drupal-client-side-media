<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\FunctionalJavascript;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests processing under core's themes and in a right-to-left language.
 *
 * The status line is placed by the upload element's own AJAX wrapper, not by
 * theme markup, so it must land in the same place whatever the theme.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class ThemeAndLocaleTest extends ClientSideMediaTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'image', 'file', 'language', 'client_side_media', 'client_side_media_test'];

  /**
   * Uploads a sideways phone photo and checks what arrived and what was said.
   */
  private function uploadAndCheck(string $input, int $expected_uploads = 1): void {
    $this->choose($input, [$this->fixture(TestImages::phoneJpeg(3000, 2000, 6), 'theme.jpg')]);
    $upload = $this->waitForReceived($expected_uploads)[$expected_uploads - 1];
    $this->assertSame(['jpeg', 1707, 2560], $this->facts($upload, ['format', 'width', 'height']));
    $this->assertSame([], $upload['found']);
    $this->assertStringContainsString('theme.jpg: resized from 2000 × 3000 to 1707 × 2560 pixels', $this->statusLines()[0]);
    $this->assertSession()->elementNotExists('css', '[aria-busy="true"]');
  }

  /**
   * Olivero, as a site's front-end theme for its node forms.
   *
   * Drupal 12 core does not ship Olivero (it moved to contrib), so there
   * this runs only where the contrib theme is installed; the Stark-themed
   * tests cover the same uploads.
   */
  public function testOlivero(): void {
    if (!array_key_exists('olivero', $this->container->get('extension.list.theme')->getList())) {
      $this->markTestSkipped(sprintf('The olivero theme is not in this codebase (Drupal %s); Drupal 12 core does not ship it.', \Drupal::VERSION));
    }
    $this->container->get('theme_installer')->install(['olivero']);
    $this->config('system.theme')->set('default', 'olivero')->save();
    $this->config('node.settings')->set('use_admin_theme', FALSE)->save();
    $this->drupalGet('node/add/article');
    $this->assertSession()->elementExists('css', 'body.path-node');
    $this->assertStringContainsString('olivero', $this->stylesheets());
    $this->uploadAndCheck('files[field_image_0]');
  }

  /**
   * Every admin theme core ships here, each on a multiple-value field.
   *
   * Which ones exist depends on the core: Claro alone on 11.3, Claro and
   * Default Admin on 11.4, and Default Admin alone on 12, where Claro moved
   * to contrib. Rather than name them, this takes every theme core ships
   * that a site can choose, other than Stark and Olivero (the front-end
   * themes), so a renamed or new admin theme is tested too. At least one
   * must be found: a core with none would leave the admin form untested.
   */
  public function testAdminThemes(): void {
    $list = $this->container->get('extension.list.theme');
    $front_end = ['stark', 'olivero'];
    $themes = [];
    foreach ($list->getAllAvailableInfo() as $name => $info) {
      if (str_starts_with($list->getPath($name), 'core/themes/') && empty($info['hidden']) && !in_array($name, $front_end, TRUE)) {
        $themes[] = $name;
      }
    }
    $this->assertNotEmpty($themes, sprintf('Drupal %s core ships no admin theme here; the themes in this codebase are: %s.', \Drupal::VERSION, implode(', ', array_keys($list->getAllAvailableInfo()))));

    $this->config('node.settings')->set('use_admin_theme', TRUE)->save();
    $this->grantCurrentUser(['view the administration theme']);
    foreach ($themes as $index => $theme) {
      $this->container->get('theme_installer')->install([$theme]);
      $this->config('system.theme')->set('admin', $theme)->save();
      $this->drupalGet('node/add/article');
      $this->assertStringContainsString($theme, $this->stylesheets(), "The node form uses $theme.");
      $this->uploadAndCheck('files[field_gallery_0][]', $index + 1);
      // The summary survives the AJAX replacement and sits outside the field.
      $this->assertJsCondition('document.querySelector(".client-side-media-status").nextElementSibling.id.endsWith("ajax-wrapper")', 10000, "The status summary sits outside the field under $theme.");
    }
  }

  /**
   * The stylesheets the page loaded, by URL.
   */
  private function stylesheets(): string {
    return (string) $this->getSession()->evaluateScript('Array.from(document.styleSheets).map((s) => s.href || "").join(" ")');
  }

  /**
   * A right-to-left site language.
   */
  public function testRightToLeft(): void {
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    $this->drupalGet('node/add/article');
    $this->assertSession()->elementAttributeContains('css', 'html', 'dir', 'rtl');
    $this->assertSession()->elementAttributeContains('css', 'html', 'lang', 'ar');
    $photo = TestImages::phoneJpeg(3000, 2000, 6);
    $this->choose('files[field_image_0]', [$this->fixture($photo, 'rtl.jpg')]);
    $upload = $this->waitForReceived()[0];
    $this->assertSame([1707, 2560], $this->facts($upload, ['width', 'height']));
    $line = $this->statusLines()[0];
    $this->assertStringContainsString('rtl.jpg', $line);
    // Sizes are formatted for the page language, as the browser formats it.
    $localized = $this->getSession()->evaluateScript(sprintf('(%d / 1024).toLocaleString("ar", { maximumFractionDigits: 1 })', strlen($photo)));
    $this->assertStringContainsString((string) $localized, $line);
    // The list indents on the right: the stylesheet uses logical properties.
    $padding = $this->getSession()->evaluateScript('(() => { const s = getComputedStyle(document.querySelector(".client-side-media-status__results")); return [parseFloat(s.paddingRight), parseFloat(s.paddingLeft)]; })()');
    $this->assertGreaterThan(0, $padding[0]);
    $this->assertSame(0, (int) $padding[1]);
  }

}
