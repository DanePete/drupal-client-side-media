<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Kernel;

use Drupal\client_side_media\Element\ManagedFileIntegration;
use Drupal\client_side_media\Metadata\MetadataReport;
use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\OutputFormat;
use Drupal\client_side_media\Plugin\Validation\Constraint\ClientSideMediaGuardConstraint;
use Drupal\client_side_media\Plugin\Validation\Constraint\ClientSideMediaGuardConstraintValidator;
use Drupal\client_side_media\ProcessingSettings;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the server-side guard on real files, through core's file validator.
 */
#[CoversClass(ClientSideMediaGuardConstraint::class)]
#[CoversClass(ClientSideMediaGuardConstraintValidator::class)]
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class GuardValidatorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'image', 'client_side_media'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installConfig(['system', 'image', 'client_side_media']);
  }

  /**
   * Writes bytes to a file entity in the temporary directory.
   */
  private function file(string $bytes, string $name): FileInterface {
    $uri = 'temporary://' . $name;
    file_put_contents($uri, $bytes);
    $file = File::create(['uri' => $uri, 'filename' => $name, 'status' => 0]);
    $file->setSize(strlen($bytes));
    return $file;
  }

  /**
   * Runs core's validator with the given validators.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param array<string, array<string, mixed>> $validators
   *   The validators.
   */
  private function validate(FileInterface $file, array $validators): int {
    return count($this->container->get('file.validator')->validate($file, $validators));
  }

  /**
   * A phone JPEG loses its metadata without being re-encoded.
   */
  public function testStripsJpeg(): void {
    $original = TestImages::phoneJpeg(64, 48);
    $file = $this->file($original, 'photo.jpg');
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));

    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $report = (new MetadataStripper())->inspect($bytes);
    $this->assertSame([], $report->found);
    $this->assertSame(strlen($bytes), $file->getSize());
    $this->assertLessThan(strlen($original), $file->getSize());
    // The scan data is identical to the same picture without metadata: no
    // quality was lost. (The phone JPEG's EXIF thumbnail has a scan of its
    // own, so the comparison is made against the plain JPEG.)
    $plain = TestImages::jpeg(64, 48);
    $this->assertSame(substr($plain, (int) strpos($plain, "\xFF\xDA")), substr($bytes, (int) strpos($bytes, "\xFF\xDA")));
  }

  /**
   * A sideways phone JPEG is turned upright with the toolkit.
   */
  public function testRotatesJpeg(): void {
    // Stored 64x48 landscape, tagged "rotate 90 clockwise to display".
    $file = $this->file(TestImages::phoneJpeg(64, 48, 6), 'sideways.jpg');
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));

    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $image = imagecreatefromstring($bytes);
    $this->assertInstanceOf(\GdImage::class, $image);
    $this->assertSame(48, imagesx($image));
    $this->assertSame(64, imagesy($image));
    // Upright, the stored bottom-left quadrant (blue) is at the top left.
    $this->assertColorNear([30, 60, 200], $image, 6, 6);
    $this->assertSame([], (new MetadataStripper())->inspect($bytes)->found);
  }

  /**
   * Rotation and resizing happen in one pass, so the result is upright.
   *
   * A field's own maximum, if larger, then finds nothing to do: core does not
   * re-encode the image a second time.
   */
  public function testRotatesAndResizesInOnePass(): void {
    $element = [
      '#upload_validators' => [
        'FileIsImage' => [],
        'FileImageDimensions' => ['maxDimensions' => '4000x4000', 'minDimensions' => 0],
      ],
    ];
    ManagedFileIntegration::apply($element, new ProcessingSettings(100, 100, OutputFormat::Original, 82, TRUE, TRUE));
    $file = $this->file(TestImages::phoneJpeg(400, 300, 6), 'big.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));

    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $image = imagecreatefromstring($bytes);
    $this->assertInstanceOf(\GdImage::class, $image);
    $this->assertSame(75, imagesx($image));
    $this->assertSame(100, imagesy($image));
    $this->assertColorNear([30, 60, 200], $image, 10, 10);
    // The color profile survives the toolkit, and nothing else does.
    $this->assertStringContainsString("ICC_PROFILE\x00", $bytes);
    $this->assertSame([], (new MetadataStripper())->inspect($bytes)->found);
    $this->assertSame(['The image was resized to fit within the maximum allowed dimensions. Its new size is 75 × 100 pixels.'], $this->messages('status'));
  }

  /**
   * Every orientation is applied, mirrored ones with GD's flip.
   *
   * @param int $orientation
   *   The EXIF orientation.
   * @param array{int, int, int} $top_left
   *   The color expected at the top left once upright.
   * @param array{int, int} $size
   *   The expected width and height.
   */
  #[DataProvider('providerOrientations')]
  public function testOrientations(int $orientation, array $top_left, array $size): void {
    $file = $this->file(TestImages::phoneJpeg(64, 48, $orientation), 'turned.jpg');
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $image = imagecreatefromstring($bytes);
    $this->assertInstanceOf(\GdImage::class, $image);
    $this->assertSame($size, [imagesx($image), imagesy($image)]);
    $this->assertColorNear($top_left, $image, 4, 4);
    $report = (new MetadataStripper())->inspect($bytes);
    $this->assertSame(1, $report->orientation);
    $this->assertSame([], $report->found);
  }

  /**
   * Orientations, with the stored quadrants red, green / blue, yellow.
   *
   * @return array<string, array{int, array{int, int, int}, array{int, int}}>
   *   Cases.
   */
  public static function providerOrientations(): array {
    $red = [220, 30, 30];
    $green = [30, 160, 40];
    $blue = [30, 60, 200];
    $yellow = [240, 200, 30];
    return [
      '2: mirrored' => [2, $green, [64, 48]],
      '3: upside down' => [3, $yellow, [64, 48]],
      '4: flipped' => [4, $blue, [64, 48]],
      '5: transposed' => [5, $red, [48, 64]],
      '6: turned right' => [6, $blue, [48, 64]],
      '7: transverse' => [7, $yellow, [48, 64]],
      '8: turned left' => [8, $green, [48, 64]],
    ];
  }

  /**
   * An image over the server budget is not decoded; it is still cleaned.
   */
  public function testOverBudgetIsNotDecoded(): void {
    $this->config('client_side_media.settings')->set('server_max_megapixels', 1)->save();
    $element = ['#upload_validators' => []];
    ManagedFileIntegration::apply($element, new ProcessingSettings(500, 500, OutputFormat::Original, 82, TRUE, TRUE));
    // 1.2 megapixels, sideways and over the cap.
    $file = $this->file(TestImages::phoneJpeg(1200, 1000, 6), 'large.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $this->assertSame([1200, 1000], array_slice((array) getimagesizefromstring($bytes), 0, 2));
    $report = (new MetadataStripper())->inspect($bytes);
    $this->assertSame(6, $report->orientation, 'The orientation is kept as a tag.');
    $this->assertSame([], $report->found, 'The metadata is still removed.');
    $this->assertSame(['The image is too large for the server to turn upright or resize (1200 × 1000 pixels), so it was kept at its original size.'], $this->messages('warning'));
    $this->assertSame([], $this->messages('status'));

    // 0 turns server decoding off entirely.
    $this->config('client_side_media.settings')->set('server_max_megapixels', 0)->save();
    $this->container->get('messenger')->deleteAll();
    $file = $this->file(TestImages::phoneJpeg(64, 48, 6), 'small.jpg');
    $this->validate($file, ['ClientSideMediaGuard' => []]);
    $this->assertSame(6, (new MetadataStripper())->inspect((string) file_get_contents((string) $file->getFileUri()))->orientation);
  }

  /**
   * What is left of PHP's memory limit is part of the budget.
   */
  public function testMemoryLimitIsPartOfTheBudget(): void {
    $limit = (string) ini_get('memory_limit');
    // The fixture is built first; then 16 MB of headroom, where a 2000 x 1500
    // decode and its copy need 24 MB.
    $file = $this->file(TestImages::phoneJpeg(2000, 1500, 6), 'tight.jpg');
    ini_set('memory_limit', (string) (memory_get_usage(TRUE) + 16 * 1024 * 1024));
    try {
      $this->validate($file, ['ClientSideMediaGuard' => []]);
    }
    finally {
      ini_set('memory_limit', $limit);
    }
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $this->assertSame([2000, 1500], array_slice((array) getimagesizefromstring($bytes), 0, 2));
    $this->assertCount(1, $this->messages('warning'));
  }

  /**
   * A one-sided maximum leaves images within it exactly as they are.
   *
   * Before, '1000x' reached core's validator, which compares each side with
   * an empty string, so every upload was re-encoded and told it was resized.
   */
  public function testOneSidedMaximum(): void {
    $settings = new ProcessingSettings(1000, 0, OutputFormat::Original, 82, TRUE, TRUE);
    $element = [
      '#upload_validators' => [
        'FileIsImage' => [],
        // As CKEditor 5 sets it when an editor gives only a width.
        'FileImageDimensions' => ['maxDimensions' => '1000x', 'minDimensions' => 0],
      ],
    ];
    ManagedFileIntegration::apply($element, $settings);

    // GD's own comment removed first, so there is nothing to clean.
    $clean = (string) (new MetadataStripper())->strip(TestImages::jpeg(300, 200));
    $file = $this->file($clean, 'fits.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $this->assertSame(sha1($clean), sha1((string) file_get_contents((string) $file->getFileUri())));
    $this->assertSame([], $this->messages('status'));

    $gif = TestImages::animatedGif(600, 100);
    $file = $this->file($gif, 'fits.gif');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $this->assertSame(sha1($gif), sha1((string) file_get_contents((string) $file->getFileUri())));

    $file = $this->file(TestImages::jpeg(1500, 500), 'wide.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $this->assertSame([1000, 333], array_slice((array) getimagesize((string) $file->getFileUri()), 0, 2));
    $this->assertCount(1, $this->messages('status'));
  }

  /**
   * Animated images over the cap are left whole, not flattened or refused.
   */
  public function testAnimatedImagesAreNotFlattened(): void {
    $element = ['#upload_validators' => ['FileIsImage' => []]];
    ManagedFileIntegration::apply($element, new ProcessingSettings(2560, 2560, OutputFormat::Original, 82, TRUE, TRUE));
    foreach (['wide.gif' => TestImages::animatedGif(3000, 100), 'wide.webp' => TestImages::animatedWebp(3000, 100)] as $name => $bytes) {
      $file = $this->file($bytes, $name);
      $this->assertSame(0, $this->validate($file, $element['#upload_validators']), $name);
      $this->assertSame(sha1($bytes), sha1((string) file_get_contents((string) $file->getFileUri())), $name);
    }
    $this->assertSame([], $this->messages('status'));
  }

  /**
   * An animated AVIF over the cap is left whole, not flattened.
   *
   * The fixture is two solid frames, 3000 x 100, written by libavif's
   * avifenc as an image sequence ('avis'). GD reads only its first frame,
   * so a resize would store a still picture.
   */
  public function testAnimatedAvifIsNotFlattened(): void {
    $avif = (string) file_get_contents(__DIR__ . '/../../fixtures/two-frames-3000x100.avif');
    if (!function_exists('imagecreatefromavif') || !in_array('avif', $this->container->get('image.factory')->getSupportedExtensions(), TRUE) || !is_array(@getimagesizefromstring($avif))) {
      $this->markTestSkipped('GD on this host cannot read AVIF.');
    }
    $this->assertSame('avif', MetadataStripper::detectFormat($avif));
    $element = ['#upload_validators' => ['FileIsImage' => []]];
    ManagedFileIntegration::apply($element, new ProcessingSettings(2560, 2560, OutputFormat::Original, 82, TRUE, TRUE));
    $file = $this->file($avif, 'moving.avif');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $this->assertSame(sha1($avif), sha1((string) file_get_contents((string) $file->getFileUri())));
    $this->assertSame([], $this->messages('status'));
  }

  /**
   * Turning or scaling never makes a file larger than the field allows.
   *
   * The toolkit saves at core's own JPEG quality, so a small, heavily
   * compressed photo can come out several times larger. Core checked the
   * size of the upload before the guard ran, so a larger result would be
   * stored past the field's limit; the guard keeps the original size and
   * orientation instead, still without its metadata.
   */
  public function testTurningStaysWithinFileSizeLimit(): void {
    $jpeg = TestImages::noisySidewaysJpeg();
    $limit = strlen($jpeg) + 100;

    $element = [
      '#upload_validators' => [
        'FileSizeLimit' => ['fileLimit' => $limit],
        'FileIsImage' => [],
      ],
    ];
    ManagedFileIntegration::apply($element, new ProcessingSettings(0, 0, OutputFormat::Original, 82, TRUE, TRUE));
    $file = $this->file($jpeg, 'noisy.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $this->assertLessThanOrEqual($limit, strlen($bytes), 'The stored file is within the field limit.');
    $this->assertSame(strlen($bytes), $file->getSize());
    $report = (new MetadataStripper())->inspect($bytes);
    $this->assertSame([], $report->found, 'The metadata is still removed.');
    $this->assertSame(6, $report->orientation, 'The orientation is kept as a tag.');
    $this->assertSame([400, 300], array_slice((array) getimagesizefromstring($bytes), 0, 2));
    $this->assertCount(1, $this->messages('warning'));

    // With room to spare, the same photo is turned upright as usual.
    $element['#upload_validators'] = ['FileSizeLimit' => ['fileLimit' => 10 * 1024 * 1024]];
    ManagedFileIntegration::apply($element, new ProcessingSettings(0, 0, OutputFormat::Original, 82, TRUE, TRUE));
    $file = $this->file($jpeg, 'roomy.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $this->assertSame([300, 400], array_slice((array) getimagesize((string) $file->getFileUri()), 0, 2));
  }

  /**
   * Turning or scaling never takes an upload past the user's disk quota.
   *
   * Core checks the quota (FileSizeLimit's userLimit) on the upload as it
   * came, as it does the file limit; a larger result would be stored past
   * it. The guard keeps the original size and orientation instead.
   */
  public function testTurningStaysWithinUserQuota(): void {
    $used = str_repeat('x', 5000);
    file_put_contents('public://earlier.txt', $used);
    File::create(['uri' => 'public://earlier.txt', 'uid' => 0, 'status' => 1, 'filesize' => strlen($used)])->save();
    $jpeg = TestImages::noisySidewaysJpeg();
    $quota = strlen($used) + strlen($jpeg) + 100;

    $element = [
      '#upload_validators' => [
        'FileSizeLimit' => ['fileLimit' => 10 * 1024 * 1024, 'userLimit' => $quota],
        'FileIsImage' => [],
      ],
    ];
    ManagedFileIntegration::apply($element, new ProcessingSettings(0, 0, OutputFormat::Original, 82, TRUE, TRUE));
    $file = $this->file($jpeg, 'quota.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $this->assertLessThanOrEqual($quota - strlen($used), strlen($bytes), 'The stored file fits in what is left of the quota.');
    $this->assertSame(6, (new MetadataStripper())->inspect($bytes)->orientation, 'The orientation is kept as a tag.');
    $this->assertSame([], (new MetadataStripper())->inspect($bytes)->found, 'The metadata is still removed.');
    $this->assertCount(1, $this->messages('warning'));
  }

  /**
   * The resize never goes below the field's minimum.
   */
  public function testMinimumIsFloor(): void {
    $element = ['#upload_validators' => ['FileImageDimensions' => ['maxDimensions' => '', 'minDimensions' => '0x400']]];
    ManagedFileIntegration::apply($element, new ProcessingSettings(500, 500, OutputFormat::Original, 82, TRUE, TRUE, [], 0, 400));
    $file = $this->file(TestImages::jpeg(2000, 500), 'panorama.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $this->assertSame([1600, 400], array_slice((array) getimagesize((string) $file->getFileUri()), 0, 2));
  }

  /**
   * A field that keeps metadata keeps it through a server resize.
   */
  public function testKeptMetadataSurvivesResize(): void {
    $element = ['#upload_validators' => []];
    ManagedFileIntegration::apply($element, new ProcessingSettings(100, 100, OutputFormat::Original, 82, FALSE, TRUE));
    $file = $this->file(TestImages::phoneJpeg(400, 300, 6), 'kept.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $image = imagecreatefromstring($bytes);
    $this->assertInstanceOf(\GdImage::class, $image);
    // Turned upright, since the toolkit writes no orientation tag.
    $this->assertSame([75, 100], [imagesx($image), imagesy($image)]);
    $this->assertColorNear([30, 60, 200], $image, 10, 10);
    $report = (new MetadataStripper())->inspect($bytes);
    $this->assertSame(1, $report->orientation);
    $this->assertTrue($report->hasLocation());
    $this->assertStringContainsString('Acme Cam 1', $bytes);
    $this->assertStringContainsString('Northwind Photo Desk', $bytes);
    $this->assertStringContainsString('Acme Newsroom.', $bytes);
  }

  /**
   * A photo missing its end-of-image marker is still cleaned.
   *
   * The shape the review measured: core, GD and every browser show it, and
   * it used to be stored with its GPS.
   */
  #[RequiresPhpExtension('exif')]
  public function testMissingEndOfImageIsCleaned(): void {
    $bytes = substr(TestImages::phoneJpeg(640, 480), 0, -12);
    $file = $this->file($bytes, 'cut.jpg');
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
    $uri = (string) $file->getFileUri();
    $clean = (string) file_get_contents($uri);
    $this->assertStringNotContainsString('Acme', $clean);
    $exif = @exif_read_data((string) $this->container->get('file_system')->realpath($uri));
    $this->assertFalse(is_array($exif) && isset($exif['GPSLatitude']));
    $this->assertSame([640, 480], array_slice((array) getimagesizefromstring($clean), 0, 2));
    $this->assertSame([], $this->messages('warning'));
  }

  /**
   * A JPEG whose header cannot be walked is re-encoded, upright.
   */
  public function testHeaderNotWalkedIsReencoded(): void {
    // Two stray bytes after the EXIF block: the walk stops there, so the XMP
    // after them was never seen. The JPEG library skips them and decodes the
    // photo.
    $bytes = TestImages::withSegments(TestImages::jpeg(64, 48), [
      TestImages::exifSegment(TestImages::exif(6, TRUE)),
      "\x00\x00",
      TestImages::xmpSegment(TRUE),
    ]);
    $this->assertTrue((new MetadataStripper())->inspect($bytes)->needsReencode());
    $file = $this->file($bytes, 'padded.jpg');
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
    $clean = (string) file_get_contents((string) $file->getFileUri());
    $this->assertStringNotContainsString('Northwind', $clean);
    $this->assertStringNotContainsString('GPS', $clean);
    $report = (new MetadataStripper())->inspect($clean);
    $this->assertTrue($report->wellFormed);
    $this->assertSame([], $report->found);
    $image = imagecreatefromstring($clean);
    $this->assertInstanceOf(\GdImage::class, $image);
    $this->assertSame([48, 64], [imagesx($image), imagesy($image)]);
    $this->assertSame([], $this->messages('warning'));
  }

  /**
   * A damaged photo is cleaned even when that takes it past the size limit.
   *
   * Its metadata cannot be found without decoding, so the only way to remove
   * the location is the toolkit's re-encode, which can come out larger. The
   * location comes first: the alternative stores it.
   */
  public function testDamagedOverLimitIsStillCleaned(): void {
    $noisy = TestImages::noisySidewaysJpeg();
    // Two stray bytes after the EXIF block: the walk stops there.
    $damaged = substr($noisy, 0, 2) . TestImages::exifSegment(TestImages::exif(1, TRUE)) . "\x00\x00" . substr($noisy, 2);
    $this->assertTrue((new MetadataStripper())->inspect($damaged)->needsReencode());
    $limit = strlen($damaged) + 100;
    $element = ['#upload_validators' => ['FileSizeLimit' => ['fileLimit' => $limit]]];
    ManagedFileIntegration::apply($element, new ProcessingSettings(0, 0, OutputFormat::Original, 82, TRUE, TRUE));
    $file = $this->file($damaged, 'damaged.jpg');
    $this->assertSame(0, $this->validate($file, $element['#upload_validators']));
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $this->assertGreaterThan($limit, strlen($bytes), 'The re-encode is larger.');
    $this->assertStringNotContainsString('GPS', $bytes);
    $this->assertSame([], (new MetadataStripper())->inspect($bytes)->found);
  }

  /**
   * A file that can be neither walked nor decoded is reported, not hidden.
   */
  public function testUnremovableIsReported(): void {
    $this->assertSame(0, $this->unremoved());
    $bytes = "\xFF\xD8\xFF\xE1\xFF\xFFExif\x00\x00GPS and nothing else";
    $file = $this->file($bytes, 'hopeless.jpg');
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
    $this->assertSame(sha1($bytes), sha1((string) file_get_contents((string) $file->getFileUri())));
    $this->assertCount(1, $this->messages('warning'));
    $this->assertSame(1, $this->unremoved());

    // The status report says so.
    $requirements = $this->container->get('module_handler')->invoke('client_side_media', 'runtime_requirements');
    $this->assertIsArray($requirements);
    $this->assertSame(RequirementSeverity::Warning, $requirements['client_side_media']['severity']);
    $items = array_map('strval', $requirements['client_side_media']['description']['#items']);
    $this->assertNotEmpty(array_filter($items, static fn(string $item): bool => str_starts_with($item, 'One uploaded image was damaged')));

    // An animated PNG that cannot be walked is not flattened to repair it.
    $animated_png = TestImages::pngWithChunks(TestImages::png(16, 16), [TestImages::pngChunk('acTL', pack('NN', 2, 0))]);
    $idat = (int) strpos($animated_png, 'IDAT') - 4;
    $hidden = substr($animated_png, 0, $idat) . pack('N', 0x7FFFFFF0) . substr($animated_png, $idat + 4, -12) . TestImages::pngChunk('tEXt', "GPS\x00here") . substr($animated_png, -12);
    $file = $this->file($hidden, 'hidden.png');
    $this->validate($file, ['ClientSideMediaGuard' => []]);
    $this->assertSame(sha1($hidden), sha1((string) file_get_contents((string) $file->getFileUri())));
    $this->assertSame(2, $this->unremoved());
  }

  /**
   * A HEIC or AVIF stored with its metadata is reported, not hidden.
   *
   * The server cannot clean either format. A HEIC photo renamed .jpg, as
   * some transfer tools do, passes a file field's extension check and used
   * to be stored with its GPS without a word.
   */
  public function testHeifWithMetadataIsReported(): void {
    $validators = ['FileExtension' => ['extensions' => 'jpg avif'], 'ClientSideMediaGuard' => []];
    $heic = TestImages::heifWithMetadata();
    $this->assertSame('heif', MetadataStripper::detectFormat($heic));
    $this->assertContains(MetadataReport::EXIF, (new MetadataStripper())->inspect($heic)->found);
    $file = $this->file($heic, 'renamed.jpg');
    $this->assertSame(0, $this->validate($file, $validators));
    $this->assertSame(sha1($heic), sha1((string) file_get_contents((string) $file->getFileUri())));
    $this->assertSame(['renamed.jpg is a HEIC image. The server cannot remove location and camera data from HEIC or AVIF images, so it was stored with them.'], $this->messages('warning'));
    $this->container->get('messenger')->deleteAll();

    $avif = TestImages::heifWithMetadata('avif');
    $this->assertSame('avif', MetadataStripper::detectFormat($avif));
    $this->assertSame(0, $this->validate($this->file($avif, 'api.avif'), $validators));
    $this->assertSame(['api.avif is an AVIF image. The server cannot remove location and camera data from HEIC or AVIF images, so it was stored with them.'], $this->messages('warning'));
    $this->container->get('messenger')->deleteAll();

    // A field that keeps metadata is not warned.
    $keep = ['ClientSideMediaGuard' => ['stripMetadata' => FALSE, 'maxWidth' => 100]];
    $this->assertSame(0, $this->validate($this->file($heic, 'kept.jpg'), $keep));
    $this->assertSame([], $this->messages('warning'));
  }

  /**
   * A file too large to read within the memory left is reported, not hidden.
   */
  public function testTooLargeToReadIsReported(): void {
    $bytes = TestImages::phoneJpeg(64, 48) . str_repeat("\x00", 2 * 1024 * 1024);
    $file = $this->file($bytes, 'large.jpg');
    $limit = (string) ini_get('memory_limit');
    // A third of 4 MB is less than the 2 MB file.
    ini_set('memory_limit', (string) (memory_get_usage(TRUE) + 4 * 1024 * 1024));
    try {
      $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
    }
    finally {
      ini_set('memory_limit', $limit);
    }
    $this->assertSame(sha1($bytes), sha1((string) file_get_contents((string) $file->getFileUri())));
    $this->assertSame(['The image file is too large for the server to remove its location and camera data, so it was stored as uploaded.'], $this->messages('warning'));
    $this->assertSame(1, $this->unremoved());
  }

  /**
   * A CMYK profile is never attached to the toolkit's RGB output.
   */
  public function testCmykProfileIsDropped(): void {
    $bytes = TestImages::withSegments(TestImages::jpeg(64, 48), [
      TestImages::exifSegment(TestImages::exif(6, FALSE)),
      TestImages::iccSegment('CMYK'),
    ]);
    $file = $this->file($bytes, 'press.jpg');
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
    $clean = (string) file_get_contents((string) $file->getFileUri());
    $this->assertSame([48, 64], array_slice((array) getimagesizefromstring($clean), 0, 2), 'Turned upright.');
    $this->assertStringNotContainsString('ICC_PROFILE', $clean);
  }

  /**
   * A file of another kind is never read in full.
   */
  public function testOtherFilesAreNotRead(): void {
    $pdf = '%PDF-1.7' . str_repeat("\n% made-up document line", 1000000);
    $file = $this->file($pdf, 'large.pdf');
    unset($pdf);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
    // The file is 24 MB; reading it would raise the peak by as much.
    $this->assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before);
  }

  /**
   * How many uploads the status report says kept metadata.
   */
  private function unremoved(): int {
    $record = $this->container->get('state')->get(ClientSideMediaGuardConstraintValidator::UNREMOVED_STATE);
    return is_array($record) ? (int) $record['count'] : 0;
  }

  /**
   * The messages of one type, as strings.
   *
   * @return list<string>
   *   The messages.
   */
  private function messages(string $type): array {
    return array_values(array_map('strval', $this->container->get('messenger')->messagesByType($type)));
  }

  /**
   * PNG and WebP are cleaned too.
   */
  public function testStripsPngAndWebp(): void {
    foreach (['shot.png' => TestImages::phonePng(30, 20, TRUE), 'shot.webp' => TestImages::phoneWebp(30, 20)] as $name => $bytes) {
      $file = $this->file($bytes, $name);
      $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
      $clean = (string) file_get_contents((string) $file->getFileUri());
      $this->assertSame([], (new MetadataStripper())->inspect($clean)->found, $name);
      $this->assertNotFalse(imagecreatefromstring($clean), $name);
    }
  }

  /**
   * A PNG keeps its orientation tag, unless it is resized, which turns it.
   */
  public function testPngOrientation(): void {
    $file = $this->file(TestImages::phonePng(40, 30, FALSE, 6), 'tagged.png');
    $this->validate($file, ['ClientSideMediaGuard' => []]);
    $report = (new MetadataStripper())->inspect((string) file_get_contents((string) $file->getFileUri()));
    $this->assertSame(6, $report->orientation);
    $this->assertSame([], $report->found);

    $file = $this->file(TestImages::phonePng(400, 300, FALSE, 6), 'large.png');
    $this->validate($file, ['ClientSideMediaGuard' => ['maxWidth' => 100, 'maxHeight' => 100]]);
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $image = imagecreatefromstring($bytes);
    $this->assertInstanceOf(\GdImage::class, $image);
    $this->assertSame([75, 100], [imagesx($image), imagesy($image)]);
    $this->assertColorNear([30, 60, 200], $image, 10, 10);
    $this->assertSame(1, (new MetadataStripper())->inspect($bytes)->orientation);
  }

  /**
   * With both options off, or for other files, nothing changes.
   */
  public function testLeavesOthersAlone(): void {
    $cases = [
      'kept.jpg' => [TestImages::phoneJpeg(32, 16, 6), ['stripMetadata' => FALSE, 'fixOrientation' => FALSE]],
      'anim.gif' => [TestImages::animatedGif(16, 16), []],
      'photo.heic' => [TestImages::heicGrid(), []],
      'notes.pdf' => ['%PDF-1.7 made-up document', []],
      'broken.jpg' => [substr(TestImages::phoneJpeg(32, 16), 0, 100), []],
      'empty.jpg' => ['', []],
    ];
    foreach ($cases as $name => [$bytes, $options]) {
      $file = $this->file($bytes, $name);
      $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => $options]), $name);
      $this->assertSame(sha1($bytes), sha1((string) file_get_contents((string) $file->getFileUri())), $name);
    }
  }

  /**
   * A file that no longer exists produces no error and no violation.
   */
  public function testMissingFile(): void {
    $file = File::create(['uri' => 'temporary://gone.jpg', 'filename' => 'gone.jpg']);
    $this->assertSame(0, $this->validate($file, ['ClientSideMediaGuard' => []]));
  }

  /**
   * Asserts a pixel is close to a color.
   *
   * @param array{int, int, int} $expected
   *   The expected RGB values.
   * @param \GdImage $image
   *   The image.
   * @param int $x
   *   The x coordinate.
   * @param int $y
   *   The y coordinate.
   */
  private function assertColorNear(array $expected, \GdImage $image, int $x, int $y): void {
    $rgb = imagecolorat($image, $x, $y);
    $actual = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    foreach ($expected as $i => $value) {
      $this->assertEqualsWithDelta($value, $actual[$i], 40, sprintf('Pixel (%d, %d) is %s, expected about %s.', $x, $y, implode(',', $actual), implode(',', $expected)));
    }
  }

}
