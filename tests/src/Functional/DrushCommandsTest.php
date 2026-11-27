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
    $this->drush('client-side-media:fields', [], ['format' => 'json']);
    $rows = json_decode($this->getOutput(), TRUE);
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
    $this->createArticleWithFields();
    $phone = TestImages::phoneJpeg(40, 30);
    $files = [];
    foreach (['trip.jpg', 'orphan.jpg'] as $name) {
      $uri = 'public://' . $name;
      file_put_contents($uri, $phone);
      $file = File::create(['uri' => $uri, 'filename' => $name, 'filemime' => 'image/jpeg', 'status' => 1]);
      $file->save();
      $files[$name] = $file;
    }
    $this->drupalCreateNode(['type' => 'article', 'field_image' => ['target_id' => $files['trip.jpg']->id()]]);
    $unchanged = static fn(string $name): bool => sha1_file('public://' . $name) === sha1($phone);

    $this->drush('client-side-media:audit', [], ['format' => 'json']);
    $counts = json_decode($this->getOutput(), TRUE);
    $this->assertSame(2, $counts['location']['count']);
    $this->assertSame(1, $counts['cleaned']['count']);
    $this->assertSame(1, $counts['unused']['count']);

    // --strip alone is a dry run.
    $this->drush('csm-audit', [], ['strip' => NULL, 'list' => NULL, 'format' => 'json']);
    $this->assertStringContainsString('Dry run: nothing was changed.', $this->getErrorOutput());
    $rows = array_column(json_decode($this->getOutput(), TRUE), 'action', 'uri');
    $this->assertSame(['public://trip.jpg' => 'would be cleaned', 'public://orphan.jpg' => 'not used'], $rows);
    $this->assertTrue($unchanged('trip.jpg'));

    // Writing needs a confirmation; without one nothing happens.
    $this->drush('csm-audit', [], ['strip' => NULL, 'no-dry-run' => NULL, 'format' => 'json']);
    $this->assertTrue($unchanged('trip.jpg'));

    $this->drush('csm-audit', [], [
      'strip' => NULL,
      'no-dry-run' => NULL,
      'yes' => NULL,
      'list' => NULL,
      'format' => 'json',
    ]);
    $output = $this->getOutput();
    // Drush wraps the question; compare it with the line breaks taken out.
    $question = (string) preg_replace('/\s*\n\s*(\/\/ )?/', ' ', $output);
    $this->assertStringContainsString('Remove metadata from 1 stored images in place? The originals are copied to private://client_side_media/backups/', $question);
    $rows = json_decode(substr($output, (int) strpos($output, '[')), TRUE);
    $this->assertSame('cleaned', $rows[0]['action']);
    $this->assertFalse($unchanged('trip.jpg'));
    $this->assertTrue($unchanged('orphan.jpg'), 'An unused file is left alone.');
    // The editor is told the backups still hold what was removed.
    $this->assertStringContainsString('with their metadata, GPS included. Delete them once you have checked the cleaned files.', (string) preg_replace('/\s+/', ' ', $this->getErrorOutput()));
    // The original is kept, beside a manifest.
    $this->assertSame(sha1($phone), sha1_file($rows[0]['backup']));
    $this->assertFileExists(dirname($rows[0]['backup']) . '/manifest.csv');

    $this->drush('csm-audit', [], ['format' => 'json']);
    $this->assertSame(1, json_decode($this->getOutput(), TRUE)['location']['count']);

    // Public files would publish the very originals being cleaned.
    $this->drush('csm-audit', [], [
      'strip' => NULL,
      'no-dry-run' => NULL,
      'yes' => NULL,
      'backup-dir' => 'public://backups',
      'ignore-field-settings' => NULL,
    ], NULL, NULL, 1);
    // Drush wraps the message, so compare it with the breaks taken out.
    $this->assertStringContainsString('so they cannot go in public://', (string) preg_replace('/\s*\n\s*/', '', $this->getErrorOutput()));
    $this->assertTrue($unchanged('orphan.jpg'));
  }

}
