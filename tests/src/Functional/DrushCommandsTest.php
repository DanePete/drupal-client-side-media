<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Functional;

use Drupal\client_side_media\SettingsResolver;
use Drupal\file\Entity\File;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\client_side_media\TestImages;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands against a real site.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends BrowserTestBase {

  use ClientSideMediaTestTrait;
  use DrushTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'image', 'file', 'client_side_media'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The fields command lists each field and its effective settings.
   */
  public function testFields(): void {
    $this->createArticleWithFields();
    $this->articleField('field_gallery')->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_DISABLED)->save();
    $this->runDrush('client-side-media:fields', ['format' => 'json']);
    $rows = $this->jsonFrom($this->getOutput());
    $this->assertSame([
      'field' => 'node.article.field_image',
      'type' => 'image',
      'mode' => 'default',
      'processed' => 'yes',
      'max' => 'up to 2560 × 2560 pixels',
      'format' => 'original',
      'quality' => '82',
      'strip' => 'yes',
    ], $rows['node.article.field_image']);
    $gallery = $rows['node.article.field_gallery'];
    $this->assertSame(['disabled', 'no'], [$gallery['mode'], $gallery['processed']]);
    $this->assertSame('no', $rows['node.article.field_attachment']['processed']);
  }

  /**
   * The audit is a dry run unless asked otherwise, and asks before writing.
   */
  public function testAudit(): void {
    // Every core gives a functional test site private files; the default
    // backup directory relies on them, so say so if that ever changes.
    $this->assertTrue($this->container->get('stream_wrapper_manager')->isValidScheme('private'), 'The test site has private files.');
    $phone = TestImages::phoneJpeg(40, 30);
    $this->storeArticlePhotos($phone);
    $unchanged = static fn(string $name): bool => sha1_file('public://' . $name) === sha1($phone);

    $this->runDrush('client-side-media:audit', ['format' => 'json']);
    $counts = $this->jsonFrom($this->getOutput());
    $this->assertSame(2, $counts['location']['count']);
    $this->assertSame(1, $counts['cleaned']['count']);
    $this->assertSame(1, $counts['unused']['count']);

    // --strip alone is a dry run.
    $this->runDrush('csm-audit', ['strip' => NULL, 'list' => NULL, 'format' => 'json']);
    $this->assertConsoleContains('Dry run: nothing was changed.', $this->getErrorOutput());
    $rows = array_column($this->jsonFrom($this->getOutput()), 'action', 'uri');
    $this->assertSame(['public://trip.jpg' => 'would be cleaned', 'public://orphan.jpg' => 'not used'], $rows);
    $this->assertTrue($unchanged('trip.jpg'));

    // Writing needs a confirmation; without one nothing happens.
    $this->runDrush('csm-audit', ['strip' => NULL, 'no-dry-run' => NULL, 'format' => 'json']);
    $this->assertTrue($unchanged('trip.jpg'));

    $this->runDrush('csm-audit', [
      'strip' => NULL,
      'no-dry-run' => NULL,
      'yes' => NULL,
      'list' => NULL,
      'format' => 'json',
    ]);
    $output = $this->getOutput();
    $this->assertConsoleContains('Remove metadata from 1 stored images in place? The originals are copied to private://client_side_media/backups/', $output);
    $rows = $this->jsonFrom($output);
    $this->assertSame('cleaned', $rows[0]['action'], $output);
    $this->assertFalse($unchanged('trip.jpg'));
    $this->assertTrue($unchanged('orphan.jpg'), 'An unused file is left alone.');
    // The editor is told the backups still hold what was removed.
    $this->assertConsoleContains('with their metadata, GPS included. Delete them once you have checked the cleaned files.', $this->getErrorOutput());
    // The original is kept, beside a manifest.
    $this->assertSame(sha1($phone), sha1_file($rows[0]['backup']));
    $this->assertFileExists(dirname($rows[0]['backup']) . '/manifest.csv');

    $this->runDrush('csm-audit', ['format' => 'json']);
    $this->assertSame(1, $this->jsonFrom($this->getOutput())['location']['count']);

    // Public files would publish the very originals being cleaned.
    $this->runDrush('csm-audit', [
      'strip' => NULL,
      'no-dry-run' => NULL,
      'yes' => NULL,
      'backup-dir' => 'public://backups',
      'ignore-field-settings' => NULL,
    ], 1);
    $this->assertConsoleContains('Backups keep the original metadata, GPS included, so they cannot go in public://. Use private:// or a directory outside the web root.', $this->getErrorOutput());
    $this->assertTrue($unchanged('orphan.jpg'));
  }

  /**
   * Without private files, the default refuses and says what to do instead.
   *
   * What it advises works: a directory on the server outside the web root.
   */
  public function testAuditWithoutPrivateFiles(): void {
    $phone = TestImages::phoneJpeg(40, 30);
    $this->storeArticlePhotos($phone);
    // The site Drush boots reads settings.php afresh; the cache rebuild drops
    // the container compiled while private files were set up.
    $this->writeSettings([
      'settings' => [
        'file_private_path' => (object) ['value' => '', 'required' => TRUE],
      ],
    ]);
    $this->runDrush('cache:rebuild');

    $this->runDrush('csm-audit', ['strip' => NULL, 'no-dry-run' => NULL, 'yes' => NULL], 1);
    $this->assertConsoleContains('Private files are not set up, so there is no safe default place for the originals. Give --backup-dir with a directory outside the web root, set file_private_path in settings.php, or give --no-backup to discard the originals.', $this->getErrorOutput());
    $this->assertSame(sha1($phone), sha1_file('public://trip.jpg'));

    $directory = sys_get_temp_dir() . '/client_side_media-backups-' . $this->randomMachineName();
    try {
      $this->runDrush('csm-audit', [
        'strip' => NULL,
        'no-dry-run' => NULL,
        'yes' => NULL,
        'backup-dir' => $directory,
        'list' => NULL,
        'format' => 'json',
      ]);
      $output = $this->getOutput();
      $rows = $this->jsonFrom($output);
      $this->assertSame(['public://trip.jpg' => 'cleaned', 'public://orphan.jpg' => 'not used'], array_column($rows, 'action', 'uri'), $output);
      $this->assertNotSame(sha1($phone), sha1_file('public://trip.jpg'));
      $this->assertStringStartsWith($directory . '/', $rows[0]['backup']);
      $this->assertSame(sha1($phone), sha1_file($rows[0]['backup']));
      $this->assertFileExists($directory . '/manifest.csv');
    }
    finally {
      // Outside the test site, so nothing else removes it.
      array_map('unlink', glob($directory . '/*') ?: []);
      if (is_dir($directory)) {
        rmdir($directory);
      }
    }
  }

  /**
   * Stores one phone photo twice: trip.jpg on an article, orphan.jpg unused.
   *
   * @param string $bytes
   *   The photo.
   */
  private function storeArticlePhotos(string $bytes): void {
    $this->createArticleWithFields();
    $files = [];
    foreach (['trip.jpg', 'orphan.jpg'] as $name) {
      $uri = 'public://' . $name;
      file_put_contents($uri, $bytes);
      $file = File::create(['uri' => $uri, 'filename' => $name, 'filemime' => 'image/jpeg', 'status' => 1]);
      $file->save();
      $files[$name] = $file;
    }
    $this->drupalCreateNode(['type' => 'article', 'field_image' => ['target_id' => $files['trip.jpg']->id()]]);
  }

  /**
   * Runs a Drush command in a terminal of known width, without colors.
   *
   * The console wraps what it prints at the terminal's width (Symfony
   * Console breaks an error message at that width, even inside a word) and
   * colors it when the terminal says it can. Both differ between CI
   * runners and a developer's shell, so the command never inherits them.
   *
   * @param string $command
   *   The command.
   * @param array<string, mixed> $options
   *   Its options.
   * @param int $expected_return
   *   The exit code it must end with.
   */
  private function runDrush(string $command, array $options = [], int $expected_return = 0): void {
    $this->drush($command, [], $options, NULL, NULL, $expected_return, NULL, ['COLUMNS' => '200', 'NO_COLOR' => '1']);
  }

  /**
   * Decodes the JSON a command printed, after anything else it printed.
   *
   * A confirmation question can come first, and color codes, should a
   * terminal add them, contain "[" too, so the JSON starts at the first line
   * that begins with "[" or "{" once those codes are taken out.
   *
   * @param string $output
   *   What the command printed.
   *
   * @return array<mixed>
   *   The decoded JSON.
   */
  private function jsonFrom(string $output): array {
    $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
    $start = preg_match('/^[\[{]/m', $plain, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : 0;
    $decoded = json_decode(substr($plain, $start), TRUE);
    $this->assertIsArray($decoded, 'JSON in the output: ' . json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $decoded;
  }

  /**
   * Asserts console output contains a sentence, however it was wrapped.
   *
   * The comparison ignores whitespace, color codes and the "//" that
   * starts each line of a comment block, so a line break anywhere, even
   * inside a word, cannot fail it. The message carries the output as it was
   * printed, escapes included.
   *
   * @param string $expected
   *   The sentence.
   * @param string $output
   *   What the command printed.
   */
  private function assertConsoleContains(string $expected, string $output): void {
    $squeeze = static fn(string $text): string => (string) preg_replace(['/\e\[[0-9;]*m/', '#^[ \t]*// #m', '/\s+/'], '', $text);
    $this->assertStringContainsString($squeeze($expected), $squeeze($output), sprintf('Expected "%s" in the output: %s', $expected, json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
  }

}
