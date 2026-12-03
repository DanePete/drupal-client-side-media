<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media;

/**
 * Builds test images at test time.
 *
 * Pixels come from GD; metadata blocks are built here byte by byte, with
 * made-up values (a camera called "Acme Cam 1", coordinates at 0.5, 0.5), so
 * no real photo or real location is ever part of the test suite.
 */
final class TestImages {

  /**
   * Made-up GPS coordinates, in degrees, used in every fixture.
   */
  public const LATITUDE = 0.5;
  public const LONGITUDE = 0.5;

  /**
   * Draws a test picture: four colored quadrants and a gradient band.
   *
   * The quadrants make orientation testable (red is top left once upright),
   * and the gradient keeps JPEG sizes realistic.
   */
  public static function canvas(int $width, int $height, bool $alpha = FALSE): \GdImage {
    $image = imagecreatetruecolor(max(1, $width), max(1, $height));
    assert($image instanceof \GdImage);
    if ($alpha) {
      imagealphablending($image, FALSE);
      imagesavealpha($image, TRUE);
      imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    }
    $colors = [
      [220, 30, 30],
      [30, 160, 40],
      [30, 60, 200],
      [240, 200, 30],
    ];
    $half_w = intdiv($width, 2);
    $half_h = intdiv($height, 2);
    foreach ($colors as $i => [$r, $g, $b]) {
      $x = ($i % 2) * $half_w;
      $y = intdiv($i, 2) * $half_h;
      $color = $alpha ? imagecolorallocatealpha($image, $r, $g, $b, $i === 3 ? 127 : 0) : imagecolorallocate($image, $r, $g, $b);
      imagefilledrectangle($image, $x, $y, $x + $half_w - 1, $y + $half_h - 1, (int) $color);
    }
    // A noisy band, so the encoder has detail to keep.
    $band_top = intdiv($height, 2) - max(1, intdiv($height, 20));
    $band_bottom = intdiv($height, 2) + max(1, intdiv($height, 20));
    mt_srand(42);
    for ($y = $band_top; $y < $band_bottom; $y += 2) {
      for ($x = 0; $x < $width; $x += 2) {
        $shade = ($x * 255) / max(1, $width - 1);
        $noise = mt_rand(-24, 24);
        imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, (int) imagecolorallocate($image, (int) max(0, min(255, $shade + $noise)), (int) max(0, min(255, 128 + $noise)), (int) max(0, min(255, 255 - $shade))));
      }
    }
    return $image;
  }

  /**
   * A photo-sized measurement sample, as a JPEG at quality 92.
   *
   * Synthetic and deterministic, so the byte and fidelity figures in the
   * reports can be regenerated anywhere: 'detailed' is fine random texture
   * over the four quadrants, the hard case for an encoder; 'smooth' is a
   * radial gradient, where banding shows first.
   *
   * @param string $kind
   *   The kind: 'detailed' or 'smooth'.
   * @param int $width
   *   The width.
   * @param int $height
   *   The height.
   */
  public static function sample(string $kind, int $width = 4032, int $height = 3024): string {
    mt_srand(7);
    if ($kind === 'detailed') {
      // Hard edges at every scale over the quadrants and their gradient band:
      // overlapping shapes from the size of a leaf to the size of a car.
      $image = self::canvas($width, $height);
      for ($i = 0; $i < 3000; $i++) {
        $size = (int) (4 + 400 * (mt_rand(0, 1000) / 1000) ** 3);
        $color = (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        $x = mt_rand(0, $width - 1);
        $y = mt_rand(0, $height - 1);
        if ($i % 2) {
          imagefilledellipse($image, $x, $y, $size, (int) ($size * 0.7), $color);
        }
        else {
          imagefilledrectangle($image, $x, $y, $x + $size, $y + intdiv($size, 3), $color);
        }
      }
    }
    elseif ($kind === 'noise') {
      // Random 2 x 2 blocks at a quarter of the size, scaled up smoothly: a
      // stress case with no structure an encoder can use.
      $small = self::canvas(intdiv($width, 4), intdiv($height, 4));
      for ($y = 0; $y < intdiv($height, 4); $y += 2) {
        for ($x = 0; $x < intdiv($width, 4); $x += 2) {
          $rgb = imagecolorat($small, $x, $y);
          $noise = mt_rand(-40, 40);
          $color = (int) imagecolorallocate($small, max(0, min(255, (($rgb >> 16) & 255) + $noise)), max(0, min(255, (($rgb >> 8) & 255) + mt_rand(-40, 40))), max(0, min(255, ($rgb & 255) - $noise)));
          imagefilledrectangle($small, $x, $y, $x + 1, $y + 1, $color);
        }
      }
      $image = imagescale($small, $width, $height, IMG_BICUBIC);
      assert($image instanceof \GdImage);
    }
    else {
      $image = imagecreatetruecolor(max(1, $width), max(1, $height));
      assert($image instanceof \GdImage);
      $steps = 400;
      $radius = (int) ceil(hypot($width, $height));
      for ($i = 0; $i < $steps; $i++) {
        $t = $i / ($steps - 1);
        $color = (int) imagecolorallocate($image, (int) (30 + 200 * $t), (int) (60 + 120 * $t), (int) (200 - 150 * $t));
        $r = (int) ($radius * (1 - $t));
        imagefilledellipse($image, intdiv($width, 3), intdiv($height, 3), max(1, $r), max(1, $r), $color);
      }
    }
    ob_start();
    imagejpeg($image, NULL, 92);
    return (string) ob_get_clean();
  }

  /**
   * A baseline JPEG from GD.
   */
  public static function jpeg(int $width, int $height, int $quality = 92): string {
    ob_start();
    imagejpeg(self::canvas($width, $height), NULL, $quality);
    return (string) ob_get_clean();
  }

  /**
   * A PNG from GD.
   */
  public static function png(int $width, int $height, bool $alpha = FALSE): string {
    ob_start();
    imagepng(self::canvas($width, $height, $alpha));
    return (string) ob_get_clean();
  }

  /**
   * A lossy WebP from GD.
   */
  public static function webp(int $width, int $height): string {
    ob_start();
    imagewebp(self::canvas($width, $height), NULL, 80);
    return (string) ob_get_clean();
  }

  /**
   * A two-frame animated GIF: GD's single frame, repeated.
   */
  public static function animatedGif(int $width, int $height): string {
    $image = imagecreate(max(1, $width), max(1, $height));
    assert($image instanceof \GdImage);
    imagecolorallocate($image, 200, 40, 40);
    imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height - 1, (int) imagecolorallocate($image, 40, 40, 200));
    ob_start();
    imagegif($image);
    $gif = (string) ob_get_clean();
    $pos = 13;
    if (ord($gif[10]) & 0x80) {
      $pos += 3 * (2 ** ((ord($gif[10]) & 0x07) + 1));
    }
    // Skip extensions to the image descriptor.
    while ($gif[$pos] === "\x21") {
      $pos += 2;
      while (ord($gif[$pos]) !== 0) {
        $pos += ord($gif[$pos]) + 1;
      }
      $pos++;
    }
    $start = $pos;
    $end = strrpos($gif, "\x3B");
    $frame = substr($gif, $start, (int) $end - $start);
    $delay = "\x21\xF9\x04\x00\x0A\x00\x00\x00";
    $loop = "\x21\xFF\x0B" . 'NETSCAPE2.0' . "\x03\x01\x00\x00\x00";
    return substr($gif, 0, $start) . $loop . $delay . $frame . $delay . $frame . "\x3B";
  }

  /**
   * TIFF-structured EXIF: camera make, orientation, optional GPS and thumbnail.
   *
   * @param int $orientation
   *   The orientation tag value, 1 to 8.
   * @param bool $gps
   *   Whether to include a GPS IFD with latitude and longitude.
   * @param bool $thumbnail
   *   Whether to include an IFD1 thumbnail.
   * @param bool $little_endian
   *   Whether to write Intel ('II') byte order.
   */
  public static function exif(int $orientation = 1, bool $gps = TRUE, bool $thumbnail = FALSE, bool $little_endian = FALSE): string {
    $u16 = static fn(int $v): string => pack($little_endian ? 'v' : 'n', $v);
    $u32 = static fn(int $v): string => pack($little_endian ? 'V' : 'N', $v);
    $entry = static fn(int $tag, int $type, int $count, string $value): string => $u16($tag) . $u16($type) . $u32($count) . str_pad($value, 4, "\x00");

    $make = "Acme Cam 1\x00";
    $ifd0_count = 2 + ($gps ? 1 : 0);
    $ifd0_size = 2 + $ifd0_count * 12 + 4;
    $make_at = 8 + $ifd0_size;
    $gps_at = $make_at + strlen($make);
    $gps_count = 5;
    $gps_size = 2 + $gps_count * 12 + 4;
    $rationals_at = $gps_at + $gps_size;
    $after_gps = $gps ? $rationals_at + 48 : $gps_at;

    $thumb = $thumbnail ? self::jpeg(16, 12, 50) : '';
    $ifd1_at = $after_gps;
    $ifd1_size = 2 + 2 * 12 + 4;
    $thumb_at = $ifd1_at + $ifd1_size;

    $ifd0 = $u16($ifd0_count)
      . $entry(0x010F, 2, strlen($make), $u32($make_at))
      . $entry(0x0112, 3, 1, $u16($orientation))
      . ($gps ? $entry(0x8825, 4, 1, $u32($gps_at)) : '')
      . $u32($thumbnail ? $ifd1_at : 0);

    $data = $make;
    if ($gps) {
      $rational = static fn(float $degrees): string => $u32((int) $degrees) . $u32(1) . $u32((int) round(($degrees - (int) $degrees) * 60)) . $u32(1) . $u32(0) . $u32(1);
      $data .= $u16($gps_count)
        . $entry(0x0000, 1, 4, "\x02\x03\x00\x00")
        . $entry(0x0001, 2, 2, "N\x00")
        . $entry(0x0002, 5, 3, $u32($rationals_at))
        . $entry(0x0003, 2, 2, "E\x00")
        . $entry(0x0004, 5, 3, $u32($rationals_at + 24))
        . $u32(0)
        . $rational(self::LATITUDE)
        . $rational(self::LONGITUDE);
    }
    if ($thumbnail) {
      $data .= $u16(2)
        . $entry(0x0201, 4, 1, $u32($thumb_at))
        . $entry(0x0202, 4, 1, $u32(strlen($thumb)))
        . $u32(0)
        . $thumb;
    }
    return ($little_endian ? "II\x2A\x00" : "MM\x00\x2A") . $u32(8) . $ifd0 . $data;
  }

  /**
   * A JPEG segment.
   */
  public static function segment(int $marker, string $payload): string {
    return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
  }

  /**
   * An APP1 EXIF segment.
   */
  public static function exifSegment(string $tiff): string {
    return self::segment(0xE1, "Exif\x00\x00" . $tiff);
  }

  /**
   * An XMP packet, optionally with a location.
   */
  public static function xmp(bool $gps = TRUE, int $orientation = 0): string {
    $location = $gps ? ' exif:GPSLatitude="0,30.0N" exif:GPSLongitude="0,30.0E"' : '';
    $turn = $orientation ? ' tiff:Orientation="' . $orientation . '"' : '';
    return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
      . '<rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:tiff="http://ns.adobe.com/tiff/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/"' . $location . $turn . '>'
      . '<dc:creator>Northwind Photo Desk – ©</dc:creator></rdf:Description></rdf:RDF></x:xmpmeta>';
  }

  /**
   * An APP1 XMP segment.
   */
  public static function xmpSegment(bool $gps = TRUE, int $orientation = 0): string {
    return self::segment(0xE1, "http://ns.adobe.com/xap/1.0/\x00" . self::xmp($gps, $orientation));
  }

  /**
   * An APP13 Photoshop/IPTC segment with a made-up byline.
   */
  public static function iptcSegment(): string {
    $iptc = "\x1C\x02\x50" . pack('n', 14) . 'Acme Newsroom.';
    return self::segment(0xED, "Photoshop 3.0\x00" . '8BIM' . "\x04\x04\x00\x00" . pack('N', strlen($iptc)) . $iptc);
  }

  /**
   * A fake but well-formed ICC profile segment, which must be kept.
   *
   * @param string $color_space
   *   The profile's four-character color space, such as 'RGB ' or 'CMYK'.
   */
  public static function iccSegment(string $color_space = 'RGB '): string {
    // A profile header: size, CMM, version, class, color space, PCS, date,
    // the 'acsp' signature, then padding to 128 bytes, and no tags.
    $header = pack('N', 132) . 'none' . "\x04\x40\x00\x00" . 'mntr' . $color_space . 'XYZ ' . str_repeat("\x00", 12) . 'acsp';
    $profile = str_pad($header, 128, "\x11") . pack('N', 0);
    return self::segment(0xE2, "ICC_PROFILE\x00\x01\x01" . $profile);
  }

  /**
   * Inserts segments after a JPEG's SOI and JFIF header.
   *
   * @param string $jpeg
   *   The JPEG.
   * @param list<string> $segments
   *   The segments.
   */
  public static function withSegments(string $jpeg, array $segments): string {
    $at = 2;
    if (substr($jpeg, 2, 2) === "\xFF\xE0") {
      $at = 4 + (ord($jpeg[4]) << 8 | ord($jpeg[5]));
    }
    return substr($jpeg, 0, $at) . implode('', $segments) . substr($jpeg, $at);
  }

  /**
   * A JPEG carrying everything a phone camera adds.
   */
  public static function phoneJpeg(int $width, int $height, int $orientation = 1, int $quality = 92): string {
    return self::withSegments(self::jpeg($width, $height, $quality), [
      self::exifSegment(self::exif($orientation, TRUE, TRUE)),
      self::xmpSegment(TRUE),
      self::iptcSegment(),
      self::iccSegment(),
      self::segment(0xFE, 'Made with Acme Cam 1'),
    ]) . "\xFF\xD8\xFF\xE1\x00\x04ZZ\xFF\xD9";
  }

  /**
   * A PNG chunk with its CRC.
   */
  public static function pngChunk(string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
  }

  /**
   * Inserts chunks into a PNG before its first IDAT.
   *
   * @param string $png
   *   The PNG.
   * @param list<string> $chunks
   *   Chunks from pngChunk().
   */
  public static function pngWithChunks(string $png, array $chunks): string {
    $at = strpos($png, 'IDAT');
    assert($at !== FALSE);
    $at -= 4;
    return substr($png, 0, $at) . implode('', $chunks) . substr($png, $at);
  }

  /**
   * A PNG with text, EXIF (with GPS) and XMP chunks.
   */
  public static function phonePng(int $width, int $height, bool $alpha = FALSE, int $orientation = 1): string {
    return self::pngWithChunks(self::png($width, $height, $alpha), [
      self::pngChunk('tEXt', "Author\x00Acme Studio"),
      self::pngChunk('eXIf', self::exif($orientation, TRUE)),
      self::pngChunk('iTXt', "XML:com.adobe.xmp\x00\x00\x00\x00\x00" . self::xmp(TRUE)),
      self::pngChunk('tIME', "\x07\xEA\x01\x01\x00\x00\x00"),
    ]);
  }

  /**
   * A WebP in the extended format, with EXIF (with GPS) and XMP chunks.
   */
  public static function phoneWebp(int $width, int $height, int $orientation = 1): string {
    $simple = self::webp($width, $height);
    $body = substr($simple, 12);
    $chunk = static fn(string $type, string $data): string => $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\x00" : '');
    $w = $width - 1;
    $h = $height - 1;
    $vp8x = $chunk('VP8X', chr(0x08 | 0x04) . "\x00\x00\x00" . substr(pack('V', $w), 0, 3) . substr(pack('V', $h), 0, 3));
    $extended = $vp8x . $body . $chunk('EXIF', self::exif($orientation, TRUE)) . $chunk('XMP ', self::xmp(TRUE));
    return 'RIFF' . pack('V', 4 + strlen($extended)) . 'WEBP' . $extended;
  }

  /**
   * A two-frame animated WebP, each frame GD's still picture.
   */
  public static function animatedWebp(int $width, int $height): string {
    $bitstream = substr(self::webp($width, $height), 12);
    $chunk = static fn(string $type, string $data): string => $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\x00" : '');
    $u24 = static fn(int $v): string => substr(pack('V', $v), 0, 3);
    $vp8x = $chunk('VP8X', chr(0x02) . "\x00\x00\x00" . $u24($width - 1) . $u24($height - 1));
    $anim = $chunk('ANIM', "\xFF\xFF\xFF\xFF" . pack('v', 0));
    $frame = $chunk('ANMF', $u24(0) . $u24(0) . $u24($width - 1) . $u24($height - 1) . $u24(100) . "\x00" . $bitstream);
    $extended = $vp8x . $anim . $frame . $frame;
    return 'RIFF' . pack('V', 4 + strlen($extended)) . 'WEBP' . $extended;
  }

  /**
   * A crafted HEIF container of a shape that stalled the reader.
   *
   * 'iloc': items whose extent records take no bytes (all field sizes 0,
   * which the format allows), each claiming 65,535 extents: 8 bytes of file
   * bought 65,535 objects. 'iref': many reference boxes from the same item,
   * which the old reader joined quadratically. 'exif' and 'grid', from the
   * re-review: overlapping extents that copy the file hundreds of times.
   *
   * @param string $shape
   *   The shape: 'iloc', 'iref', 'exif', 'grid', 'auxc', 'auxl', 'fanout',
   *   'distinct', 'manytiles' or 'transforms'.
   * @param int $count
   *   Items for 'iloc', reference boxes for 'iref', EXIF items for 'exif',
   *   tiles per side for 'grid', runs of 255 associations for 'auxc' and
   *   'fanout', property boxes for 'distinct'.
   */
  public static function hostileHeif(string $shape, int $count): string {
    $box = static fn(string $type, string $body): string => pack('N', strlen($body) + 8) . $type . $body;
    $full = static fn(string $type, int $version, string $body): string => $box($type, chr($version) . "\x00\x00\x00" . $body);
    $ftyp = $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
    $hdlr = $full('hdlr', 0, pack('N', 0) . 'pict' . str_repeat("\x00", 13));
    $pitm = $full('pitm', 0, pack('n', 1));
    if ($shape === 'iloc') {
      $items = '';
      for ($i = 1; $i <= $count; $i++) {
        // item_ID, construction_method, data_reference_index, extent_count.
        $items .= pack('nnnn', $i, 0, 0, 0xFFFF);
      }
      return $ftyp . $full('meta', 0, $hdlr . $pitm . $full('iloc', 1, "\x00\x00" . pack('n', $count) . $items));
    }
    if ($shape === 'iref') {
      $refs = '';
      for ($i = 0; $i < $count; $i++) {
        $refs .= $box('dimg', pack('nnn', 1, 1, 2));
      }
      return $ftyp . $full('meta', 0, $hdlr . $pitm . $full('iref', 0, $refs));
    }

    $hvcc = "\x01\x01" . pack('N', 0x60000000) . "\xB0\x00\x00\x00\x00\x00" . chr(93) . "\xF0\x00\xFC\xFD\xF8\xF8\x00\x00\x0F\x00";
    if ($shape === 'transforms') {
      // Re-check 3: two rotations on one item, each of which would cost a
      // full-size canvas; HEIF allows one of each transforming property.
      $ipco = $box('ipco', $full('ispe', 0, pack('NN', 4032, 3024)) . $box('hvcC', $hvcc) . $box('irot', "\x01") . $box('imir', "\x00") . $box('irot', "\x03"));
      $ipma = $full('ipma', 0, pack('N', 1) . pack('n', 1) . "\x05\x81\x82\x03\x04\x05");
      $iinf = $full('iinf', 0, pack('n', 1) . $full('infe', 2, pack('nn', 1, 0) . 'hvc1' . "\x00"));
      $iloc = $full('iloc', 1, "\x44\x00" . pack('n', 1) . pack('nnnn', 1, 1, 0, 1) . pack('NN', 0, 8));
      return $ftyp . $full('meta', 0, $hdlr . $pitm . $iinf . $iloc . $box('iprp', $ipco . $ipma) . $box('idat', str_repeat("\x00", 8)));
    }
    if (in_array($shape, ['auxc', 'auxl', 'fanout', 'distinct'], TRUE)) {
      // Re-check 2: property associations that make every reader of an
      // item's properties pay again. 'auxc': the primary names a 1 MB auxC
      // box $count x 255 times. 'auxl': an alpha item, read through the
      // primary's auxl references, names that box once. 'fanout': a 64 x 64
      // grid whose tiles all name one item that has $count x 255
      // associations to one cheap box. 'distinct': that item has $count
      // different auxC boxes instead.
      $props = $full('ispe', 0, pack('NN', 4032, 3024)) . $box('hvcC', $hvcc);
      $grid = $shape === 'fanout' || $shape === 'distinct';
      if ($shape === 'auxc' || $shape === 'auxl') {
        $props .= $full('auxC', 0, str_repeat('u', 1024 * 1024));
      }
      elseif ($shape === 'fanout') {
        $props .= $box('irot', "\x00");
      }
      else {
        for ($i = 0; $i < $count; $i++) {
          $props .= $full('auxC', 0, 'urn:example:' . $i . "\x00");
        }
      }
      $ipco = $box('ipco', $props);
      // Property indexes: 1 ispe, 2 hvcC, 3 auxC or the first irot.
      $entries = [];
      $repeat = static fn(int $id, int $times, int $index): array => array_fill(0, $times, pack('n', $id) . chr(255) . str_repeat(chr($index), 255));
      if ($shape === 'auxc') {
        $entries = array_merge([pack('n', 1) . "\x02\x81\x82"], $repeat(1, $count, 3));
      }
      elseif ($shape === 'auxl') {
        $entries = [pack('n', 1) . "\x02\x81\x82", pack('n', 2) . "\x02\x81\x03"];
      }
      elseif ($shape === 'fanout') {
        $entries = array_merge([pack('n', 1) . "\x01\x81", pack('n', 2) . "\x02\x81\x82"], $repeat(2, $count, 3));
      }
      else {
        $indexes = '';
        for ($i = 0; $i < min($count, 125); $i++) {
          $indexes .= chr(3 + $i);
        }
        $entries = [pack('n', 1) . "\x01\x81", pack('n', 2) . chr(2 + strlen($indexes)) . "\x81\x82" . $indexes];
      }
      $ipma = $full('ipma', 0, pack('N', count($entries)) . implode('', $entries));
      $types = [1 => $grid ? 'grid' : 'hvc1', 2 => 'hvc1'];
      $infe = '';
      foreach ($types as $id => $type) {
        $infe .= $full('infe', 2, pack('nn', $id, 0) . $type . "\x00");
      }
      $iinf = $full('iinf', 0, pack('n', 2) . $infe);
      $iref = $grid
        ? $full('iref', 0, $box('dimg', pack('nn', 1, 4096) . str_repeat(pack('n', 2), 4096)))
        : $full('iref', 0, $box('auxl', pack('nnn', 2, 1, 1)));
      $iloc = $full('iloc', 1, "\x44\x00" . pack('n', 1) . pack('nnnn', 1, 1, 0, 1) . pack('NN', 0, 8));
      $idat = $box('idat', "\x00\x00\x3F\x3F" . pack('nn', 4032, 3024));
      return $ftyp . $full('meta', 0, $hdlr . $pitm . $iinf . $iloc . $iref . $box('iprp', $ipco . $ipma) . $idat);
    }

    if ($shape === 'manytiles') {
      // A legal-looking 64 x 63 grid of distinct tiles, each with 31
      // properties and 12 bytes of data: no duplicate and no cap is broken,
      // so only the shared work budget, now charged for properties too,
      // stops the per-tile reading.
      $props = $full('ispe', 0, pack('NN', 4096, 4032)) . $full('ispe', 0, pack('NN', 64, 64)) . $box('hvcC', $hvcc);
      for ($i = 0; $i < 29; $i++) {
        $props .= $box('auxC', "\x00\x00\x00\x00urn:" . $i . "\x00");
      }
      $tile_props = "\x02\x03";
      for ($i = 0; $i < 29; $i++) {
        $tile_props .= chr(4 + $i);
      }
      $infe = $full('infe', 2, pack('nn', 1, 0) . 'grid' . "\x00");
      $entries = pack('n', 1) . "\x01\x01";
      $locations = pack('nnnn', 1, 1, 0, 1) . pack('NN', 0, 8);
      $ids = '';
      for ($id = 2; $id <= 4033; $id++) {
        $infe .= $full('infe', 2, pack('nn', $id, 0) . 'hvc1' . "\x00");
        $entries .= pack('n', $id) . chr(strlen($tile_props)) . $tile_props;
        $locations .= pack('nnnn', $id, 1, 0, 1) . pack('NN', 0, 8);
        $ids .= pack('n', $id);
      }
      $iinf = $full('iinf', 0, pack('n', 4033) . $infe);
      $iloc = $full('iloc', 1, "\x44\x00" . pack('n', 4033) . $locations);
      $iref = $full('iref', 0, $box('dimg', pack('nn', 1, 4032) . $ids));
      $ipma = $full('ipma', 0, pack('N', 4033) . $entries);
      $idat = $box('idat', "\x00\x00\x3E\x3F" . pack('nn', 4096, 4032));
      return $ftyp . $full('meta', 0, $hdlr . $pitm . $iinf . $iloc . $iref . $box('iprp', $box('ipco', $props) . $ipma) . $idat);
    }

    // 'exif': $count EXIF items describing the primary, each made of 256
    // extents that span the whole file, in a 2 MB file. 'grid': a $count x
    // $count grid whose every tile is the same item of 256 whole-file
    // extents, in 100 KB. Both stay inside every count limit; only the bytes
    // they would make the reader copy are hostile.
    $grid = $shape === 'grid';
    $target = $grid ? 100 * 1024 : 2 * 1024 * 1024;
    $build = static function (int $length) use ($box, $full, $ftyp, $hdlr, $pitm, $grid, $count, $hvcc): string {
      $whole = str_repeat(pack('NN', 0, $length), 256);
      if ($grid) {
        $infe = $full('infe', 2, pack('nn', 1, 0) . 'grid' . "\x00") . $full('infe', 2, pack('nn', 2, 0) . 'hvc1' . "\x00");
        $iinf = $full('iinf', 0, pack('n', 2) . $infe);
        $iloc = $full('iloc', 1, "\x44\x00" . pack('n', 2)
          . pack('nnnn', 1, 1, 0, 1) . pack('NN', 0, 8)
          . pack('nnnn', 2, 0, 0, 256) . $whole);
        $iref = $full('iref', 0, $box('dimg', pack('nn', 1, $count * $count) . str_repeat(pack('n', 2), $count * $count)));
        $ipco = $box('ipco', $full('ispe', 0, pack('NN', 64 * $count, 64 * $count)) . $full('ispe', 0, pack('NN', 64, 64)) . $box('hvcC', $hvcc));
        $ipma = $full('ipma', 0, pack('N', 2) . pack('n', 1) . "\x01\x81" . pack('n', 2) . "\x02\x82\x83");
        $idat = $box('idat', "\x00\x00" . chr($count - 1) . chr($count - 1) . pack('nn', 64 * $count, 64 * $count));
        return $ftyp . $full('meta', 0, $hdlr . $pitm . $iinf . $iloc . $iref . $box('iprp', $ipco . $ipma) . $idat);
      }
      $infe = $full('infe', 2, pack('nn', 1, 0) . 'hvc1' . "\x00");
      $locations = '';
      $refs = '';
      for ($id = 2; $id <= $count + 1; $id++) {
        $infe .= $full('infe', 2, pack('nn', $id, 0) . 'Exif' . "\x00");
        $locations .= pack('nnnn', $id, 0, 0, 256) . $whole;
        $refs .= $box('cdsc', pack('nnn', $id, 1, 1));
      }
      $iinf = $full('iinf', 0, pack('n', $count + 1) . $infe);
      $iloc = $full('iloc', 1, "\x44\x00" . pack('n', $count) . $locations);
      $ipco = $box('ipco', $full('ispe', 0, pack('NN', 4032, 3024)));
      $ipma = $full('ipma', 0, pack('N', 1) . pack('n', 1) . "\x01\x81");
      return $ftyp . $full('meta', 0, $hdlr . $pitm . $iinf . $iloc . $full('iref', 0, $refs) . $box('iprp', $ipco . $ipma));
    };
    // Every extent names the whole file, so the length is the file's own.
    $head = strlen($build(0));
    $filler = max(0, $target - $head - 8);
    return $build($head + 8 + $filler) . $box('mdat', str_repeat("\x00", $filler));
  }

  /**
   * An XMP packet with a rights statement, and whatever is passed in.
   *
   * @param string $attributes
   *   Attributes for the rdf:Description, each with a leading space.
   * @param string $elements
   *   Property elements before the rights.
   */
  public static function xmpPacket(string $attributes, string $elements = ''): string {
    return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
      . '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:xmp="http://ns.adobe.com/xap/1.0/"'
      . ' xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
      . ' xmlns:crs="http://ns.adobe.com/camera-raw-settings/1.0/" xmlns:MPRI="http://ns.microsoft.com/photo/1.2/t/RegionInfo#"'
      . ' xmlns:MPReg="http://ns.microsoft.com/photo/1.2/t/Region#" xmlns:mwg-rs="http://www.metadataworkinggroup.com/schemas/regions/"'
      . ' xmlns:stArea="http://ns.adobe.com/xmp/sType/Area#" xmlns:acme="http://example.test/acme/"' . $attributes . '>'
      . $elements . '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">Acme Studio</rdf:li></rdf:Alt></dc:rights>'
      . '</rdf:Description></rdf:RDF></x:xmpmeta>';
  }

  /**
   * XMP packets that do and do not record a location, beyond the plain ones.
   *
   * The forms the reviews found getting past the location check, and the
   * ordinary values that must not be mistaken for coordinates. The browser
   * and the server must agree on every one.
   *
   * @return array<string, array{0: string, 1: bool, 2: string}>
   *   By name: the packet, whether it records a location, and for one that
   *   does, a piece of the location that must be gone after cleaning.
   */
  public static function xmpLocationForms(): array {
    $packet = self::xmpPacket(...);
    return [
      // Re-check 3, forms 1 to 3.
      'degrees and decimal minutes' => [$packet(' acme:Where="45,31.3860N 122,40.5900W"'), TRUE, '45,31'],
      'degrees, minutes and seconds' => [$packet(' acme:Where="45,31,23N"'), TRUE, '45,31'],
      'a pair with three decimals' => [$packet(' acme:Spot="45.523,-122.677"'), TRUE, '45.523'],
      'a spaced pair' => [$packet(' acme:Spot="45.523 ; -122.677"'), TRUE, '45.523'],
      'an element with no prefix' => [
        $packet('', '<GPSLatitude xmlns="http://ns.adobe.com/exif/1.0/">45,31.3860N</GPSLatitude>'),
        TRUE,
        '45,31',
      ],
      'another element with no prefix' => [
        $packet('', '<Latitude xmlns="http://example.test/geo/">north</Latitude>'),
        TRUE,
        'north',
      ],
      // Re-check 4, D1: a pair as a float prints it, a space-separated pair
      // (GeoRSS), and the exif namespace bound to a non-ASCII prefix.
      'a pair printed as floats' => [$packet(' acme:Spot="45.523100000000005,-122.67650000000001"'), TRUE, '45.5231'],
      'a space-separated pair' => [$packet(' acme:Point="45.5231 -122.6765"'), TRUE, '45.5231'],
      'a space-separated pair in an element' => [
        $packet('', '<acme:point>' . "\n  45.5231\t-122.6765\n" . '</acme:point>'),
        TRUE,
        '45.5231',
      ],
      'a non-ASCII prefix' => [
        $packet('', '<nsé:GPSLatitude xmlns:nsé="http://ns.adobe.com/exif/1.0/">45.5231N</nsé:GPSLatitude>'),
        TRUE,
        '45.5231',
      ],
      // Not locations.
      'version numbers' => [
        $packet(' xmp:CreatorTool="Acme Cam 1.2.345" acme:Tool="Acme 12.004, build 3.100" acme:Build="1.2.345 2.3.456"'),
        FALSE,
        '',
      ],
      'a two-decimal crop' => [$packet(' acme:Crop="0.25,0.75" acme:Scale="0.25 0.75"'), FALSE, ''],
      'dates' => [
        $packet(' xmp:CreateDate="2026-11-26T22:12:38.123-06:00" xmp:ModifyDate="2026-11-26T22:12:38.123456+01:00"'
          . ' photoshop:DateCreated="2026-11-26" xmp:MetadataDate="2026-11-26 22:12:38.123"'),
        FALSE,
        '',
      ],
      'document IDs' => [
        $packet(' xmpMM:DocumentID="xmp.did:5d9e1c3a-1b2c-4d5e-8f90-123456789abc"'
          . ' xmpMM:InstanceID="xmp.iid:0a1b2c3d-4e5f-4061-9273-84a5b6c7d8e9"'
          . ' xmpMM:OriginalDocumentID="adobe:docid:photoshop:12345678-1234-1234-1234-123456789012"'),
        FALSE,
        '',
      ],
      'brush dabs' => [
        $packet('', '<crs:Dabs><rdf:Seq><rdf:li>d 0.395604 0.488372</rdf:li><rdf:li>d 0.401235 0.490112</rdf:li></rdf:Seq></crs:Dabs>'),
        FALSE,
        '',
      ],
      'a gps namespace prefix' => [$packet(' xmlns:gps="http://example.test/gps/"'), FALSE, ''],
      'free text' => [$packet('', '<dc:description>GPS was off; lat 45.52 lon -122.67</dc:description>'), FALSE, ''],
      'a place name' => [$packet(' photoshop:City="Northwind" photoshop:Country="Acme"'), FALSE, ''],
      // Re-check 5, D2: whole values the value-start rule let through.
      'a pair after ten spaces' => [$packet(' acme:Point="          45.5231 -122.6765"'), TRUE, '45.5231'],
      'a pretty-printed list item' => [
        $packet('', "<acme:Points><rdf:Seq>\n            <rdf:li>\n            45.5231 -122.6765\n            </rdf:li>\n          </rdf:Seq></acme:Points>"),
        TRUE,
        '45.5231',
      ],
      'WKT' => [$packet(' acme:Geometry="POINT(-122.6765 45.5231)"'), TRUE, '45.5231'],
      'WKT with a height' => [
        $packet('', '<acme:Geometry>POINT Z (-122.6765 45.5231 52.25)</acme:Geometry>'),
        TRUE,
        '45.5231',
      ],
      'a comma then a newline' => [$packet('', "<acme:Spot>45.5231,\n-122.6765</acme:Spot>"), TRUE, '45.5231'],
      'a newline written as a character reference' => [
        $packet(' acme:Spot="45.5231,&#xA;-122.6765"'),
        TRUE,
        '45.5231',
      ],
      'a no-break space' => [$packet(' acme:Spot="45.5231' . "\u{00A0}" . '-122.6765"'), TRUE, '45.5231'],
      'a bracketed pair' => [
        $packet(' acme:Spot="[45.5231, -122.6765]" acme:Other="(45.5231; -122.6765)"'),
        TRUE,
        '45.5231',
      ],
      'a pair in CDATA' => [$packet('', '<acme:Spot><![CDATA[ 45.5231 -122.6765 ]]></acme:Spot>'), TRUE, '45.5231'],
      // Re-check 5, D3: values of four or more numbers, and face regions.
      'a Windows face rectangle' => [
        $packet('', '<MPRI:Regions><rdf:Bag><rdf:li MPReg:Rectangle="0.484375, 0.324074, 0.093750, 0.166667"'
          . ' MPReg:PersonDisplayName="Acme Person"/></rdf:Bag></MPRI:Regions>'),
        FALSE,
        '',
      ],
      'Camera Raw number lists' => [
        $packet(' crs:LumRange="0.000000 0.000000 1.000000 1.000000"'
          . ' crs:PointColors="-1.000000, -1.000000, -1.000000, -1.000000, -1.000000, -1.000000"'),
        FALSE,
        '',
      ],
      'an MWG face region' => [
        $packet('', '<mwg-rs:Regions><rdf:Bag><rdf:li><mwg-rs:Area stArea:x="0.484375" stArea:y="0.324074"'
          . ' stArea:w="0.093750" stArea:h="0.166667" stArea:unit="normalized"/></rdf:li></rdf:Bag></mwg-rs:Regions>'),
        FALSE,
        '',
      ],
      'an implausible pair' => [$packet(' acme:Size="123.456 -95.123" acme:Range="200.000, 300.000"'), FALSE, ''],
      // Re-check 6, E1: more notations of one coordinate as a whole value.
      'a pair with an altitude' => [$packet(' acme:Position="45.5231,-122.6765,120.5"'), TRUE, '45.5231'],
      'hemisphere letters' => [$packet(' acme:Spot="45.5231N, 122.6765W"'), TRUE, '45.5231'],
      'degree signs' => [$packet(' acme:Spot="45.5231°, -122.6765°"'), TRUE, '45.5231'],
      'degree signs as references, with letters' => [
        $packet(' acme:Spot="45.5231&#xB0; N, 122.6765&#176; W"'),
        TRUE,
        '45.5231',
      ],
      'a unit' => [$packet(' acme:Spot="45.5231 deg, -122.6765 degrees"'), TRUE, '45.5231'],
      'decimal commas' => [$packet(' acme:Spot="45,5231; -122,6765"'), TRUE, '45,5231'],
      'decimal commas with an altitude' => [
        $packet('', '<acme:Spot>45,5231;-122,6765;120,5</acme:Spot>'),
        TRUE,
        '45,5231',
      ],
      'a JSON object' => [$packet('', '<acme:Geo>{"lat":45.5231,"lng":-122.6765}</acme:Geo>'), TRUE, '45.5231'],
      'a JSON object in an attribute' => [
        $packet(' acme:Geo="{&quot;longitude&quot;: -122.6765, &quot;latitude&quot;: 45.5231, &quot;alt&quot;: 120.5}"'),
        TRUE,
        '45.5231',
      ],
      'a JSON object, altitude first, numbers quoted' => [
        $packet('', "<acme:Geo>{ \"alt\": 12, \"lat\": \"45.5231\", \"lon\": \"-122.6765\" }</acme:Geo>"),
        TRUE,
        '45.5231',
      ],
      // Re-check 6, E2: a location name still counts in Camera Raw's
      // namespace, and the exemption follows the namespace, not the prefix.
      'a location name in the Camera Raw namespace' => [$packet(' crs:GPSLatitude="45,31.3860N"'), TRUE, '45,31'],
      'a crs prefix bound to another namespace' => [
        ('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
          . '<rdf:Description rdf:about="" xmlns:crs="http://example.test/not-camera-raw/" crs:Spot="45.5231 -122.6765"/>'
          . '</rdf:RDF></x:xmpmeta>'),
        TRUE,
        '45.5231',
      ],
      // Re-check 6, E2: Camera Raw's own values are never coordinates.
      'a Camera Raw reference point' => [
        $packet(' crs:ReferencePoint="0.512 0.433" crs:FocalRange="24.000 70.000"'),
        FALSE,
        '',
      ],
      'Camera Raw values in elements and lists' => [
        $packet('', '<crs:ReferencePoint>24.000 70.000</crs:ReferencePoint><crs:Points><rdf:Seq>'
          . "\n  <rdf:li>0.512 0.433</rdf:li>\n  <rdf:li><rdf:Description crs:X=\"1\"/></rdf:li>\n  <rdf:li>24.000 70.000</rdf:li>\n"
          . '</rdf:Seq></crs:Points>'),
        FALSE,
        '',
      ],
      'Camera Raw under another prefix' => [
        $packet(' xmlns:lr="http://ns.adobe.com/camera-raw-settings/1.0/" lr:ReferencePoint="24.000 70.000"'),
        FALSE,
        '',
      ],
      // Re-check 6, E1 near-misses.
      'a JSON object with extra keys' => [
        $packet('', '<acme:Geo>{"lat":45.5231,"lng":-122.6765,"zoom":12}</acme:Geo>'),
        FALSE,
        '',
      ],
      'a JSON object with an implausible latitude' => [
        $packet('', '<acme:Geo>{"lat":95.5231,"lng":-122.6765}</acme:Geo>'),
        FALSE,
        '',
      ],
      'an implausible triple' => [$packet(' acme:Size="200.512, 300.123, 10.5"'), FALSE, ''],
      'four numbers with units' => [
        $packet(' acme:Box="45.5231 deg, 12.5000 deg, 0.5000 deg, 0.2500 deg"'),
        FALSE,
        '',
      ],
      'decimal commas with a comma between them' => [$packet(' acme:Values="45,5231, -122,6765"'), FALSE, ''],
      'implausible degrees with letters' => [$packet(' acme:Spot="95.5231N, 200.6765W"'), FALSE, ''],
      'a lens range in millimeters' => [$packet(' acme:Lens="24.000 70.000 mm"'), FALSE, ''],
      // Out of scope since re-check 5: a pair inside longer text is prose,
      // not a coordinate value. Only full removal guarantees to drop it.
      'a pair inside longer text' => [$packet(' acme:Note="seen at 45.523,-122.677 today"'), FALSE, ''],
    ];
  }

  /**
   * Runs of bytes built to make a backtracking pattern work hard.
   *
   * Each is 256 KB: word characters, digits, colons, dotted digits, a
   * keyword repeated, bare names repeated, one long decimal, near-miss
   * space-separated pairs, one value padded to its full length, near-miss
   * whole values, near-miss JSON objects and suffixed pairs, Camera Raw
   * values whose owner must be looked up, and a seeded mix of the
   * characters XML names and coordinates are made of.
   *
   * @return array<string, string>
   *   The runs, by name.
   */
  public static function adversarialRuns(): array {
    $size = 256 * 1024;
    $fill = static fn(string $unit): string => substr(str_repeat($unit, intdiv($size, strlen($unit)) + 1), 0, $size);
    mt_srand(3);
    $alphabet = 'aZ9_.-:,; =<>/"' . "\t";
    $mixed = '';
    for ($i = 0; $i < $size; $i++) {
      $mixed .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
    }
    return [
      'word characters' => $fill('aZ_9'),
      'digits' => $fill('1234567890'),
      'colons' => $fill(':'),
      'dotted digits' => $fill('1.1,'),
      'keyword run' => $fill('gpslatitude'),
      'bare names' => $fill(':lat<lon'),
      // Re-check 4: one decimal with 256 KB of digits, and a near-miss of the
      // space-separated pair at every quote (the second number is short).
      'long decimal' => '1.' . str_repeat('7', $size - 2),
      'space-separated decimals' => $fill('"1.2345 1.23 '),
      // Re-check 5, whole values: one value start followed by 256 KB of
      // padding and a pair that is not the whole value, and near-miss values
      // (a pair, then one more character) at every delimiter.
      'long padding' => '"' . str_repeat(' ', $size - 20) . '45.5231 -122.6765x',
      'near-miss values' => $fill('>45.1234 -122.123x<'),
      // Re-check 6: near-miss JSON objects and suffixed pairs at every value
      // start, and Camera Raw values that each need their owner looked up.
      'JSON near-misses' => $fill('>{"lat": 45.5231, "lng": -122.6765, "x": 1}<'),
      'suffix near-misses' => $fill('"45.5231 degrees N, 122.6765 degrees W x'),
      'Camera Raw values' => 'xmlns:crs="http://ns.adobe.com/camera-raw-settings/1.0/"' . $fill('<crs:P><rdf:Seq><rdf:li>0.512 0.433</rdf:li><rdf:li>24.000 70.000</rdf:li>'),
      'mixed' => $mixed,
    ];
  }

  /**
   * Wraps an XMP packet, or any bytes, in a JPEG, a PNG and a WebP.
   *
   * The JPEG gets as many 64 KB XMP segments as it takes.
   *
   * @return array<string, string>
   *   'jpeg', 'png' and 'webp' files.
   */
  public static function withXmp(string $xmp): array {
    $segments = [];
    foreach (str_split($xmp, 65000) as $part) {
      $segments[] = self::segment(0xE1, "http://ns.adobe.com/xap/1.0/\x00" . $part);
    }
    $chunk = static fn(string $type, string $data): string => $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\x00" : '');
    $vp8x = $chunk('VP8X', chr(0x04) . "\x00\x00\x00" . substr(pack('V', 7), 0, 3) . substr(pack('V', 7), 0, 3));
    $extended = $vp8x . substr(self::webp(8, 8), 12) . $chunk('XMP ', $xmp);
    return [
      'jpeg' => self::withSegments(self::jpeg(8, 8), $segments),
      'png' => self::pngWithChunks(self::png(8, 8), [self::pngChunk('iTXt', "XML:com.adobe.xmp\x00\x00\x00\x00\x00" . $xmp)]),
      'webp' => 'RIFF' . pack('V', 4 + strlen($extended)) . 'WEBP' . $extended,
    ];
  }

  /**
   * A synthetic HEIC: a 2x2 grid of HEVC tiles, rotated 90 degrees.
   *
   * The container is exactly what iPhones write (grid item, hidden tiles,
   * grid descriptor in idat, irot on the grid), but the tile payloads are
   * placeholders, so it parses everywhere and decodes nowhere.
   *
   * @param bool $open_ended
   *   Give the last tile, which ends the file, an extent length of 0, which
   *   HEIF defines as "to the end of the source".
   *
   * @return string
   *   The file: 4 tiles of 64x64, an output of 120x100 before rotation.
   */
  public static function heicGrid(bool $open_ended = FALSE): string {
    $box = static fn(string $type, string $body): string => pack('N', strlen($body) + 8) . $type . $body;
    $full = static fn(string $type, int $version, int $flags, string $body): string => $box($type, chr($version) . substr(pack('N', $flags), 1) . $body);

    $hvcc = "\x01"
      . "\x01"
      . pack('N', 0x60000000)
      . "\xB0\x00\x00\x00\x00\x00"
      . chr(93)
      . "\xF0\x00\xFC\xFD\xF8\xF8\x00\x00\x0F"
      . "\x00";
    $tile_data = [];
    for ($i = 0; $i < 4; $i++) {
      $nal = "\x26\x01" . str_repeat(chr(0x10 + $i), 6);
      $tile_data[] = pack('N', strlen($nal)) . $nal;
    }

    $ipco = $box('ipco',
      $box('hvcC', $hvcc)
      . $full('ispe', 0, 0, pack('NN', 64, 64))
      . $full('ispe', 0, 0, pack('NN', 120, 100))
      . $box('irot', "\x01"));
    // Property indexes: 1 hvcC, 2 tile ispe, 3 grid ispe, 4 irot.
    $ipma_entries = pack('n', 1) . "\x02\x03\x04";
    for ($id = 2; $id <= 5; $id++) {
      $ipma_entries .= pack('n', $id) . "\x02\x81\x02";
    }
    $ipma = $full('ipma', 0, 0, pack('N', 5) . $ipma_entries);

    $infe = $full('infe', 2, 0, pack('nn', 1, 0) . 'grid' . "\x00");
    for ($id = 2; $id <= 5; $id++) {
      $infe .= $full('infe', 2, 1, pack('nn', $id, 0) . 'hvc1' . "\x00");
    }
    $iinf = $full('iinf', 0, 0, pack('n', 5) . $infe);
    $iref = $full('iref', 0, 0, $box('dimg', pack('nn', 1, 4) . pack('nnnn', 2, 3, 4, 5)));
    $grid = "\x00\x00\x01\x01" . pack('nn', 120, 100);
    $idat = $box('idat', $grid);

    $meta = static function (int $mdat_body) use ($full, $box, $iinf, $iref, $ipco, $ipma, $idat, $tile_data, $grid, $open_ended): string {
      // An iloc box of version 1: 4-byte offsets and lengths, no base offset.
      $entries = pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('n', 1) . pack('NN', 0, strlen($grid));
      $offset = $mdat_body;
      for ($id = 2; $id <= 5; $id++) {
        // The last tile ends the file, so it may give 0, "to the end".
        $length = $open_ended && $id === 5 ? 0 : strlen($tile_data[$id - 2]);
        $entries .= pack('n', $id) . pack('n', 0) . pack('n', 0) . pack('n', 1) . pack('NN', $offset, $length);
        $offset += strlen($tile_data[$id - 2]);
      }
      $iloc = $full('iloc', 1, 0, "\x44\x00" . pack('n', 5) . $entries);
      return $full('meta', 0, 0,
        $full('hdlr', 0, 0, pack('N', 0) . 'pict' . str_repeat("\x00", 12) . "\x00")
        . $full('pitm', 0, 0, pack('n', 1))
        . $iinf . $iref . $iloc . $box('iprp', $ipco . $ipma) . $idat);
    };
    $ftyp = $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
    $mdat_body = strlen($ftyp) + strlen($meta(0)) + 8;
    return $ftyp . $meta($mdat_body) . $box('mdat', implode('', $tile_data));
  }

  /**
   * A made-up Content Credentials (C2PA) store holding a location.
   *
   * A JUMBF superbox with a JSON assertion in the shape C2PA's stds.exif
   * assertion takes. Only its bytes matter here: it is never parsed.
   */
  public static function contentCredentials(): string {
    $box = static fn(string $type, string $body): string => pack('N', strlen($body) + 8) . $type . $body;
    $json = '{"@context":{"exif":"http://ns.adobe.com/exif/1.0/"},"exif:GPSLatitude":"0,30.0N","exif:GPSLongitude":"0,30.0E","exif:Make":"Acme Cam 1"}';
    return $box('jumb', $box('jumd', 'c2pa' . str_repeat("\x00", 12) . "\x03c2pa\x00") . $box('json', $json));
  }

  /**
   * Adds chunks to the end of a WebP, in the extended format.
   *
   * @param string $webp
   *   A WebP with a VP8X chunk, such as phoneWebp() makes.
   * @param array<string, string> $chunks
   *   Chunk data, keyed by four-character type.
   */
  public static function webpWithChunks(string $webp, array $chunks): string {
    $body = substr($webp, 12);
    foreach ($chunks as $type => $data) {
      $body .= $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\x00" : '');
    }
    return 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
  }

  /**
   * A JPEG whose JFIF header carries its own 2 x 1 thumbnail.
   *
   * JFIF allows an uncompressed RGB thumbnail inside APP0, after the
   * densities: here six bytes spelling "Acme!!".
   */
  public static function jfifThumbnailJpeg(int $width, int $height): string {
    $jpeg = self::jpeg($width, $height);
    assert(substr($jpeg, 2, 2) === "\xFF\xE0");
    $end = 4 + (ord($jpeg[4]) << 8 | ord($jpeg[5]));
    $jfif = "JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x02\x01" . 'Acme!!';
    return "\xFF\xD8" . self::segment(0xE0, $jfif) . substr($jpeg, $end);
  }

  /**
   * A PNG carrying EXIF as ImageMagick writes it: a hex "raw profile".
   *
   * ImageMagick, and tools built on it, store a JPEG's EXIF and XMP in PNG
   * text chunks named "Raw profile type exif" and "Raw profile type xmp",
   * compressed (zTXt) or not (tEXt), hex-encoded.
   *
   * @param int $width
   *   The width.
   * @param int $height
   *   The height.
   * @param bool $compressed
   *   Whether to write a zTXt chunk rather than tEXt.
   */
  public static function rawProfilePng(int $width, int $height, bool $compressed = FALSE): string {
    $exif = "Exif\x00\x00" . self::exif(1, TRUE);
    $text = "\nexif\n" . sprintf('%8d', strlen($exif)) . "\n" . implode("\n", str_split(bin2hex($exif), 72)) . "\n";
    $chunks = [self::pngChunk('tEXt', "Comment\x00Acme Studio")];
    $chunks[] = $compressed
      ? self::pngChunk('zTXt', "Raw profile type exif\x00\x00" . gzcompress($text))
      : self::pngChunk('tEXt', "Raw profile type exif\x00" . $text);
    return self::pngWithChunks(self::png($width, $height), $chunks);
  }

  /**
   * Images that carry a location where location-only cleaning must look.
   *
   * Each is a real way of storing coordinates that metadata readers report,
   * outside the EXIF APP1 block and standard XMP packets:
   * - Photoshop's image resources (APP13) hold EXIF (0x0422) and XMP
   *   (0x0424) besides IPTC;
   * - an EXIF block whose first directory runs past its end is still read
   *   as far as it goes;
   * - XMP behind an older APP1 header;
   * - XMP in a PNG tEXt or zTXt chunk, and a Photoshop "8bim" raw profile.
   * Every one also carries a made-up IPTC byline or PNG comment, which
   * location-only cleaning keeps unless it sits in the same block.
   *
   * @return array<string, string>
   *   File bytes keyed by a description.
   */
  public static function locationCarriers(): array {
    $jpeg = self::jpeg(16, 12);
    $png = self::png(8, 8);
    $resource = static fn(int $id, string $data): string => '8BIM' . pack('n', $id) . "\x00\x00" . pack('N', strlen($data)) . $data . (strlen($data) % 2 ? "\x00" : '');
    $iptc = "\x1C\x02\x50" . pack('n', 14) . 'Acme Newsroom.';
    $exif = self::exif(1, TRUE);
    // The first directory says it has 20 entries; only 3 fit.
    $cut = substr_replace($exif, pack('n', 20), 8, 2);
    $irb = "\n8bim\n" . sprintf('%8d', 0) . "\n" . bin2hex("Photoshop 3.0\x00" . $resource(0x0424, self::xmp())) . "\n";
    $comment = self::pngChunk('tEXt', "Comment\x00Acme Studio");
    // A WebP in the extended format with the EXIF flag set and no chunks.
    $bitstream = substr(self::webp(16, 16), 12);
    $webp = 'RIFF' . pack('V', 4 + 18 + strlen($bitstream)) . 'WEBP' . "VP8X" . pack('V', 10) . "\x08\x00\x00\x00\x0F\x00\x00\x0F\x00\x00" . $bitstream;
    $app13 = static fn(string ...$resources): string => self::segment(0xED, "Photoshop 3.0\x00" . implode('', $resources));
    return [
      'xmp in photoshop resources' => self::withSegments($jpeg, [
        $app13($resource(0x0404, $iptc), $resource(0x0424, self::xmp())),
      ]),
      'exif in photoshop resources' => self::withSegments($jpeg, [
        $app13($resource(0x0404, $iptc), $resource(0x0422, $exif)),
      ]),
      'exif with an unreadable directory' => self::withSegments($jpeg, [self::exifSegment($cut), self::iptcSegment()]),
      'xmp under an older header' => self::withSegments($jpeg, [
        self::segment(0xE1, "XMP\x00://ns.adobe.com/xap/1.0/\x00" . self::xmp()),
        self::iptcSegment(),
      ]),
      'png xmp in text' => self::pngWithChunks($png, [
        $comment,
        self::pngChunk('tEXt', "XML:com.adobe.xmp\x00" . self::xmp()),
      ]),
      'png xmp in compressed text' => self::pngWithChunks($png, [
        $comment,
        self::pngChunk('zTXt', "XML:com.adobe.xmp\x00\x00" . gzcompress(self::xmp())),
      ]),
      'png photoshop raw profile' => self::pngWithChunks($png, [
        $comment,
        self::pngChunk('tEXt', "Raw profile type 8bim\x00" . $irb),
      ]),
      'png exif with an unreadable directory' => self::pngWithChunks($png, [$comment, self::pngChunk('eXIf', $cut)]),
      'webp exif with an unreadable directory' => self::webpWithChunks($webp, ['EXIF' => $cut]),
    ];
  }

  /**
   * A HEIC container as phones write it: a picture item, EXIF and XMP.
   *
   * The picture item holds no real HEVC data, which the server never
   * decodes anyway; the EXIF item (with GPS) and the XMP item are what
   * matter. Box layout per ISO/IEC 23008-12: ftyp, then meta with hdlr,
   * pitm, iinf (infe version 2 entries) and iloc, then mdat.
   *
   * @param string $brand
   *   The major brand: 'heic', or 'avif' for an AVIF of the same shape.
   */
  public static function heifWithMetadata(string $brand = 'heic'): string {
    $box = static fn(string $type, string $body): string => pack('N', strlen($body) + 8) . $type . $body;
    $full = static fn(string $type, int $version, string $body): string => $box($type, chr($version) . "\x00\x00\x00" . $body);
    $picture = str_repeat("\x00", 16);
    // An EXIF item starts with the offset of the TIFF header after it.
    $exif = pack('N', 6) . "Exif\x00\x00" . self::exif(1, TRUE);
    $xmp = self::xmp(TRUE);
    $codec = $brand === 'avif' ? 'av01' : 'hvc1';
    $iinf = $full('iinf', 0, pack('n', 3)
      . $full('infe', 2, pack('nn', 1, 0) . $codec . "\x00")
      . $full('infe', 2, pack('nn', 2, 0) . 'Exif' . "\x00")
      . $full('infe', 2, pack('nn', 3, 0) . "mime\x00application/rdf+xml\x00"));
    $ftyp = $box('ftyp', $brand . pack('N', 0) . 'mif1' . $brand);
    $meta = static function (int $data_at) use ($full, $iinf, $picture, $exif, $xmp): string {
      $entries = '';
      $offset = $data_at;
      foreach ([1 => $picture, 2 => $exif, 3 => $xmp] as $id => $data) {
        $entries .= pack('nnnnNN', $id, 0, 0, 1, $offset, strlen($data));
        $offset += strlen($data);
      }
      return $full('meta', 0,
        $full('hdlr', 0, pack('N', 0) . 'pict' . str_repeat("\x00", 13))
        . $full('pitm', 0, pack('n', 1))
        . $iinf
        . $full('iloc', 1, "\x44\x00" . pack('n', 3) . $entries));
    };
    $data_at = strlen($ftyp) + strlen($meta(0)) + 8;
    return $ftyp . $meta($data_at) . $box('mdat', $picture . $exif . $xmp);
  }

  /**
   * A small, heavily compressed sideways JPEG that grows when re-encoded.
   *
   * Random pixels at quality 5, tagged "rotate 90 degrees" with GPS: turned
   * upright at any usual quality, it comes out several times larger.
   */
  public static function noisySidewaysJpeg(): string {
    $image = imagecreatetruecolor(400, 300);
    assert($image instanceof \GdImage);
    mt_srand(7);
    for ($y = 0; $y < 300; $y++) {
      for ($x = 0; $x < 400; $x++) {
        imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
      }
    }
    ob_start();
    imagejpeg($image, NULL, 5);
    return self::withSegments((string) ob_get_clean(), [self::exifSegment(self::exif(6, TRUE))]);
  }

}
