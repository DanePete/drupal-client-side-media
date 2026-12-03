<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Kernel;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\MetadataAudit;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the audit of stored files behind the client-side-media:audit command.
 */
#[CoversClass(MetadataAudit::class)]
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class MetadataAuditTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'entity_test',
    'client_side_media',
  ];

  /**
   * Files by name.
   *
   * @var array<string, \Drupal\file\FileInterface>
   */
  private array $files = [];

  /**
   * The original bytes, by name.
   *
   * @var array<string, string>
   */
  private array $originals = [];

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // Backups go to private files, so the test site has them.
    mkdir($this->siteDirectory . '/private', 0775);
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('entity_test');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'field', 'image', 'client_side_media']);

    // A field on the site defaults, one that keeps metadata (a press archive
    // keeping credits), and one that is never processed.
    $this->field('field_photo');
    $this->field('field_press', ['mode' => 'custom', 'settings' => ['strip_metadata' => FALSE]]);
    $this->field('field_raw', ['mode' => 'disabled']);

    $phone = TestImages::phoneJpeg(40, 30, 6);
    $this->store('photo.jpg', $phone);
    $this->store('press.jpg', $phone);
    $this->store('raw.jpg', $phone);
    $this->store('shared.jpg', $phone);
    $this->store('orphan.jpg', $phone);
    $this->store('inline.jpg', $phone);
    $this->store('stale.jpg', $phone);
    $this->store('shot.png', TestImages::phonePng(20, 20), 'image/png');
    $this->store('gd.jpg', TestImages::jpeg(40, 30));
    $this->store('clean.jpg', (string) (new MetadataStripper())->strip(TestImages::jpeg(40, 30)));
    $this->store('notes.pdf', '%PDF-1.7 made up', 'application/pdf');
    File::create(['uri' => 'public://gone.jpg', 'filename' => 'gone.jpg', 'filemime' => 'image/jpeg', 'status' => 1])->save();

    EntityTest::create([
      'name' => 'Photo',
      'field_photo' => [$this->files['photo.jpg']->id(), $this->files['shot.png']->id(), $this->files['gd.jpg']->id()],
    ])->save();
    EntityTest::create(['name' => 'Press', 'field_press' => $this->files['press.jpg']->id()])->save();
    EntityTest::create(['name' => 'Raw', 'field_raw' => $this->files['raw.jpg']->id()])->save();
    EntityTest::create(['name' => 'Shared one', 'field_photo' => $this->files['shared.jpg']->id()])->save();
    EntityTest::create(['name' => 'Shared two', 'field_press' => $this->files['shared.jpg']->id()])->save();
    $stale = EntityTest::create(['name' => 'Stale']);
    $stale->save();

    $usage = $this->container->get('file.usage');
    // An image inside text, as the editor module records it.
    $usage->add($this->files['inline.jpg'], 'editor', 'entity_test', (string) $stale->id());
    // A usage no field of the entity explains, such as an old revision's.
    $usage->add($this->files['stale.jpg'], 'file', 'entity_test', (string) $stale->id());
  }

  /**
   * Creates an image field on entity_test.
   *
   * @param string $name
   *   The field name.
   * @param array<string, mixed> $third_party
   *   This module's third-party settings.
   */
  private function field(string $name, array $third_party = []): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'entity_test',
      'type' => 'image',
      'cardinality' => -1,
    ])->save();
    $field = FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => ['file_extensions' => 'png jpg jpeg'],
    ]);
    foreach ($third_party as $key => $value) {
      $field->setThirdPartySetting('client_side_media', $key, $value);
    }
    $field->save();
  }

  /**
   * Stores a permanent managed file.
   */
  private function store(string $name, string $bytes, string $mime = 'image/jpeg'): void {
    $uri = 'public://' . $name;
    file_put_contents($uri, $bytes);
    $file = File::create(['uri' => $uri, 'filename' => $name, 'filemime' => $mime, 'status' => 1]);
    $file->setSize(strlen($bytes));
    $file->save();
    $this->files[$name] = $file;
    $this->originals[$name] = $bytes;
  }

  /**
   * The current bytes of a stored file.
   */
  private function bytes(string $name): string {
    return (string) file_get_contents((string) $this->files[$name]->getFileUri());
  }

  /**
   * Whether a stored file is unchanged.
   */
  private function unchanged(string $name): bool {
    return sha1($this->bytes($name)) === sha1($this->originals[$name]);
  }

  /**
   * The action reported for each file, by name.
   *
   * @param array{counts: array<string, int>, files: list<array{fid: int, uri: string, action: string, backup: string}>} $result
   *   An audit result.
   *
   * @return array<string, string>
   *   Actions.
   */
  private function actions(array $result): array {
    $actions = [];
    foreach ($result['files'] as $row) {
      $actions[basename($row['uri'])] = $row['action'];
    }
    ksort($actions);
    return $actions;
  }

  /**
   * A dry run, the default, reports each file's fate and changes nothing.
   */
  public function testDryRunRespectsFieldPolicy(): void {
    $audit = $this->container->get(MetadataAudit::class);
    // A batch size of 2 makes the audit page through IDs.
    $result = $audit->run(['batch_size' => 2]);
    $this->assertSame([
      'scanned' => 11,
      'location' => 8,
      'metadata' => 1,
      'kept_by_field' => 4,
      'unused' => 1,
      'cleaned' => 4,
      'skipped' => 1,
      'failed' => 0,
    ], $result['counts']);
    $this->assertSame([
      'gd.jpg' => 'would be cleaned',
      'inline.jpg' => 'would be cleaned',
      'orphan.jpg' => 'not used',
      'photo.jpg' => 'would be cleaned',
      'press.jpg' => 'kept by field setting',
      'raw.jpg' => 'kept by field setting',
      'shared.jpg' => 'kept by field setting',
      'shot.png' => 'would be cleaned',
      'stale.jpg' => 'kept by field setting',
    ], $this->actions($result));
    foreach (array_keys($this->files) as $name) {
      $this->assertTrue($this->unchanged($name), $name);
    }
  }

  /**
   * Writing cleans only what the fields allow, with backups and a manifest.
   */
  public function testWriteBacksUpAndFlushes(): void {
    // A derivative made from the original, which still has its GPS.
    $style = ImageStyle::create(['name' => 'thumb', 'label' => 'Thumb']);
    $style->save();
    $derivative = $style->buildUri((string) $this->files['photo.jpg']->getFileUri());
    $directory = dirname($derivative);
    $this->container->get('file_system')->prepareDirectory($directory, 1);
    file_put_contents($derivative, $this->originals['photo.jpg']);

    $audit = $this->container->get(MetadataAudit::class);
    $result = $audit->run(['write' => TRUE, 'backup_dir' => 'private://csm-backup']);
    $this->assertSame(4, $result['counts']['cleaned']);

    $stripper = new MetadataStripper();
    foreach (['photo.jpg', 'inline.jpg', 'shot.png', 'gd.jpg'] as $name) {
      $report = $stripper->inspect($this->bytes($name));
      $this->assertSame([], $report->found, $name);
      $this->assertStringNotContainsString('Acme', $this->bytes($name), $name);
      // The entity's size follows the file.
      $reloaded = File::load($this->files[$name]->id());
      $this->assertInstanceOf(FileInterface::class, $reloaded);
      $this->assertSame(strlen($this->bytes($name)), (int) $reloaded->getSize(), $name);
    }
    // The orientation is kept as a tag, so the photo still shows upright.
    $this->assertSame(6, $stripper->inspect($this->bytes('photo.jpg'))->orientation);
    foreach (['press.jpg', 'raw.jpg', 'shared.jpg', 'orphan.jpg', 'stale.jpg', 'clean.jpg'] as $name) {
      $this->assertTrue($this->unchanged($name), $name);
    }

    // Each original is kept, and listed.
    $backups = [];
    foreach ($result['files'] as $row) {
      if ($row['action'] === 'cleaned') {
        $this->assertNotSame('', $row['backup']);
        $backups[basename($row['uri'])] = (string) file_get_contents($row['backup']);
      }
    }
    $this->assertSame($this->originals['photo.jpg'], $backups['photo.jpg']);
    $manifest = (string) file_get_contents('private://csm-backup/manifest.csv');
    $this->assertStringStartsWith("fid,uri,backup\n", $manifest);
    $this->assertStringContainsString('"public://photo.jpg"', $manifest);
    $this->assertSame(5, substr_count($manifest, "\n"));

    // The derivative made from the original is gone, to be rebuilt.
    $this->assertFileDoesNotExist($derivative);
    // Written through the file system service, with the site's permissions.
    $mode = fileperms((string) $this->container->get('file_system')->realpath('public://photo.jpg')) & 0777;
    $this->assertSame(0664, $mode);

    // Running again finds nothing more to clean.
    $this->assertSame(0, $audit->run(['write' => TRUE])['counts']['cleaned']);
  }

  /**
   * Backups never go where visitors could reach them.
   *
   * They keep the metadata being removed, GPS included.
   */
  public function testBackupDirectoryMustBePrivate(): void {
    $audit = $this->container->get(MetadataAudit::class);
    $unsafe = [
      'public://csm-backup',
      'temporary://csm-backup',
      'backups',
      DRUPAL_ROOT . '/sites/default/files/csm-backup',
    ];
    foreach ($unsafe as $directory) {
      try {
        $audit->run(['write' => TRUE, 'backup_dir' => $directory]);
        $this->fail("$directory was accepted.");
      }
      catch (\InvalidArgumentException $e) {
        $this->assertNotSame('', $e->getMessage(), $directory);
      }
      $this->assertTrue($this->unchanged('photo.jpg'), $directory);
    }
    // Private files, or a directory on this server outside the web root.
    $audit->assertSafeBackupDirectory('private://csm-backup');
    $audit->assertSafeBackupDirectory(sys_get_temp_dir() . '/csm-backup-' . $this->randomMachineName());
    $this->assertTrue($this->unchanged('photo.jpg'));
  }

  /**
   * Location-only keeps creator data; ignoring field settings reaches all.
   */
  public function testLocationOnlyAndIgnoreFieldSettings(): void {
    $audit = $this->container->get(MetadataAudit::class);
    $result = $audit->run(['write' => TRUE, 'location_only' => TRUE]);
    // The GD comment carries no location, so it is not considered.
    $this->assertArrayNotHasKey('gd.jpg', $this->actions($result));
    $this->assertSame(3, $result['counts']['cleaned']);
    $photo = $this->bytes('photo.jpg');
    $this->assertFalse((new MetadataStripper())->inspect($photo)->hasLocation());
    $this->assertStringContainsString('Acme Newsroom.', $photo, 'IPTC credit is kept.');
    $this->assertStringContainsString('Acme Cam 1', $photo, 'The camera make is kept.');
    $this->assertTrue($this->unchanged('press.jpg'));

    $result = $audit->run(['write' => TRUE, 'ignore_field_settings' => TRUE]);
    foreach (['press.jpg', 'raw.jpg', 'shared.jpg', 'orphan.jpg', 'stale.jpg'] as $name) {
      $this->assertSame([], (new MetadataStripper())->inspect($this->bytes($name))->found, $name);
    }

    $this->assertSame(2, $audit->run(['limit' => 2])['counts']['scanned']);
  }

  /**
   * Location-only finds coordinates outside EXIF's GPS and standard XMP.
   *
   * Photoshop's resources in a JPEG and XMP in a PNG text chunk used to count
   * as having no location, so --location-only skipped the files and they
   * kept their coordinates.
   */
  public function testLocationOnlyFindsEveryCarrier(): void {
    $carriers = TestImages::locationCarriers();
    $this->store('resources.jpg', $carriers['xmp in photoshop resources']);
    $this->store('text.png', $carriers['png xmp in text'], 'image/png');
    EntityTest::create([
      'name' => 'Carriers',
      'field_photo' => [$this->files['resources.jpg']->id(), $this->files['text.png']->id()],
    ])->save();

    $result = $this->container->get(MetadataAudit::class)->run(['write' => TRUE, 'location_only' => TRUE]);
    $actions = $this->actions($result);
    $this->assertSame('cleaned', $actions['resources.jpg']);
    $this->assertSame('cleaned', $actions['text.png']);
    foreach (['resources.jpg', 'text.png'] as $name) {
      $bytes = $this->bytes($name);
      $this->assertFalse((new MetadataStripper())->inspect($bytes)->hasLocation(), $name);
      $this->assertStringNotContainsString('GPSLatitude', $bytes, $name);
    }
    $this->assertStringContainsString('Acme Studio', $this->bytes('text.png'), 'The PNG comment is kept.');
    $this->assertStringContainsString('Northwind Photo Desk', $this->bytes('text.png'), 'The XMP creator is kept.');
  }

}
