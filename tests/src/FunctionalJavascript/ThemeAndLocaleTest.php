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
   * Skips a test of a theme this codebase does not have.
   *
   * Drupal 12 core ships neither Olivero nor Claro (both moved to contrib),
   * so on 12 these run only where the contrib theme is installed. The same
   * uploads are covered there by testDefaultAdmin() and the Stark-themed
   * tests.
   */
  private function requireTheme(string $theme): void {
    if (!array_key_exists($theme, $this->container->get('extension.list.theme')->getList())) {
      $this->markTestSkipped("The $theme theme is not in this codebase (Drupal 12 core does not ship it).");
    }
  }

  /**
   * Olivero, as a site's front-end theme for its node forms.
   */
  public function testOlivero(): void {
    $this->requireTheme('olivero');
    $this->container->get('theme_installer')->install(['olivero']);
    $this->config('system.theme')->set('default', 'olivero')->save();
    $this->config('node.settings')->set('use_admin_theme', FALSE)->save();
    $this->drupalGet('node/add/article');
    $this->assertSession()->elementExists('css', 'body.path-node');
    $this->assertStringContainsString('olivero', (string) $this->getSession()->evaluateScript('Array.from(document.styleSheets).map((s) => s.href || "").join(" ")'));
    $this->uploadAndCheck('files[field_image_0]');
  }

  /**
   * Claro, as the admin theme, with a multiple-value field.
   */
  public function testClaro(): void {
    $this->requireTheme('claro');
    $this->container->get('theme_installer')->install(['claro']);
    $this->config('system.theme')->set('admin', 'claro')->save();
    $this->config('node.settings')->set('use_admin_theme', TRUE)->save();
    $this->grantCurrentUser(['view the administration theme']);
    $this->drupalGet('node/add/article');
    $this->assertStringContainsString('claro', (string) $this->getSession()->evaluateScript('Array.from(document.styleSheets).map((s) => s.href || "").join(" ")'));
    $this->uploadAndCheck('files[field_gallery_0][]');
    // The summary survives the AJAX replacement and sits outside the field.
    $this->assertJsCondition('document.querySelector(".client-side-media-status").nextElementSibling.id.endsWith("ajax-wrapper")');
  }

  /**
   * Core's default admin theme, on the same multiple-value field.
   */
  public function testDefaultAdmin(): void {
    $this->container->get('theme_installer')->install(['default_admin']);
    $this->config('system.theme')->set('admin', 'default_admin')->save();
    $this->config('node.settings')->set('use_admin_theme', TRUE)->save();
    $this->grantCurrentUser(['view the administration theme']);
    $this->drupalGet('node/add/article');
    $this->assertStringContainsString('default_admin', (string) $this->getSession()->evaluateScript('Array.from(document.styleSheets).map((s) => s.href || "").join(" ")'));
    $this->uploadAndCheck('files[field_gallery_0][]');
    $this->assertJsCondition('document.querySelector(".client-side-media-status").nextElementSibling.id.endsWith("ajax-wrapper")');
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
