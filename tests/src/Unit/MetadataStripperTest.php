<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Unit;

use Drupal\client_side_media\Metadata\MetadataReport;
use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\Tests\client_side_media\TestImages;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Tests lossless metadata removal from JPEG, PNG and WebP.
 */
#[CoversClass(MetadataStripper::class)]
#[CoversClass(MetadataReport::class)]
#[Group('client_side_media')]
#[RequiresPhpExtension('gd')]
final class MetadataStripperTest extends UnitTestCase {

  /**
   * Milliseconds after which a step counts as hung, never as merely slow.
   *
   * A pattern that backtracks takes seconds or minutes on these inputs; the
   * stripper takes 0.4 to 3.6 ms on them, and about 15 ms on a large JPEG.
   * A limit in milliseconds can fail on a busy CI runner, so this one is in
   * seconds, and only a stall can reach it.
   */
  private const HANG_MS = 5000;

  /**
   * The stripper under test.
   */
  private MetadataStripper $stripper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->stripper = new MetadataStripper();
  }

  /**
   * Format detection reads bytes, not names.
   */
  public function testDetectFormat(): void {
    $this->assertSame('jpeg', MetadataStripper::detectFormat(TestImages::jpeg(8, 8)));
    $this->assertSame('png', MetadataStripper::detectFormat(TestImages::png(8, 8)));
    $this->assertSame('webp', MetadataStripper::detectFormat(TestImages::webp(8, 8)));
    $this->assertSame('gif', MetadataStripper::detectFormat(TestImages::animatedGif(8, 8)));
    $this->assertSame('heif', MetadataStripper::detectFormat(TestImages::heicGrid()));
    $this->assertNull(MetadataStripper::detectFormat('%PDF-1.7 not an image'));
    $this->assertNull(MetadataStripper::detectFormat(''));
  }

  /**
   * A phone JPEG reports everything it carries.
   */
  public function testInspectPhoneJpeg(): void {
    $report = $this->stripper->inspect(TestImages::phoneJpeg(64, 48, 6));
    $this->assertSame('jpeg', $report->format);
    $this->assertTrue($report->wellFormed);
    $this->assertSame(6, $report->orientation);
    $this->assertTrue($report->hasLocation());
    $this->assertTrue($report->canStripLosslessly());
    $kinds = [
      MetadataReport::EXIF,
      MetadataReport::THUMBNAIL,
      MetadataReport::XMP,
      MetadataReport::IPTC,
      MetadataReport::COMMENT,
      MetadataReport::EXTRA_IMAGES,
    ];
    foreach ($kinds as $kind) {
      $this->assertContains($kind, $report->found, $kind);
    }
  }

  /**
   * Stripping a JPEG removes metadata and copies the picture byte for byte.
   */
  public function testStripJpegKeepsPictureBytes(): void {
    $plain = TestImages::jpeg(64, 48);
    $phone = TestImages::phoneJpeg(64, 48);
    $clean = $this->stripper->strip($phone);
    $this->assertNotNull($clean);
    $this->assertLessThan(strlen($phone), strlen($clean));

    $report = $this->stripper->inspect($clean);
    $this->assertTrue($report->wellFormed);
    $this->assertSame([], $report->found);
    $this->assertSame(1, $report->orientation);
    $this->assertStringNotContainsString('Acme', $clean);
    $this->assertStringNotContainsString('Northwind', $clean);
    // The ICC profile is kept: it is color, not metadata.
    $this->assertStringContainsString("ICC_PROFILE\x00", $clean);
    // Everything from the first scan to the end of the image is untouched,
    // and nothing follows the end of the image.
    $this->assertSame(substr($plain, (int) strpos($plain, "\xFF\xDA")), substr($clean, (int) strpos($clean, "\xFF\xDA")));
    $this->assertStringEndsWith("\xFF\xD9", $clean);
    // GD can still read it.
    $this->assertNotFalse(imagecreatefromstring($clean));
  }

  /**
   * A kept orientation is written as a tag on its own.
   */
  public function testStripJpegKeepsOrientationOnly(): void {
    $clean = $this->stripper->strip(TestImages::phoneJpeg(32, 16, 5), 5);
    $this->assertNotNull($clean);
    $report = $this->stripper->inspect($clean);
    $this->assertSame(5, $report->orientation);
    // An EXIF block holding only the orientation is not reported as metadata.
    $this->assertSame([], $report->found);
    $this->assertStringContainsString(MetadataStripper::orientationSegment(5), $clean);
    $this->assertNotFalse(imagecreatefromstring($clean));
  }

  /**
   * Orientation is read in both byte orders.
   */
  #[DataProvider('providerByteOrders')]
  public function testOrientationByteOrders(bool $little_endian): void {
    $jpeg = TestImages::withSegments(TestImages::jpeg(8, 8), [TestImages::exifSegment(TestImages::exif(8, TRUE, FALSE, $little_endian))]);
    $report = $this->stripper->inspect($jpeg);
    $this->assertSame(8, $report->orientation);
    $this->assertTrue($report->hasLocation());
  }

  /**
   * Byte orders.
   *
   * @return array<string, array{bool}>
   *   Cases.
   */
  public static function providerByteOrders(): array {
    return ['Motorola' => [FALSE], 'Intel' => [TRUE]];
  }

  /**
   * A GPS IFD without coordinates is EXIF, not location.
   */
  public function testGpsWithoutCoordinatesIsNotLocation(): void {
    $jpeg = TestImages::withSegments(TestImages::jpeg(8, 8), [TestImages::exifSegment(TestImages::exif(1, FALSE))]);
    $report = $this->stripper->inspect($jpeg);
    $this->assertContains(MetadataReport::EXIF, $report->found);
    $this->assertFalse($report->hasLocation());
  }

  /**
   * PNG text, EXIF, XMP and time chunks are removed; the picture is not.
   */
  public function testStripPng(): void {
    foreach ([FALSE, TRUE] as $alpha) {
      $plain = TestImages::png(40, 30, $alpha);
      $phone = TestImages::phonePng(40, 30, $alpha);
      $report = $this->stripper->inspect($phone);
      $this->assertTrue($report->hasLocation());
      $this->assertContains(MetadataReport::TEXT, $report->found);
      $this->assertContains(MetadataReport::XMP, $report->found);

      $clean = $this->stripper->strip($phone);
      $this->assertSame($plain, $clean, 'Removing the added chunks gives back the original PNG exactly.');
    }
  }

  /**
   * WebP EXIF and XMP chunks are removed and the flags cleared.
   */
  public function testStripWebp(): void {
    $phone = TestImages::phoneWebp(40, 30);
    $report = $this->stripper->inspect($phone);
    $this->assertTrue($report->hasLocation());
    $this->assertContains(MetadataReport::XMP, $report->found);

    $clean = $this->stripper->strip($phone);
    $this->assertNotNull($clean);
    $this->assertSame([], $this->stripper->inspect($clean)->found);
    $riff = unpack('V', $clean, 4);
    $this->assertIsArray($riff);
    $this->assertSame(strlen($clean) - 8, $riff[1]);
    $vp8x = strpos($clean, 'VP8X');
    $this->assertNotFalse($vp8x);
    $this->assertSame(0, ord($clean[$vp8x + 8]) & 0x0C);
    $this->assertNotFalse(imagecreatefromstring($clean));
  }

  /**
   * PNG and WebP keep their orientation as a minimal tag.
   */
  public function testStripPngAndWebpKeepOrientation(): void {
    $png = $this->stripper->strip(TestImages::phonePng(40, 30, FALSE, 6), 6);
    $this->assertNotNull($png);
    $report = $this->stripper->inspect($png);
    $this->assertSame(6, $report->orientation);
    $this->assertSame([], $report->found, 'An orientation-only eXIf chunk is not metadata.');
    $this->assertStringContainsString(TestImages::pngChunk('eXIf', MetadataStripper::orientationTiff(6)), $png);
    // It sits straight after IHDR, where decoders look for it.
    $this->assertSame(33, strpos($png, 'eXIf') - 4);
    $this->assertNotFalse(imagecreatefromstring($png));

    $webp = $this->stripper->strip(TestImages::phoneWebp(40, 30, 6), 6);
    $this->assertNotNull($webp);
    $report = $this->stripper->inspect($webp);
    $this->assertSame(6, $report->orientation);
    $this->assertSame([], $report->found);
    $vp8x = (int) strpos($webp, 'VP8X');
    $this->assertSame(0x08, ord($webp[$vp8x + 8]) & 0x0C, 'The EXIF flag is set, the XMP flag cleared.');
    $this->assertNotFalse(imagecreatefromstring($webp));

    // Cleaning a cleaned file changes nothing.
    $this->assertSame($png, $this->stripper->strip($png, 6));
    $this->assertSame($webp, $this->stripper->strip($webp, 6));
  }

  /**
   * Location-only removal keeps creator and rights data.
   */
  public function testStripLocationOnly(): void {
    $phone = TestImages::phoneJpeg(64, 48, 6);
    $clean = $this->stripper->strip($phone, 6, TRUE);
    $this->assertNotNull($clean);
    $report = $this->stripper->inspect($clean);
    $this->assertFalse($report->hasLocation());
    $this->assertSame(6, $report->orientation);
    $this->assertContains(MetadataReport::EXIF, $report->found);
    $this->assertContains(MetadataReport::IPTC, $report->found);
    $this->assertNotContains(MetadataReport::EXTRA_IMAGES, $report->found);
    $this->assertStringContainsString('Acme Cam 1', $clean, 'The camera make is kept.');
    $this->assertStringContainsString('Acme Newsroom.', $clean, 'The IPTC byline is kept.');
    $this->assertStringNotContainsString('GPSLatitude', $clean, 'The XMP location is removed.');
    $this->assertStringContainsString('Northwind Photo Desk', $clean, 'The XMP creator, in the same packet, is kept.');
    $this->assertContains(MetadataReport::XMP, $report->found);

    // Element-form GPS and IPTC location structures, beside rights and a
    // creator: only the location goes, and the packet keeps its size.
    $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
      . '<rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" exif:GPSAltitude=\'12/1\'>'
      . '<exif:GPSLatitude>0,30.0N</exif:GPSLatitude><exif:GPSLongitude>0,30.0E</exif:GPSLongitude><exif:GPSVersionID/>'
      . '<Iptc4xmpExt:LocationCreated><rdf:Bag><rdf:li><Iptc4xmpExt:City>Acmeville</Iptc4xmpExt:City></rdf:li></rdf:Bag></Iptc4xmpExt:LocationCreated>'
      . '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">© Northwind Photo Desk</rdf:li></rdf:Alt></dc:rights>'
      . '<dc:creator><rdf:Seq><rdf:li>Acme Photographer</rdf:li></rdf:Seq></dc:creator>'
      . '</rdf:Description></rdf:RDF></x:xmpmeta>';
    $segment = TestImages::segment(0xE1, "http://ns.adobe.com/xap/1.0/\x00" . $xmp);
    $jpeg = TestImages::withSegments(TestImages::jpeg(16, 16), [$segment]);
    $clean = (string) $this->stripper->strip($jpeg, 1, TRUE);
    $this->assertFalse($this->stripper->inspect($clean)->hasLocation());
    foreach (['GPS', 'LocationCreated', 'Acmeville'] as $gone) {
      $this->assertStringNotContainsString($gone, $clean, $gone);
    }
    foreach (['© Northwind Photo Desk', 'Acme Photographer', '<dc:rights>', '</rdf:Description>'] as $kept) {
      $this->assertStringContainsString($kept, $clean, $kept);
    }
    $this->assertSame(strlen($jpeg), strlen($clean), 'The packet keeps its size; nothing else changed.');
    $this->assertNotFalse(simplexml_load_string(substr($clean, (int) strpos($clean, '<x:xmpmeta'), strlen($xmp))), 'The packet is still XML.');

    $png = $this->stripper->strip(TestImages::phonePng(16, 16), 1, TRUE);
    $this->assertNotNull($png);
    $this->assertFalse($this->stripper->inspect($png)->hasLocation());
    $this->assertStringContainsString('Acme Studio', $png);
    $this->assertStringContainsString('Northwind Photo Desk', $png);
    $this->assertNotFalse(imagecreatefromstring($png), 'The rebuilt iTXt chunk has a valid CRC.');

    $webp = $this->stripper->strip(TestImages::phoneWebp(16, 16), 1, TRUE);
    $this->assertNotNull($webp);
    $this->assertFalse($this->stripper->inspect($webp)->hasLocation());
    $this->assertStringContainsString('Northwind Photo Desk', $webp);
    $vp8x = (int) strpos($webp, 'VP8X');
    $this->assertSame(0x0C, ord($webp[$vp8x + 8]) & 0x0C, 'EXIF and XMP are both kept and flagged.');
  }

  /**
   * Location-only removal finds vendor GPS forms and keeps textual places.
   *
   * DJI drones write drone-dji:GpsLatitude and a misspelt GpsLongtitude, and
   * their altitudes; mapping software adds Camera:GPS* and bare geo:lat. All
   * go, whatever their case. A town or a place name stays.
   */
  public function testLocationOnlyVendorForms(): void {
    $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
      . '<rdf:Description xmlns:drone-dji="http://www.dji.com/drone-dji/1.0/" xmlns:Camera="http://pix4d.com/camera/1.0/"'
      . ' xmlns:geo="http://www.w3.org/2003/01/geo/wgs84_pos#" xmlns:dc="http://purl.org/dc/elements/1.1/"'
      . ' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" xmlns:Iptc4xmpCore="http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/"'
      . ' drone-dji:GpsLatitude="45.1234567" drone-dji:GpsLongtitude="-93.7654321" drone-dji:AbsoluteAltitude="+312.45"'
      . ' drone-dji:RelativeAltitude="+60.10" drone-dji:FlightYawDegree="+10.50" Camera:GPSXYAccuracy="1.5"'
      . ' photoshop:City="Acmeville" Iptc4xmpCore:Location="Northwind harbour">'
      . '<geo:lat>45.12</geo:lat><geo:LONG>-93.76</geo:LONG><drone-dji:gpsSTATUS/>'
      . '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">© Northwind Aerial</rdf:li></rdf:Alt></dc:rights>'
      . '</rdf:Description></rdf:RDF></x:xmpmeta>';
    $jpeg = TestImages::withSegments(TestImages::jpeg(16, 16), [TestImages::segment(0xE1, "http://ns.adobe.com/xap/1.0/\x00" . $xmp)]);
    $this->assertTrue($this->stripper->inspect($jpeg)->hasLocation(), 'The drone XMP is seen as a location.');
    $clean = (string) $this->stripper->strip($jpeg, 1, TRUE);
    $this->assertFalse($this->stripper->inspect($clean)->hasLocation());
    foreach (['Gps', 'gps', 'Altitude', '45.12', '93.76', 'GPSXY', 'geo:lat', 'LONG>'] as $gone) {
      $this->assertStringNotContainsString($gone, $clean, $gone);
    }
    $kept_parts = [
      'FlightYawDegree',
      'photoshop:City="Acmeville"',
      'Iptc4xmpCore:Location="Northwind harbour"',
      '© Northwind Aerial',
      'xmlns:drone-dji',
    ];
    foreach ($kept_parts as $kept) {
      $this->assertStringContainsString($kept, $clean, $kept);
    }
    $this->assertSame(strlen($jpeg), strlen($clean));

    // Coordinates under a name nothing recognizes: the whole packet goes.
    $hidden = str_replace('photoshop:City="Acmeville"', 'photoshop:City="45.123456, -93.765432"', $xmp);
    $jpeg = TestImages::withSegments(TestImages::jpeg(16, 16), [TestImages::segment(0xE1, "http://ns.adobe.com/xap/1.0/\x00" . $hidden)]);
    $clean = (string) $this->stripper->strip($jpeg, 1, TRUE);
    $this->assertStringNotContainsString('45.123456', $clean);
    $this->assertStringNotContainsString('Northwind Aerial', $clean, 'The packet is dropped whole.');

    // Extended XMP, which can split a property across segments, and a UTF-16
    // packet are never edited: under location-only both are dropped.
    $extended = TestImages::segment(0xE1, "http://ns.adobe.com/xmp/extension/\x00" . str_repeat('A', 32) . pack('NN', 60, 0) . '<rdf:Description exif:GPSLatitude="45,7N"/>');
    $utf16 = TestImages::segment(0xE1, "http://ns.adobe.com/xap/1.0/\x00\xFF\xFE" . mb_convert_encoding(TestImages::xmp(TRUE), 'UTF-16LE', 'UTF-8'));
    foreach (['extended' => $extended, 'UTF-16' => $utf16] as $label => $segment) {
      $jpeg = TestImages::withSegments(TestImages::jpeg(16, 16), [$segment]);
      $this->assertTrue($this->stripper->inspect($jpeg)->hasLocation(), $label);
      $clean = (string) $this->stripper->strip($jpeg, 1, TRUE);
      $this->assertStringNotContainsString('http://ns.adobe.com/', $clean, $label);
      $this->assertFalse($this->stripper->inspect($clean)->hasLocation(), $label);
    }
  }

  /**
   * The value and name forms the reviews found getting past the safety net.
   *
   * From TestImages::xmpLocationForms(), which the browser test checks too.
   * Location elements with no prefix or a non-ASCII one, and values that are
   * one coordinate under a name with no GPS in it: decimal pairs (as floats
   * print them too) separated by a comma, a semicolon or whitespace however
   * indented, XMP's GPSCoordinate form, WKT, a bracketed pair, CDATA and a
   * line break written as a character reference; with re-check 6, an
   * altitude, hemisphere letters, degree signs and units, decimal commas
   * and JSON objects, and a crs prefix bound to another namespace. Each is
   * removed, or its packet dropped, in a JPEG, a PNG and a WebP. Windows
   * face rectangles, Camera Raw values (crs:ReferencePoint, in attributes,
   * elements and lists, under any prefix bound to Camera Raw's namespace),
   * MWG face areas, implausible pairs and triples, near-miss JSON objects,
   * version numbers, dates, document IDs, brush dabs, a crop, a place name,
   * free text and a pair inside longer text are not locations, and keep
   * their packet byte for byte; prose that gives a place is out of scope, as
   * the README says.
   */
  public function testLocationOnlyGapForms(): void {
    foreach (TestImages::xmpLocationForms() as $label => [$xmp, $located, $needle]) {
      foreach (TestImages::withXmp($xmp) as $format => $file) {
        $this->assertSame($located, $this->stripper->inspect($file)->hasLocation(), "$label $format: seen");
        $clean = (string) $this->stripper->strip($file, 1, TRUE);
        $this->assertFalse($this->stripper->inspect($clean)->hasLocation(), "$label $format: none left");
        if ($located) {
          $this->assertStringNotContainsString($needle, $clean, "$label $format");
        }
        else {
          $this->assertSame($file, $clean, "$label $format: kept as it was");
        }
      }
    }
    // A named element is edited out in place, so the rest of the packet stays.
    foreach (['an element with no prefix', 'a non-ASCII prefix'] as $label) {
      $png = TestImages::withXmp(TestImages::xmpLocationForms()[$label][0])['png'];
      $this->assertStringContainsString('Acme Studio', (string) $this->stripper->strip($png, 1, TRUE), $label);
    }
  }

  /**
   * XMP built to make a backtracking pattern stall is read in linear time.
   *
   * Each 256 KB run, in a JPEG, a PNG and a WebP, through the report, the
   * full clean and the location-only clean, with nothing near HANG_MS.
   */
  #[DataProvider('adversarialRunProvider')]
  public function testAdversarialXmpIsLinear(string $name): void {
    $run = TestImages::adversarialRuns()[$name];
    foreach (TestImages::withXmp($run) as $format => $file) {
      [$report, $ms] = self::timed(fn() => $this->stripper->inspect($file));
      $this->assertLessThan(self::HANG_MS, $ms, "$name $format: inspect");
      [$clean, $ms] = self::timed(fn() => $this->stripper->strip($file));
      $this->assertLessThan(self::HANG_MS, $ms, "$name $format: strip");
      $this->assertNotNull($clean);
      $this->assertStringNotContainsString(substr($run, 0, 64), $clean, "$name $format");
      [$located, $ms] = self::timed(fn() => $this->stripper->strip($file, 1, TRUE));
      $this->assertLessThan(self::HANG_MS, $ms, "$name $format: location-only");
      $this->assertNotNull($located);
      $this->assertFalse($this->stripper->inspect($located)->hasLocation(), "$name $format: location-only leaves none");
      $this->assertInstanceOf(MetadataReport::class, $report);
    }
  }

  /**
   * Runs a step and measures it.
   *
   * @return array{0: mixed, 1: float}
   *   What the step returned, and how long it took in milliseconds.
   */
  private static function timed(callable $step): array {
    $start = hrtime(TRUE);
    $result = $step();
    return [$result, (hrtime(TRUE) - $start) / 1e6];
  }

  /**
   * The adversarial runs, by name.
   *
   * @return array<string, array{string}>
   *   One case per run.
   */
  public static function adversarialRunProvider(): array {
    $cases = [];
    foreach (array_keys(TestImages::adversarialRuns()) as $name) {
      $cases[$name] = [$name];
    }
    return $cases;
  }

  /**
   * The reviewer's two files, and a packet over the scan limit.
   *
   * Five 64 KB XMP segments of word characters, which took 13 s in the
   * browser; and a packet over XMP_SCAN_LIMIT, which is not read at all: it
   * counts as a location, and location-only cleaning drops it.
   */
  public function testXmpScanLimit(): void {
    $five = TestImages::withXmp(substr(str_repeat('aZ_9', 82000), 0, 5 * 65000))['jpeg'];
    $start = hrtime(TRUE);
    $this->assertFalse($this->stripper->inspect($five)->hasLocation());
    $this->assertNotNull($this->stripper->strip($five, 1, TRUE));
    $this->assertLessThan(self::HANG_MS, (hrtime(TRUE) - $start) / 1e6);

    // A JPEG's XMP segment cannot be that large; a PNG or WebP chunk can.
    $over = TestImages::withXmp(str_repeat('a', MetadataStripper::XMP_SCAN_LIMIT + 1));
    unset($over['jpeg']);
    foreach ($over as $format => $file) {
      $this->assertTrue($this->stripper->inspect($file)->hasLocation(), $format);
      $clean = (string) $this->stripper->strip($file, 1, TRUE);
      $this->assertStringNotContainsString('aaaaaaaa', $clean, $format);
    }
    $under = TestImages::withXmp(str_repeat('a', MetadataStripper::XMP_SCAN_LIMIT - 64))['png'];
    $this->assertFalse($this->stripper->inspect($under)->hasLocation());
  }

  /**
   * Cleaning is checked with readers other than the module's own.
   *
   * PHP's EXIF reader, and the plain bytes of every marker the fixtures
   * carry: if the module's walker and its reader shared a blind spot, this
   * would still fail.
   */
  #[RequiresPhpExtension('exif')]
  public function testIndependentCrossCheck(): void {
    $phone = TestImages::phoneJpeg(64, 48, 6);
    $before = $this->readExif($phone);
    $this->assertIsArray($before);
    $this->assertArrayHasKey('GPSLatitude', $before, 'The fixture is read as having GPS.');

    $cleaned = [
      'jpeg' => $this->stripper->strip($phone, 6),
      'png' => $this->stripper->strip(TestImages::phonePng(16, 16)),
      'webp' => $this->stripper->strip(TestImages::phoneWebp(16, 16)),
    ];
    foreach ($cleaned as $format => $clean) {
      $this->assertIsString($clean, $format);
      foreach (['Acme', 'Northwind', 'GPS', 'http://ns.adobe.com/', 'Photoshop 3.0', 'tEXt', 'iTXt', 'tIME', 'XMP '] as $marker) {
        $this->assertStringNotContainsString($marker, $clean, "$format: $marker");
      }
    }
    $after = $this->readExif((string) $cleaned['jpeg']);
    $this->assertIsArray($after);
    $this->assertArrayNotHasKey('GPSLatitude', $after);
    $this->assertArrayNotHasKey('Make', $after);
    $this->assertSame(6, $after['Orientation'] ?? NULL, 'Only the orientation is left.');
  }

  /**
   * Reads EXIF with PHP's own reader.
   *
   * @return array<string, mixed>|false
   *   What exif_read_data() returns.
   */
  private function readExif(string $jpeg): array|false {
    $path = (string) tempnam(sys_get_temp_dir(), 'csm');
    file_put_contents($path, $jpeg);
    try {
      return @exif_read_data($path);
    }
    finally {
      unlink($path);
    }
  }

  /**
   * A file cut short after its header is still cleaned.
   *
   * Everything that can hold metadata comes first, so the walked part is
   * cleaned and the rest kept as it is. Measured on a phone photo with its
   * end-of-image marker, or its last kilobyte, missing: core, GD and browsers
   * still show such files, and before this they were stored with GPS.
   */
  #[DataProvider('providerCutShort')]
  public function testCutShortIsCleaned(string $bytes, bool $decodes): void {
    $report = $this->stripper->inspect($bytes);
    $this->assertFalse($report->wellFormed);
    $this->assertTrue($report->headerComplete);
    $this->assertFalse($report->needsReencode());
    $this->assertTrue($report->canStripLosslessly());
    $clean = $this->stripper->strip($bytes);
    $this->assertNotNull($clean);
    foreach (['Acme', 'Northwind', 'GPS', 'Exif'] as $marker) {
      $this->assertStringNotContainsString($marker, $clean, $marker);
    }
    if ($decodes) {
      $this->assertNotFalse(@getimagesizefromstring($clean));
    }
  }

  /**
   * Files cut short or damaged after their header.
   *
   * @return array<string, array{string, bool}>
   *   Cases: the file, and whether it still decodes.
   */
  public static function providerCutShort(): array {
    // The phone fixture ends with a 10-byte trailer image after its EOI.
    $jpeg = substr(TestImages::phoneJpeg(640, 480), 0, -10);
    $png = TestImages::phonePng(16, 16);
    $webp = TestImages::phoneWebp(16, 16);
    $idat = (int) strpos($png, 'IDAT') - 4;
    return [
      'jpeg without its end-of-image marker' => [substr($jpeg, 0, -2), TRUE],
      'jpeg missing its last kilobyte' => [substr($jpeg, 0, -1024), TRUE],
      'jpeg truncated in the scan' => [substr($jpeg, 0, (int) strrpos($jpeg, "\xFF\xDA") + 30), TRUE],
      'jpeg with garbage after the scan' => [substr($jpeg, 0, -2) . "\xFF\xD0\x00garbage", TRUE],
      'png without IEND' => [substr($png, 0, -12), FALSE],
      'png with a fragment instead of IEND' => [substr($png, 0, -6), FALSE],
      'png with a bogus IDAT length' => [
        substr($png, 0, $idat) . pack('N', 0x7FFFFFF0) . substr($png, $idat + 4),
        FALSE,
      ],
      'webp chunk overruns' => [substr($webp, 0, 12) . 'VP8X' . pack('V', 1000000) . 'x', FALSE],
    ];
  }

  /**
   * A file whose metadata section cannot be walked is never "cleaned".
   *
   * The stripper refuses it, and for JPEG, PNG and WebP the report asks for
   * a re-encode instead, so nothing is accepted silently with GPS in it.
   */
  #[DataProvider('providerNotWalkable')]
  public function testNotWalkable(string $bytes, bool $needs_reencode): void {
    $report = $this->stripper->inspect($bytes);
    $this->assertFalse($report->canStripLosslessly());
    $this->assertSame($needs_reencode, $report->needsReencode());
    $this->assertNull($this->stripper->strip($bytes));
  }

  /**
   * Files whose metadata section cannot be walked.
   *
   * @return array<string, array{string, bool}>
   *   Cases: the file, and whether a re-encode is asked for.
   */
  public static function providerNotWalkable(): array {
    $jpeg = TestImages::phoneJpeg(16, 16);
    // No embedded thumbnail, so the last end-of-image marker is the image's.
    $plain = TestImages::withSegments(TestImages::jpeg(16, 16), [TestImages::exifSegment(TestImages::exif())]);
    $png = TestImages::phonePng(16, 16);
    $webp = TestImages::phoneWebp(16, 16);
    $idat = (int) strpos($png, 'IDAT') - 4;
    $vp8 = (int) strpos($webp, 'VP8 ');
    return [
      'jpeg truncated in a segment' => [substr($jpeg, 0, 40), TRUE],
      'jpeg segment length overruns' => ["\xFF\xD8\xFF\xE1\xFF\xFFExif", TRUE],
      'jpeg segment length below two' => ["\xFF\xD8\xFF\xE1\x00\x01", TRUE],
      'jpeg garbage between segments' => ["\xFF\xD8\xFF\xE0\x00\x04ab\x00\x00\x00", TRUE],
      'jpeg padding before SOF' => [substr($jpeg, 0, 20) . "\x00\x00" . substr($jpeg, 20), TRUE],
      'jpeg damaged after the scan, with EXIF beyond' => [
        substr($plain, 0, (int) strrpos($plain, "\xFF\xD9")) . "\xFF\xC4\xFF\xFF" . TestImages::exifSegment(TestImages::exif()),
        TRUE,
      ],
      'png bogus IDAT length hiding a text chunk' => [
        substr($png, 0, $idat) . pack('N', 0x7FFFFFF0) . substr($png, $idat + 4, -12) . TestImages::pngChunk('tEXt', "GPS\x00here") . substr($png, -12),
        TRUE,
      ],
      'webp bitstream overrun hiding EXIF' => [
        substr($webp, 0, $vp8 + 4) . pack('V', 0x7FFFFFF0) . substr($webp, $vp8 + 8),
        TRUE,
      ],
      'gif' => [TestImages::animatedGif(8, 8), FALSE],
      'heic' => [TestImages::heicGrid(), FALSE],
      'text' => ['hello', FALSE],
    ];
  }

  /**
   * Metadata is carried into a re-encoded JPEG with the orientation reset.
   */
  public function testCopyJpegMetadata(): void {
    $phone = TestImages::withSegments(TestImages::jpeg(32, 16), [
      TestImages::exifSegment(TestImages::exif(6, TRUE)),
      TestImages::xmpSegment(FALSE, 6),
      TestImages::iptcSegment(),
    ]);
    $encoded = TestImages::jpeg(16, 32);
    $copied = MetadataStripper::copyJpegMetadata($phone, $encoded);
    $report = $this->stripper->inspect($copied);
    $this->assertSame(1, $report->orientation);
    $this->assertContains(MetadataReport::EXIF, $report->found);
    $this->assertContains(MetadataReport::XMP, $report->found);
    $this->assertContains(MetadataReport::IPTC, $report->found);
    $this->assertStringContainsString('tiff:Orientation="1"', $copied);
    $this->assertStringNotContainsString('tiff:Orientation="6"', $copied);
    $this->assertNotFalse(imagecreatefromstring($copied));

    // An orientation the toolkit could not apply is declared instead.
    $this->assertSame(7, $this->stripper->inspect(MetadataStripper::copyJpegMetadata($phone, $encoded, 7))->orientation);
    // Nothing to copy, or not a JPEG: unchanged.
    $this->assertSame($encoded, MetadataStripper::copyJpegMetadata(TestImages::jpeg(8, 8), $encoded));

    // Only an RGB color profile is carried onto the toolkit's RGB pixels.
    $rgb = TestImages::withSegments(TestImages::jpeg(8, 8), [TestImages::iccSegment()]);
    $this->assertStringContainsString("ICC_PROFILE\x00", MetadataStripper::copyIccProfile($rgb, $encoded));
    foreach (['CMYK', 'GRAY'] as $space) {
      $other = TestImages::withSegments(TestImages::jpeg(8, 8), [TestImages::iccSegment($space)]);
      $this->assertSame($encoded, MetadataStripper::copyIccProfile($other, $encoded), $space);
    }
    $this->assertSame($encoded, MetadataStripper::copyJpegMetadata(TestImages::png(8, 8), $encoded));
  }

  /**
   * EXIF with absurd IFD counts and offsets is read safely.
   */
  public function testHostileExif(): void {
    $tiffs = [
      "MM\x00\x2A" . pack('N', 8) . pack('n', 0xFFFF),
      "MM\x00\x2A" . pack('N', 0xFFFFFFF0),
      "MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x8825, 4, 1) . pack('N', 0xFFFFFF00) . pack('N', 0),
      "II\x2B\x00" . pack('V', 8),
      'MM',
    ];
    foreach ($tiffs as $index => $tiff) {
      $jpeg = TestImages::withSegments(TestImages::jpeg(8, 8), [TestImages::exifSegment($tiff)]);
      $report = $this->stripper->inspect($jpeg);
      $this->assertTrue($report->wellFormed, "Case $index");
      $this->assertSame(1, $report->orientation, "Case $index");
      $clean = $this->stripper->strip($jpeg);
      $this->assertNotNull($clean, "Case $index");
      $this->assertStringNotContainsString('Exif', $clean, "Case $index");
    }
  }

  /**
   * PNG and WebP chunks that are not needed to show the picture are dropped.
   *
   * Content Credentials (C2PA) travel in PNG's caBX and WebP's C2PA chunks
   * and can carry the camera's GPS position; older ImageMagick wrote EXIF to
   * a PNG exIf or zxIf chunk; vendors add private chunks of their own. A
   * chunk this cannot read is never copied. The color, transparency and
   * density chunks are kept.
   */
  public function testUnknownChunksAreDropped(): void {
    $credentials = TestImages::contentCredentials();
    $plain = TestImages::png(16, 16, TRUE);
    $png = TestImages::pngWithChunks($plain, [
      TestImages::pngChunk('gAMA', pack('N', 45455)),
      TestImages::pngChunk('bKGD', pack('nnn', 255, 255, 255)),
      TestImages::pngChunk('caBX', $credentials),
      TestImages::pngChunk('exIf', TestImages::exif(1, TRUE)),
      TestImages::pngChunk('zxIf', "\x00" . (string) gzcompress(TestImages::exif(1, TRUE))),
      TestImages::pngChunk('prVt', 'Acme private notes'),
    ]);
    $clean = (string) $this->stripper->strip($png);
    foreach (['caBX', 'exIf', 'zxIf', 'prVt', 'GPS', 'Acme'] as $gone) {
      $this->assertStringNotContainsString($gone, $clean, $gone);
    }
    $this->assertContains(MetadataReport::OTHER, $this->stripper->inspect($png)->found);
    $this->assertSame(TestImages::pngWithChunks($plain, [
      TestImages::pngChunk('gAMA', pack('N', 45455)),
      TestImages::pngChunk('bKGD', pack('nnn', 255, 255, 255)),
    ]), $clean, 'Only the unknown chunks were removed.');
    $this->assertSame([], $this->stripper->inspect($clean)->found);
    // Location-only cleaning cannot read them either, so it drops them too.
    $located = (string) $this->stripper->strip($png, 1, TRUE);
    $this->assertStringNotContainsString('GPS', $located);
    $this->assertNotFalse(imagecreatefromstring($located));

    $webp = TestImages::webpWithChunks(TestImages::phoneWebp(16, 16), [
      'C2PA' => $credentials,
      'prVt' => 'Acme private notes',
    ]);
    $this->assertNotFalse(imagecreatefromstring($webp), 'The fixture decodes.');
    $clean = (string) $this->stripper->strip($webp);
    foreach (['C2PA', 'prVt', 'GPS', 'Acme'] as $gone) {
      $this->assertStringNotContainsString($gone, $clean, $gone);
    }
    $this->assertSame([], $this->stripper->inspect($clean)->found);
    $this->assertSame($this->stripper->strip(TestImages::phoneWebp(16, 16)), $clean);
    $this->assertStringNotContainsString('GPS', (string) $this->stripper->strip($webp, 1, TRUE));

    // In JPEG, Content Credentials sit in APP11. Full removal drops every
    // APPn segment already; location-only removal keeps the camera's own
    // segments but not this one, whose location it cannot edit.
    $jpeg = TestImages::withSegments(TestImages::jpeg(16, 16), [
      TestImages::exifSegment(TestImages::exif(1, FALSE)),
      TestImages::segment(0xEB, "JP\x00\x00\x00\x00\x00\x01" . $credentials),
    ]);
    $located = (string) $this->stripper->strip($jpeg, 1, TRUE);
    $this->assertStringNotContainsString('GPS', $located);
    $this->assertStringContainsString('Acme Cam 1', $located, 'The EXIF block is kept.');
    $this->assertNotFalse(imagecreatefromstring($located));
  }

  /**
   * The thumbnail a JFIF header can carry goes; the header stays.
   */
  public function testJfifThumbnailIsDropped(): void {
    $jpeg = TestImages::jfifThumbnailJpeg(16, 16);
    $this->assertNotFalse(imagecreatefromstring($jpeg), 'The fixture decodes.');
    $clean = (string) $this->stripper->strip($jpeg);
    $this->assertStringNotContainsString('Acme!!', $clean);
    $this->assertContains(MetadataReport::THUMBNAIL, $this->stripper->inspect($jpeg)->found);
    $this->assertSame("\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00", substr($clean, 0, 20), 'The header says there is no thumbnail.');
    $this->assertSame([], $this->stripper->inspect($clean)->found);
    $this->assertNotFalse(imagecreatefromstring($clean));
  }

  /**
   * EXIF stored as an ImageMagick raw profile counts as a location.
   *
   * It cannot be edited in place, so location-only cleaning drops the chunk;
   * other text, such as a comment, stays.
   */
  public function testRawProfilesAreLocations(): void {
    foreach ([FALSE, TRUE] as $compressed) {
      $png = TestImages::rawProfilePng(16, 16, $compressed);
      $clean = (string) $this->stripper->strip($png, 1, TRUE);
      $this->assertStringNotContainsString('Raw profile type exif', $clean, $compressed ? 'zTXt' : 'tEXt');
      $this->assertTrue($this->stripper->inspect($png)->hasLocation(), $compressed ? 'zTXt' : 'tEXt');
      $this->assertStringContainsString('Acme Studio', $clean);
      $this->assertFalse($this->stripper->inspect($clean)->hasLocation());
      $this->assertNotFalse(imagecreatefromstring($clean));
    }
  }

  /**
   * Location-only cleaning finds coordinates wherever readers find them.
   *
   * Each carrier holds the fixtures' coordinates outside the places the
   * first release looked: the file counted as having no location, so the
   * audit's --location-only skipped it, and cleaning it kept them. A block
   * that cannot be edited goes whole; everything else stays.
   */
  #[DataProvider('providerLocationCarriers')]
  public function testLocationOnlyFindsEveryCarrier(string $name): void {
    $bytes = TestImages::locationCarriers()[$name];
    $this->assertNotFalse(imagecreatefromstring($bytes), 'The fixture decodes.');
    $this->assertTrue($this->stripper->inspect($bytes)->hasLocation(), 'Counted as a location.');

    $clean = $this->stripper->strip($bytes, 1, TRUE);
    $this->assertNotNull($clean);
    $this->assertFalse($this->stripper->inspect($clean)->hasLocation());
    foreach (['GPSLatitude', bin2hex('GPSLatitude'), pack('N6', 0, 1, 30, 1, 0, 1), "XML:com.adobe.xmp\x00\x00"] as $gone) {
      $this->assertStringNotContainsString($gone, $clean);
    }
    $this->assertNotFalse(imagecreatefromstring($clean), 'The cleaned file decodes.');
    // What is not in the same block as the coordinates stays.
    $kept = match (TRUE) {
      str_starts_with($name, 'png') => 'Acme Studio',
      str_contains($name, 'photoshop') || str_starts_with($name, 'webp') => NULL,
      default => 'Acme Newsroom.',
    };
    if ($kept !== NULL) {
      $this->assertStringContainsString($kept, $clean);
    }

    // Full removal was already complete, and still is.
    $this->assertSame([], $this->stripper->inspect((string) $this->stripper->strip($bytes))->found);
  }

  /**
   * Names of the location carriers.
   *
   * @return array<string, array{string}>
   *   One case per carrier.
   */
  public static function providerLocationCarriers(): array {
    $names = array_keys(TestImages::locationCarriers());
    return array_combine($names, array_map(static fn(string $name): array => [$name], $names));
  }

  /**
   * A GIF whose frames are too far apart to count is never taken as still.
   *
   * Browsers skip any number of extension blocks between frames, so this
   * GIF plays. The walk stops after MAX_GIF_BLOCKS blocks; stopping there
   * used to report one frame, and the server would then decode it and keep
   * only that frame.
   */
  public function testGifBeyondTheBlockLimitCountsAsAnimated(): void {
    $gif = TestImages::animatedGif(8, 8);
    $this->assertTrue($this->stripper->inspect($gif)->animated);
    $second = (int) strpos($gif, "\x21\xF9\x04", (int) strpos($gif, "\x2C"));
    // Empty comment extensions: introducer, label, block terminator.
    $padded = substr($gif, 0, $second) . str_repeat("\x21\xFE\x00", 100001) . substr($gif, $second);
    $this->assertTrue($this->stripper->inspect($padded)->animated);
  }

  /**
   * A large JPEG is processed in linear time.
   */
  public function testLargeJpegIsFast(): void {
    $jpeg = TestImages::phoneJpeg(3000, 2000, 1, 95);
    $start = hrtime(TRUE);
    $clean = $this->stripper->strip($jpeg);
    $ms = (hrtime(TRUE) - $start) / 1e6;
    $this->assertNotNull($clean);
    // Typically about 15 ms for a 2-3 MB file.
    $this->assertLessThan(self::HANG_MS, $ms);
  }

}
