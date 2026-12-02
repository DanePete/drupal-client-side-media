<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\DrupalSelenium2Driver;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use Drupal\user\Entity\Role;

/**
 * Base class for the browser tests: an article form and upload helpers.
 */
abstract class ClientSideMediaTestBase extends WebDriverTestBase {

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
   * Gives the signed-in user more permissions, without signing in again.
   *
   * Signing out and in again goes through a confirmation form whose submit
   * WebDriver does not wait for; on a busy machine the next page can load
   * while the old session is still signed in, and the login form is missing.
   *
   * @param list<string> $permissions
   *   The permissions to add.
   */
  protected function grantCurrentUser(array $permissions): void {
    $this->assertNotFalse($this->loggedInUser);
    $roles = $this->loggedInUser->getRoles(TRUE);
    $this->assertCount(1, $roles);
    $role = Role::load(reset($roles));
    $this->assertInstanceOf(Role::class, $role);
    $this->grantPermissions($role, $permissions);
  }

  /**
   * Makes the pages that follow simulate a browser, before any script runs.
   *
   * What the test's browser offers depends on where the test runs: a test
   * site on http://localhost (drupal.org's CI) is a secure context and gets
   * WebCodecs, one on another HTTP host does not, and HEVC decoders depend
   * on the machine. A test of one of those cases sets it up here instead.
   *
   * @param string $browser
   *   A library of client_side_media_test: 'plain_http' (not a secure
   *   context, no WebCodecs) or 'mac_without_hevc' (a secure context on
   *   macOS whose WebCodecs decoders turn HEVC and HEIC down).
   */
  protected function simulateBrowser(string $browser): void {
    $this->container->get('state')->set('client_side_media_test.browser', $browser);
  }

  /**
   * Chooses files in an upload field, as a person would.
   *
   * @param string $name
   *   The input name, such as 'files[field_image_0]'.
   * @param list<string> $paths
   *   Local paths; several only for a multiple-upload field.
   */
  protected function choose(string $name, array $paths): void {
    $input = $this->assertSession()->elementExists('css', 'input[name="' . $name . '"]');
    $driver = $this->getSession()->getDriver();
    assert($driver instanceof DrupalSelenium2Driver);
    $remote = array_map([$driver, 'uploadFileAndGetRemoteFilePath'], $paths);
    $input->setValue(implode("\n", $remote));
  }

  /**
   * Waits for the upload to finish and returns the received uploads.
   *
   * @param int $count
   *   How many uploads to wait for.
   *
   * @return list<array<string, mixed>>
   *   What the server received.
   */
  protected function waitForReceived(int $count = 1): array {
    // Generous, for busy CI machines; the loop ends as soon as uploads arrive.
    $deadline = microtime(TRUE) + 60;
    do {
      $received = $this->received();
      if (count($received) >= $count) {
        // Let the upload's AJAX response settle before the test moves on.
        $this->assertSession()->assertWaitOnAjaxRequest();
        return $received;
      }
      usleep(100000);
    } while (microtime(TRUE) < $deadline);
    $this->fail(sprintf('Expected %d uploads, the server received %d.', $count, count($received)));
  }

  /**
   * Waits for and returns the status lines shown beside an upload field.
   *
   * @return list<string>
   *   The result lines.
   */
  protected function statusLines(int $count = 1): array {
    $this->assertJsCondition(sprintf('document.querySelectorAll(".client-side-media-status__results li").length >= %d', $count), 30000);
    $lines = [];
    foreach ($this->getSession()->getPage()->findAll('css', '.client-side-media-status__results li') as $item) {
      $lines[] = $item->getText();
    }
    return $lines;
  }

  /**
   * Picks values from a received-upload record, in order.
   *
   * @param array<string, mixed> $record
   *   One entry from received().
   * @param list<string> $keys
   *   The keys to pick.
   *
   * @return list<mixed>
   *   The values.
   */
  protected function facts(array $record, array $keys): array {
    return array_map(static fn(string $key): mixed => $record[$key] ?? NULL, $keys);
  }

  /**
   * Writes figures the reports quote, for regenerating them.
   *
   * @param string $name
   *   A short name: the file is client_side_media-NAME.json in the system
   *   temporary directory, which outlives the test run's own output.
   * @param array<string, mixed> $figures
   *   The figures.
   */
  protected function recordFigures(string $name, array $figures): void {
    file_put_contents(sys_get_temp_dir() . '/client_side_media-' . $name . '.json', json_encode($figures, JSON_PRETTY_PRINT));
  }

  /**
   * Runs an async expression in the page and returns its JSON result.
   *
   * @param string $expression
   *   JavaScript that evaluates to a promise or a value; it can use `csm`
   *   for Drupal.clientSideMedia and `bytes(base64)` to make a Uint8Array.
   * @param int $timeout
   *   How long to wait, in milliseconds.
   *
   * @return mixed
   *   The decoded result.
   */
  protected function runInPage(string $expression, int $timeout = 30000): mixed {
    $script = <<<JS
      window.__csmResult = undefined;
      (async () => {
        const csm = Drupal.clientSideMedia;
        const bytes = (b64) => Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
        const base64 = (u8) => { let s = ''; for (let i = 0; i < u8.length; i++) { s += String.fromCharCode(u8[i]); } return btoa(s); };
        try {
          window.__csmResult = JSON.stringify({ ok: await ($expression) });
        } catch (e) {
          window.__csmResult = JSON.stringify({ error: String(e && e.stack || e) });
        }
      })();
      JS;
    $this->getSession()->executeScript($script);
    $this->assertJsCondition('window.__csmResult !== undefined', $timeout);
    $result = json_decode((string) $this->getSession()->evaluateScript('window.__csmResult'), TRUE);
    $this->assertArrayNotHasKey('error', $result, (string) ($result['error'] ?? ''));
    return $result['ok'];
  }

}
