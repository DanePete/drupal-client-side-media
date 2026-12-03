<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Metadata;

/**
 * Finds and removes metadata from JPEG, PNG and WebP files without re-encoding.
 *
 * Removal works on the container: segments and chunks that carry EXIF, GPS,
 * XMP, IPTC, comments, embedded thumbnails and trailing data are dropped, and
 * the compressed image data is copied byte for byte, so there is no quality
 * loss. What is kept is what decoders need to show the same picture: JPEG
 * tables and scans, the JFIF header, ICC color profiles and the Adobe color
 * transform marker; PNG critical and color chunks; WebP bitstream, alpha,
 * animation and ICC chunks. An orientation the caller asks to keep is written
 * back as a minimal EXIF block holding that tag alone.
 *
 * Files cut short inside their picture data are still cleaned: everything
 * that can hold metadata (for a JPEG, every segment before the first scan)
 * was walked, so the walked part is cleaned and the rest copied as it is.
 * Only a file whose metadata section itself cannot be walked is refused
 * (strip() returns NULL), and the report says so through needsReencode().
 *
 * Every read is bounds-checked and loops are bounded by the input length, so a
 * malformed or hostile file produces a report rather than an error.
 *
 * The same rules are implemented for the browser in js/csm.core.js, and the
 * two produce byte-identical output.
 */
final class MetadataStripper {

  private const JPEG_SOI = "\xFF\xD8";
  private const PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

  /**
   * PNG chunks that hold text or metadata rather than picture.
   */
  private const PNG_METADATA_CHUNKS = ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME'];

  /**
   * Ancillary PNG chunks that say how the picture is shown, which are kept.
   *
   * Critical chunks (IHDR, PLTE, IDAT, IEND) are always kept. Any other
   * ancillary chunk is dropped, since what it holds cannot be checked:
   * Content Credentials (caBX) can carry the camera's GPS position, older
   * ImageMagick wrote EXIF to exIf or zxIf chunks, and vendors add their own.
   */
  private const PNG_PICTURE_CHUNKS = [
    'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'cLLI',
    'bKGD', 'hIST', 'pHYs', 'sPLT', 'acTL', 'fcTL', 'fdAT',
  ];

  /**
   * WebP chunks that make up the picture, which are kept.
   *
   * Any other chunk is dropped: EXIF and XMP as metadata, and unknown ones,
   * such as Content Credentials (C2PA), since what they hold cannot be
   * checked.
   */
  private const WEBP_PICTURE_CHUNKS = ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP'];

  /**
   * How ImageMagick names the EXIF and XMP it stores in PNG text chunks.
   *
   * A hex "raw profile", often compressed, which cannot be edited in place.
   * Photoshop's image resources ("8bim") can hold EXIF and XMP as well.
   */
  private const PNG_RAW_PROFILE = '/^Raw profile type (?:exif|app1|xmp|8bim)\x00/i';

  /**
   * The keyword of a PNG text chunk that holds an XMP packet.
   *
   * XMP's own specification uses iTXt; readers also take it from tEXt and
   * zTXt, as some writers put it there.
   */
  private const PNG_XMP_KEYWORD = "XML:com.adobe.xmp\x00";

  /**
   * Photoshop image resources that hold EXIF (0x0422, 0x0423) or XMP (0x0424).
   */
  private const IRB_EXIF = [0x0422, 0x0423];
  private const IRB_XMP = 0x0424;

  /**
   * Upper bound on TIFF IFD entries read, far above any real camera.
   */
  private const MAX_IFD_ENTRIES = 1000;

  /**
   * Upper bound on GIF blocks walked to count frames.
   *
   * A GIF with more blocks than this before its second frame counts as
   * animated: it may well be, and an animated GIF must never be decoded.
   */
  private const MAX_GIF_BLOCKS = 100000;

  /**
   * Byte strings that mark metadata in a part of a file that was not walked.
   *
   * A file cut short or damaged after its header is cleaned up to the damage
   * and the rest kept as it is. If that rest carries one of these, a reader
   * that resynchronises past the damage could still find metadata in it, so
   * the file is treated as not walked and re-encoded instead.
   */
  private const TAIL_SIGNATURES = [
    'jpeg' => ["Exif\x00\x00", 'http://ns.adobe.com/', "Photoshop 3.0\x00"],
    'png' => ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'caBX', 'exIf', 'zxIf'],
    'webp' => ['EXIF', 'XMP ', 'C2PA'],
  ];

  /**
   * What starts a look at an XMP property name, case-insensitively.
   *
   * The location words, or a bare lat/lon name anchored on the ':' or '<'
   * before it. A literal alternation, so finding them is linear. Each hit is
   * then examined in a bounded window: see xmpLocationNames().
   */
  private const XMP_NAME_HITS = '/latitude|longitude|longtitude|altitude|gps|locationcreated|locationshown|[:<](?:lat|lon|lng|long)(?![\w.-])/i';

  /**
   * The most names examined in one packet.
   *
   * A real packet names a location a few dozen times at most; one with more
   * hits than this is treated as holding a location, without reading on.
   */
  public const XMP_MAX_NAMES = 1024;

  /**
   * The ASCII bytes an XML name is made of, as XMP writes them.
   *
   * Any byte from 0x80 up counts too (see nameBytes()): a prefix such as
   * "nsé" is still a prefix, and XMP readers resolve it by its namespace.
   */
  private const NAME_BYTES = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-.:';

  /**
   * NAME_BYTES and every byte from 0x80 up, built once.
   */
  private static ?string $nameBytes = NULL;

  /**
   * A value that is one coordinate, whatever the property is called.
   *
   * Only a whole value counts: an attribute value, an element's text or a
   * list item, from its delimiter ('>', a quote, or the packet's start) to
   * its end ('<', a quote, or the packet's end), trimmed of any whitespace
   * (CR, LF and no-break spaces included, which xmpHasCoordinateValue()
   * turns into plain spaces first) and of a CDATA wrapper. It must be
   * exactly one of:
   * - a decimal-degree pair, each number with 3 to 20 decimals, an optional
   *   sign, and an optional degree sign or "deg"/"degrees" and hemisphere
   *   letter after it, separated by a comma or semicolon (up to 32
   *   whitespace characters either side) or by 1 to 64 whitespace
   *   characters, and optionally followed by an altitude (a number, "m"
   *   optional) with the same kind of separator;
   * - the same with decimal commas, when the separator is a semicolon;
   * - XMP's GPSCoordinate, DDD,MM.mmmmN or DDD,MM,SSN, alone or as a pair;
   * - WKT, POINT(x y) or POINT Z (x y z);
   * - a pair in brackets, [x, y] or (x, y);
   * - a JSON object of exactly a latitude ("lat", "latitude") and a
   *   longitude ("lng", "lon", "long", "longitude"), and optionally an
   *   altitude ("alt", "altitude", "elevation", "ele", "height"), in any
   *   order, numbers quoted or not.
   * Each pair must be plausible: both numbers at most 180, one at most 90 (in
   * JSON, the latitude at most 90). So a rectangle or a list of numbers is
   * not a coordinate, and nor is a pair inside longer text. Every
   * quantifier inside a value is bounded; the trimming is possessive, and a
   * value can only start at a delimiter, so the match is linear. The
   * browser's copy in csm.core.js is generated from the same parts.
   */
  private const XMP_COORDINATE_VALUE = '/(?:^|[>"\'])[ \t\r\n]*+(?:<!\[CDATA\[[ \t\r\n]*+)?(?:(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?|(?:[-+]?(?:0?[0-8]?\d,\d{3,20}|0?90,0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?[ \t\r\n]{0,32};[ \t\r\n]{0,32}[-+]?(?:(?:1[0-7]\d|0?\d{1,2}),\d{3,20}|180,0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2}),\d{3,20}|180,0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?[ \t\r\n]{0,32};[ \t\r\n]{0,32}[-+]?(?:0?[0-8]?\d,\d{3,20}|0?90,0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:[ \t\r\n]{0,32};[ \t\r\n]{0,32}[-+]?\d{1,6}(?:,\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?|(?:1[0-7]\d|0?\d{1,2}|180),[0-5]?\d(?:\.\d{1,20}|,[0-5]?\d(?:\.\d{1,20})?)[NSEW](?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})(?:1[0-7]\d|0?\d{1,2}|180),[0-5]?\d(?:\.\d{1,20}|,[0-5]?\d(?:\.\d{1,20})?)[NSEW])?|POINT[ \t\r\n]{0,8}(?:Z[ \t\r\n]{0,8})?\([ \t\r\n]{0,32}(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})[ \t\r\n]{1,64}[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})[ \t\r\n]{1,64}[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20}))(?:[ \t\r\n]{1,64}[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?[ \t\r\n]{0,32}\)|\[[ \t\r\n]{0,32}(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?[ \t\r\n]{0,32}\]|\([ \t\r\n]{0,32}(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\xC2?\xB0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?[ \t\r\n]{0,32}\)|\{[ \t\r\n]{0,8}(?:"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?(?:[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?)?|"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?(?:[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?)?|"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?|"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?|"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?|"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?)[ \t\r\n]{0,8}\})[ \t\r\n]*+(?:\]\]>[ \t\r\n]*+)?(?=[<"\']|\z)/i';

  /**
   * Camera Raw's namespace, whose values are never coordinates.
   *
   * Develop settings hold pairs of decimals (crs:ReferencePoint, focal
   * ranges) that read as degrees. A location name still counts in it.
   */
  private const CRS_NAMESPACE = 'http://ns.adobe.com/camera-raw-settings/1.0/';

  /**
   * The most coordinate values skipped for their namespace in one packet.
   *
   * A packet with more is treated as holding a location.
   */
  public const XMP_MAX_EXEMPT = 64;

  /**
   * How far back the element that owns a value is looked for, in bytes.
   */
  private const XMP_OWNER_WINDOW = 8192;

  /**
   * The largest XMP packet examined for a location.
   *
   * A larger one is treated as holding a location: location-only cleaning
   * drops it rather than reading it.
   */
  public const XMP_SCAN_LIMIT = 1048576;

  /**
   * The most location properties edited out of one packet.
   *
   * Real packets have a handful; a packet with more is dropped whole.
   */
  private const XMP_MAX_EDITS = 64;

  /**
   * Identifies the image format from its leading bytes.
   *
   * @return string|null
   *   'jpeg', 'png', 'webp', 'gif', 'avif', 'heif', or NULL.
   */
  public static function detectFormat(string $bytes): ?string {
    if (str_starts_with($bytes, self::JPEG_SOI . "\xFF")) {
      return 'jpeg';
    }
    if (str_starts_with($bytes, self::PNG_SIGNATURE)) {
      return 'png';
    }
    if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
      return 'webp';
    }
    if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
      return 'gif';
    }
    if (strlen($bytes) >= 16 && substr($bytes, 4, 4) === 'ftyp') {
      $size = self::u32be($bytes, 0);
      $brands = substr($bytes, 8, max(0, min($size, 64) - 8));
      if (str_contains($brands, 'avif') || str_contains($brands, 'avis')) {
        return 'avif';
      }
      foreach (['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1'] as $brand) {
        if (str_contains($brands, $brand)) {
          return 'heif';
        }
      }
    }
    return NULL;
  }

  /**
   * Reports the metadata in a file without changing it.
   */
  public function inspect(string $bytes): MetadataReport {
    return match (self::detectFormat($bytes)) {
      'jpeg' => $this->walkJpeg($bytes, FALSE)[0],
      'png' => $this->walkPng($bytes, FALSE)[0],
      'webp' => $this->walkWebp($bytes, FALSE)[0],
      'gif' => $this->inspectGif($bytes),
      // An image sequence ('avis' as the major brand, as browsers read it)
      // plays; the toolkit would keep its first frame only.
      'avif' => new MetadataReport('avif', found: self::heifMetadata($bytes), animated: substr($bytes, 8, 4) === 'avis'),
      'heif' => new MetadataReport('heif', found: self::heifMetadata($bytes)),
      default => new MetadataReport(self::detectFormat($bytes)),
    };
  }

  /**
   * The metadata items a HEIF or AVIF container declares.
   *
   * Only the item list is read (meta, then iinf, then each infe of version 2
   * or 3): an 'Exif' item, and a 'mime' item of type application/rdf+xml,
   * which is XMP. Nothing is removed from these formats; this lets the
   * caller say so. Every box is bounds-checked and the walk is bounded.
   *
   * @return list<string>
   *   MetadataReport::EXIF and MetadataReport::XMP, as found.
   */
  private static function heifMetadata(string $b): array {
    $meta = self::childBox($b, 0, strlen($b), 'meta');
    // A full box: version and flags come first.
    $iinf = $meta === NULL ? NULL : self::childBox($b, $meta[0] + 4, $meta[1], 'iinf');
    if ($iinf === NULL || $iinf[0] >= $iinf[1]) {
      return [];
    }
    $found = [];
    $pos = $iinf[0] + 4 + (ord($b[$iinf[0]]) === 0 ? 2 : 4);
    for ($boxes = 0; $boxes < 4096 && $pos + 16 <= $iinf[1]; $boxes++) {
      $size = self::u32be($b, $pos);
      if ($size < 8 || $size > $iinf[1] - $pos) {
        break;
      }
      $version = ord($b[$pos + 8]);
      if (substr($b, $pos + 4, 4) === 'infe' && ($version === 2 || $version === 3)) {
        $at = $pos + 12 + ($version === 2 ? 4 : 6);
        $type = substr($b, $at, 4);
        if ($type === 'Exif') {
          $found[] = MetadataReport::EXIF;
        }
        elseif ($type === 'mime' && str_contains(strtolower(substr($b, $at + 4, $pos + $size - $at - 4)), "application/rdf+xml")) {
          $found[] = MetadataReport::XMP;
        }
      }
      $pos += $size;
    }
    return array_values(array_unique($found));
  }

  /**
   * Finds a box among the boxes between two offsets.
   *
   * @return array{0: int, 1: int}|null
   *   Where the box's body starts and ends, or NULL when it is not there.
   */
  private static function childBox(string $b, int $from, int $to, string $type): ?array {
    $pos = $from;
    for ($boxes = 0; $boxes < 4096 && $pos + 8 <= $to; $boxes++) {
      $size = self::u32be($b, $pos);
      $header = 8;
      if ($size === 1) {
        // A 64-bit size; only one that fits in the file is followed.
        $size = self::u32be($b, $pos + 8) === 0 ? self::u32be($b, $pos + 12) : 0;
        $header = 16;
      }
      elseif ($size === 0) {
        $size = $to - $pos;
      }
      if ($size < $header || $size > $to - $pos) {
        return NULL;
      }
      if (substr($b, $pos + 4, 4) === $type) {
        return [$pos + $header, $pos + $size];
      }
      $pos += $size;
    }
    return NULL;
  }

  /**
   * Returns the file with its metadata removed.
   *
   * @param string $bytes
   *   The file contents.
   * @param int $orientation
   *   An EXIF orientation to keep (2 to 8) in a minimal EXIF block that holds
   *   nothing else, so the picture still displays upright; 1 to keep none.
   * @param bool $location_only
   *   Remove only coordinates: the GPS directory in EXIF is zeroed in place,
   *   XMP location properties are blanked out (see removeXmpLocation()),
   *   multi-picture extras (which carry their own GPS) are dropped, and
   *   everything else, such as creator, rights and textual places, is kept.
   *
   * @return string|null
   *   The cleaned file, or NULL when the format is not supported or its
   *   metadata section cannot be walked.
   */
  public function strip(string $bytes, int $orientation = 1, bool $location_only = FALSE): ?string {
    [$report, $output] = match (self::detectFormat($bytes)) {
      'jpeg' => $this->walkJpeg($bytes, TRUE, $orientation, $location_only),
      'png' => $this->walkPng($bytes, TRUE, $orientation, $location_only),
      'webp' => $this->walkWebp($bytes, TRUE, $orientation, $location_only),
      default => [NULL, NULL],
    };
    return $report instanceof MetadataReport && $report->headerComplete ? $output : NULL;
  }

  /**
   * TIFF-structured EXIF holding only an orientation tag.
   */
  public static function orientationTiff(int $orientation): string {
    return "MM\x00\x2A" . pack('N', 8)
      . pack('n', 1)
      . pack('nnN', 0x0112, 3, 1) . pack('n', $orientation) . "\x00\x00"
      . pack('N', 0);
  }

  /**
   * Builds an EXIF APP1 segment that holds only the orientation tag.
   */
  public static function orientationSegment(int $orientation): string {
    $payload = "Exif\x00\x00" . self::orientationTiff($orientation);
    return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
  }

  /**
   * Copies a JPEG's RGB ICC color profile into another JPEG that has none.
   *
   * The image toolkit drops the profile when it rotates or resizes, but keeps
   * the pixel values, so a Display P3 photo would otherwise be read as sRGB
   * and look washed out. Only an RGB profile is copied: the toolkit writes
   * RGB pixels, so a CMYK or gray profile would describe the wrong channels,
   * and strict readers refuse such a file.
   *
   * @param string $from
   *   The original JPEG.
   * @param string $to
   *   The re-encoded JPEG.
   *
   * @return string
   *   $to with the profile segments inserted, or unchanged.
   */
  public static function copyIccProfile(string $from, string $to): string {
    if (self::detectFormat($from) !== 'jpeg' || self::detectFormat($to) !== 'jpeg' || str_contains($to, "ICC_PROFILE\x00")) {
      return $to;
    }
    $segments = '';
    $color_space = '';
    $pos = 2;
    $len = strlen($from);
    while ($pos + 4 <= $len && $from[$pos] === "\xFF") {
      $marker = ord($from[$pos + 1]);
      $seg_len = self::u16be($from, $pos + 2);
      if ($marker === 0xDA || $seg_len < 2 || $pos + 2 + $seg_len > $len) {
        break;
      }
      if ($marker === 0xE2 && substr($from, $pos + 4, 12) === "ICC_PROFILE\x00") {
        $segments .= substr($from, $pos, $seg_len + 2);
        // The first chunk holds the profile header; its color space is at
        // byte 16 of the profile, after the 14-byte chunk header.
        if (ord($from[$pos + 16] ?? "\x00") === 1) {
          $color_space = substr($from, $pos + 4 + 14 + 16, 4);
        }
      }
      $pos += 2 + $seg_len;
    }
    if ($segments === '' || $color_space !== 'RGB ') {
      return $to;
    }
    $at = 2;
    if (substr($to, 2, 2) === "\xFF\xE0") {
      $at = 4 + self::u16be($to, 4);
    }
    return substr($to, 0, $at) . $segments . substr($to, $at);
  }

  /**
   * Carries a JPEG's EXIF, XMP and IPTC into a re-encoded copy of it.
   *
   * Used when a field keeps metadata and the server had to rotate or resize:
   * the image toolkit writes none. The orientation is set to the one given
   * (1 when the toolkit already turned the pixels upright), in EXIF and in
   * XMP, so the picture is not turned twice.
   *
   * @param string $from
   *   The original JPEG.
   * @param string $to
   *   The re-encoded JPEG.
   * @param int $orientation
   *   The orientation the copy should declare, 1 to 8.
   *
   * @return string
   *   $to with the metadata segments inserted, or unchanged.
   */
  public static function copyJpegMetadata(string $from, string $to, int $orientation = 1): string {
    if (self::detectFormat($from) !== 'jpeg' || self::detectFormat($to) !== 'jpeg') {
      return $to;
    }
    $segments = '';
    $pos = 2;
    $len = strlen($from);
    while ($pos + 4 <= $len && $from[$pos] === "\xFF") {
      $marker = ord($from[$pos + 1]);
      $seg_len = self::u16be($from, $pos + 2);
      if ($marker === 0xDA || $seg_len < 2 || $pos + 2 + $seg_len > $len) {
        break;
      }
      $payload = substr($from, $pos + 4, $seg_len - 2);
      if ($marker === 0xE1 && str_starts_with($payload, "Exif\x00\x00")) {
        $payload = "Exif\x00\x00" . self::setOrientation(substr($payload, 6), $orientation);
      }
      elseif ($marker === 0xE1 && str_starts_with($payload, 'http://ns.adobe.com/')) {
        // The packet is UTF-8; only the ASCII digit changes.
        $payload = (string) preg_replace('/(tiff:Orientation="|<tiff:Orientation>)[1-8]/', '${1}' . $orientation, $payload);
      }
      elseif ($marker !== 0xED) {
        $pos += 2 + $seg_len;
        continue;
      }
      $segments .= "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
      $pos += 2 + $seg_len;
    }
    if ($segments === '') {
      return $to;
    }
    $at = 2;
    if (substr($to, 2, 2) === "\xFF\xE0") {
      $at = 4 + self::u16be($to, 4);
    }
    return substr($to, 0, $at) . $segments . substr($to, $at);
  }

  /**
   * Sets the orientation tag in TIFF-structured EXIF, where it exists.
   */
  private static function setOrientation(string $tiff, int $orientation): string {
    $header = self::tiffHeader($tiff);
    if ($header === NULL) {
      return $tiff;
    }
    [$u16, , $ifd, $count] = $header;
    $value = str_starts_with($tiff, 'II') ? pack('v', $orientation) : pack('n', $orientation);
    for ($i = 0; $i < $count; $i++) {
      $entry = $ifd + 2 + $i * 12;
      if ($u16($entry) === 0x0112 && $u16($entry + 2) === 3) {
        $tiff = substr_replace($tiff, $value, $entry + 8, 2);
      }
    }
    return $tiff;
  }

  /**
   * Walks a JPEG's segments, optionally writing the cleaned file.
   *
   * @return array{0: \Drupal\client_side_media\Metadata\MetadataReport, 1: string|null}
   *   The report and, when $write is TRUE and the metadata section was
   *   walked, the cleaned bytes.
   */
  private function walkJpeg(string $b, bool $write, int $keep_orientation = 1, bool $location_only = FALSE): array {
    $len = strlen($b);
    $out = self::JPEG_SOI;
    $pos = 2;
    $found = [];
    $orientation = 1;
    $exif_seen = FALSE;
    $in_scan = FALSE;
    // In location-only mode the camera's own EXIF block is kept, orientation
    // included, so no minimal block is needed.
    $exif_written = $location_only || !($keep_orientation >= 2 && $keep_orientation <= 8);
    $header_complete = FALSE;
    $well_formed = FALSE;

    while ($pos < $len) {
      if ($in_scan) {
        // Entropy-coded data: a 0xFF followed by 0x00 or a restart marker is
        // part of the data; anything else starts the next marker.
        $start = $pos;
        $marker_at = NULL;
        while (($ff = strpos($b, "\xFF", $pos)) !== FALSE && $ff + 1 < $len) {
          $next = ord($b[$ff + 1]);
          if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
            $pos = $ff + 2;
            continue;
          }
          if ($next === 0xFF) {
            $pos = $ff + 1;
            continue;
          }
          $marker_at = $ff;
          break;
        }
        if ($marker_at === NULL) {
          // Cut short inside the picture: keep what there is.
          $header_complete = $header_complete && !self::holdsMetadata($b, $start, $len, 'jpeg');
          if ($write) {
            $out .= substr($b, $start);
          }
          break;
        }
        if ($write) {
          $out .= substr($b, $start, $marker_at - $start);
        }
        $pos = $marker_at;
        $in_scan = FALSE;
        continue;
      }

      $segment_start = $pos;
      if ($b[$pos] !== "\xFF") {
        $header_complete = $header_complete && !self::holdsMetadata($b, $segment_start, $len, 'jpeg');
        if ($header_complete && $write) {
          $out .= substr($b, $segment_start);
        }
        break;
      }
      while ($pos < $len && $b[$pos] === "\xFF") {
        $pos++;
      }
      if ($pos >= $len) {
        break;
      }
      $marker = ord($b[$pos]);
      $pos++;

      if ($marker === 0xD9) {
        if ($write) {
          $out .= "\xFF\xD9";
        }
        if ($pos < $len) {
          // Data after the first image: multi-picture extras such as HDR gain
          // maps and depth maps, each with EXIF of its own, or vendor
          // trailers. Dropped in every mode.
          $found[] = str_contains(substr($b, $pos, 65536), self::JPEG_SOI . "\xFF") ? MetadataReport::EXTRA_IMAGES : MetadataReport::TRAILER;
        }
        $well_formed = TRUE;
        break;
      }
      if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01 || $marker === 0xD8) {
        if ($write) {
          $out .= "\xFF" . chr($marker);
        }
        continue;
      }
      $seg_len = $pos + 2 <= $len ? self::u16be($b, $pos) : 0;
      if ($seg_len < 2 || $pos + $seg_len > $len) {
        $header_complete = $header_complete && !self::holdsMetadata($b, $segment_start, $len, 'jpeg');
        if ($header_complete && $write) {
          $out .= substr($b, $segment_start);
        }
        break;
      }
      $payload = substr($b, $pos + 2, $seg_len - 2);
      $kept = $this->classifyJpegSegment($marker, $payload, $found, $orientation, $exif_seen, $location_only);
      if ($write && $kept !== NULL) {
        if (!$exif_written && $marker !== 0xE0) {
          $out .= self::orientationSegment($keep_orientation);
          $exif_written = TRUE;
        }
        $out .= "\xFF" . chr($marker) . pack('n', strlen($kept) + 2) . $kept;
      }
      $pos += $seg_len;
      if ($marker === 0xDA) {
        $in_scan = TRUE;
        $header_complete = TRUE;
      }
    }

    $report = new MetadataReport('jpeg', $well_formed, $orientation, array_values(array_unique($found)), FALSE, $header_complete);
    return [$report, $write && $header_complete ? $out : NULL];
  }

  /**
   * Decides what of a JPEG segment is kept, recording what it holds.
   *
   * @param int $marker
   *   The marker byte.
   * @param string $payload
   *   The segment payload, after the length.
   * @param list<string> $found
   *   Kinds of metadata found so far; appended to.
   * @param int $orientation
   *   The EXIF orientation; set from the first EXIF segment, as decoders do.
   * @param bool $exif_seen
   *   Whether an EXIF segment was already read.
   * @param bool $location_only
   *   Whether only location is being removed.
   *
   * @return string|null
   *   The payload to write, possibly changed, or NULL to drop the segment.
   */
  private function classifyJpegSegment(int $marker, string $payload, array &$found, int &$orientation, bool &$exif_seen, bool $location_only): ?string {
    if ($marker === 0xFE) {
      $found[] = MetadataReport::COMMENT;
      return $location_only ? $payload : NULL;
    }
    if ($marker < 0xE0 || $marker > 0xEF) {
      return $payload;
    }
    if ($marker === 0xE0 && str_starts_with($payload, "JFIF\x00")) {
      // The header may carry an uncompressed thumbnail after its 14 bytes,
      // sized by its last two: that goes, the header stays.
      if (strlen($payload) < 14 || (strlen($payload) === 14 && substr($payload, 12, 2) === "\x00\x00")) {
        return $payload;
      }
      $found[] = MetadataReport::THUMBNAIL;
      return $location_only ? $payload : substr($payload, 0, 12) . "\x00\x00";
    }
    if ($marker === 0xE2 && str_starts_with($payload, "ICC_PROFILE\x00")) {
      return $payload;
    }
    if ($marker === 0xEE && str_starts_with($payload, 'Adobe')) {
      return $payload;
    }
    if ($marker === 0xE1 && str_starts_with($payload, "Exif\x00\x00")) {
      $read = 1;
      if ($this->readTiff(substr($payload, 6), $found, $read)) {
        $found[] = MetadataReport::EXIF;
      }
      if (!$exif_seen) {
        $orientation = $read;
        $exif_seen = TRUE;
      }
      $kept = $location_only ? self::zeroGps(substr($payload, 6)) : NULL;
      return $kept === NULL ? NULL : "Exif\x00\x00" . $kept;
    }
    if ($marker === 0xE1 && str_starts_with($payload, 'http://ns.adobe.com/')) {
      $found[] = MetadataReport::XMP;
      $located = self::xmpHasLocation($payload);
      if ($located) {
        $found[] = MetadataReport::LOCATION;
      }
      if (!$location_only) {
        return NULL;
      }
      return self::locationOnlyXmp($payload, $located);
    }
    if ($marker === 0xEB) {
      // JUMBF, which carries Content Credentials (C2PA): these can record the
      // location and cannot be edited, so they go in every mode.
      $found[] = MetadataReport::OTHER;
      if (self::blockHasLocation($payload)) {
        $found[] = MetadataReport::LOCATION;
      }
      return NULL;
    }
    if ($marker === 0xE2 && str_starts_with($payload, "MPF\x00")) {
      // Multi-picture extras carry their own EXIF and GPS: dropped in every
      // mode, with the images after the end of the first one.
      $found[] = MetadataReport::EXTRA_IMAGES;
      return NULL;
    }
    if ($marker === 0xE0 && str_starts_with($payload, "JFXX\x00")) {
      $found[] = MetadataReport::THUMBNAIL;
      return $location_only ? $payload : NULL;
    }
    // IPTC sits in Photoshop's image resources, which can also hold EXIF
    // and XMP; any other segment can hold an XMP packet behind a header of
    // its own, such as the older "XMP\0://ns.adobe.com/xap/1.0/". Neither is
    // edited: one that records a location goes whole.
    $found[] = $marker === 0xED ? MetadataReport::IPTC : MetadataReport::OTHER;
    $located = $marker === 0xED ? $this->resourcesHaveLocation($payload) : self::blockHasLocation($payload);
    if ($located) {
      $found[] = MetadataReport::LOCATION;
    }
    return $location_only && !$located ? $payload : NULL;
  }

  /**
   * Whether Photoshop image resources (JPEG's APP13) record a location.
   *
   * The resources are walked; EXIF is read for GPS and XMP as everywhere
   * else. Resources that cannot be walked to their end (cut short, or split
   * across segments) count as a location when they name an EXIF or XMP
   * resource, or when the walk cannot even start.
   *
   * @param string $payload
   *   The APP13 payload.
   */
  private function resourcesHaveLocation(string $payload): bool {
    $header = "Photoshop 3.0\x00";
    if (!str_starts_with($payload, $header)) {
      // Older Photoshop wrote "Adobe_CM" here: no EXIF or XMP.
      return FALSE;
    }
    $len = strlen($payload);
    $pos = strlen($header);
    while ($pos + 12 <= $len && substr($payload, $pos, 4) === '8BIM') {
      $id = self::u16be($payload, $pos + 4);
      // A Pascal string name, padded to an even length with its length byte.
      $size_at = $pos + 6 + ((ord($payload[$pos + 6]) + 2) & ~1);
      $size = self::u32be($payload, $size_at);
      $data_at = $size_at + 4;
      if ($data_at > $len || $size > $len - $data_at) {
        break;
      }
      $data = substr($payload, $data_at, $size);
      if (in_array($id, self::IRB_EXIF, TRUE)) {
        $exif = [];
        $orientation = 1;
        $this->readTiff(str_starts_with($data, "Exif\x00\x00") ? substr($data, 6) : $data, $exif, $orientation);
        if (in_array(MetadataReport::LOCATION, $exif, TRUE)) {
          return TRUE;
        }
      }
      elseif ($id === self::IRB_XMP && self::xmpHasLocation($data)) {
        return TRUE;
      }
      $pos = $data_at + $size + ($size & 1);
    }
    if (trim(substr($payload, $pos), "\x00") === '') {
      return FALSE;
    }
    if ($pos === strlen($header)) {
      return TRUE;
    }
    foreach ([...self::IRB_EXIF, self::IRB_XMP] as $id) {
      if (str_contains(substr($payload, $pos), '8BIM' . pack('n', $id))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Walks a PNG's chunks, optionally writing the cleaned file.
   *
   * @return array{0: \Drupal\client_side_media\Metadata\MetadataReport, 1: string|null}
   *   The report and, when $write is TRUE, the cleaned bytes.
   */
  private function walkPng(string $b, bool $write, int $keep_orientation = 1, bool $location_only = FALSE): array {
    $len = strlen($b);
    $out = self::PNG_SIGNATURE;
    $pos = 8;
    $found = [];
    $orientation = 1;
    $exif_seen = FALSE;
    $well_formed = FALSE;
    $animated = FALSE;
    $header_complete = TRUE;
    $add_orientation = !$location_only && $keep_orientation >= 2 && $keep_orientation <= 8;

    while ($pos + 12 <= $len) {
      $chunk_len = self::u32be($b, $pos);
      $type = substr($b, $pos + 4, 4);
      if ($chunk_len > $len - $pos - 12) {
        // Cut short, or a bogus length: keep the rest as it is, unless it is
        // a chunk that would have been dropped.
        if (self::isPngPictureChunk($type)) {
          $header_complete = !self::holdsMetadata($b, $pos, $len, 'png');
          if ($write) {
            $out .= substr($b, $pos);
          }
        }
        $pos = $len;
        break;
      }
      $total = 12 + $chunk_len;
      if ($type === 'acTL') {
        $animated = TRUE;
      }
      if (in_array($type, self::PNG_METADATA_CHUNKS, TRUE)) {
        $data = substr($b, $pos + 8, $chunk_len);
        $keep = NULL;
        if ($type === 'eXIf') {
          $read = 1;
          if ($this->readTiff($data, $found, $read)) {
            $found[] = MetadataReport::EXIF;
          }
          if (!$exif_seen) {
            $orientation = $read;
            $exif_seen = TRUE;
          }
          $keep = $location_only ? self::zeroGps($data) : NULL;
        }
        elseif ($type !== 'tIME' && str_starts_with($data, self::PNG_XMP_KEYWORD)) {
          $found[] = MetadataReport::XMP;
          // A compressed packet cannot be read here, so it is assumed to hold
          // a location, and never kept by location-only cleaning. In iTXt
          // the byte after the keyword is the compression flag; zTXt is
          // always compressed.
          $compressed = $type === 'zTXt' || ($type === 'iTXt' && ($data[18] ?? "\x00") !== "\x00");
          $located = $compressed || self::xmpHasLocation($data);
          if ($located) {
            $found[] = MetadataReport::LOCATION;
          }
          $keep = $location_only && !$compressed ? self::locationOnlyXmp($data, $located) : NULL;
        }
        else {
          $found[] = MetadataReport::TEXT;
          // EXIF or XMP as a raw profile is assumed to hold a location, as a
          // compressed XMP packet is, and never kept by location-only
          // cleaning.
          $raw = $type !== 'tIME' && preg_match(self::PNG_RAW_PROFILE, substr($data, 0, 80)) === 1;
          if ($raw) {
            $found[] = MetadataReport::LOCATION;
          }
          $keep = $location_only && !$raw ? $data : NULL;
        }
        if ($write && $keep !== NULL) {
          $out .= self::pngChunk($type, $keep);
        }
      }
      elseif (!self::isPngPictureChunk($type)) {
        $found[] = MetadataReport::OTHER;
        if (self::blockHasLocation(substr($b, $pos + 8, $chunk_len))) {
          $found[] = MetadataReport::LOCATION;
        }
      }
      elseif ($write) {
        $out .= substr($b, $pos, $total);
        if ($type === 'IHDR' && $add_orientation) {
          $out .= self::pngChunk('eXIf', self::orientationTiff($keep_orientation));
        }
      }
      $pos += $total;
      if ($type === 'IEND') {
        if ($pos < $len) {
          $found[] = MetadataReport::TRAILER;
        }
        $well_formed = TRUE;
        break;
      }
    }
    if (!$well_formed && $pos < $len) {
      // Fewer than 12 bytes left: a fragment, kept as it is.
      $header_complete = !self::holdsMetadata($b, $pos, $len, 'png');
      if ($write) {
        $out .= substr($b, $pos);
      }
    }

    $report = new MetadataReport('png', $well_formed, $orientation, array_values(array_unique($found)), $animated, $header_complete);
    return [$report, $write && $header_complete ? $out : NULL];
  }

  /**
   * Walks a WebP's RIFF chunks, optionally writing the cleaned file.
   *
   * @return array{0: \Drupal\client_side_media\Metadata\MetadataReport, 1: string|null}
   *   The report and, when $write is TRUE, the cleaned bytes.
   */
  private function walkWebp(string $b, bool $write, int $keep_orientation = 1, bool $location_only = FALSE): array {
    $len = strlen($b);
    $riff_end = min($len, 8 + self::u32le($b, 4));
    $pos = 12;
    $found = [];
    $orientation = 1;
    $exif_seen = FALSE;
    $body = '';
    $well_formed = TRUE;
    $animated = FALSE;
    $has_vp8x = FALSE;
    $add_orientation = !$location_only && $keep_orientation >= 2 && $keep_orientation <= 8;
    $exif_kept = FALSE;
    $xmp_kept = FALSE;
    $vp8x_at = -1;
    $header_complete = TRUE;

    while ($pos < $riff_end) {
      $fourcc = substr($b, $pos, 4);
      $size = $pos + 8 <= $riff_end ? self::u32le($b, $pos + 4) : 0;
      if ($pos + 8 > $riff_end || $size > $riff_end - $pos - 8) {
        // Cut short: keep the rest as it is, unless it would have been
        // dropped.
        $well_formed = FALSE;
        if (in_array($fourcc, self::WEBP_PICTURE_CHUNKS, TRUE)) {
          $header_complete = !self::holdsMetadata($b, $pos, $riff_end, 'webp');
          if ($write) {
            $body .= substr($b, $pos, $riff_end - $pos);
          }
        }
        break;
      }
      $data = substr($b, $pos + 8, $size);
      $pad = $size & 1 ? "\x00" : '';
      if ($fourcc === 'VP8X' && $size >= 1) {
        $has_vp8x = TRUE;
        $animated = (ord($data[0]) & 0x02) !== 0;
      }
      if ($fourcc === 'EXIF') {
        $tiff = str_starts_with($data, "Exif\x00\x00") ? substr($data, 6) : $data;
        $read = 1;
        if ($this->readTiff($tiff, $found, $read)) {
          $found[] = MetadataReport::EXIF;
        }
        if (!$exif_seen) {
          $orientation = $read;
          $exif_seen = TRUE;
        }
        $kept = $write && $location_only ? self::zeroGps($tiff) : NULL;
        if ($kept !== NULL) {
          $kept = str_starts_with($data, "Exif\x00\x00") ? "Exif\x00\x00" . $kept : $kept;
          $body .= 'EXIF' . pack('V', strlen($kept)) . $kept . (strlen($kept) & 1 ? "\x00" : '');
          $exif_kept = TRUE;
        }
      }
      elseif ($fourcc === 'XMP ') {
        $found[] = MetadataReport::XMP;
        $located = self::xmpHasLocation($data);
        if ($located) {
          $found[] = MetadataReport::LOCATION;
        }
        $kept_xmp = $location_only ? self::locationOnlyXmp($data, $located) : NULL;
        if ($write && $kept_xmp !== NULL) {
          $body .= $fourcc . pack('V', strlen($kept_xmp)) . $kept_xmp . (strlen($kept_xmp) & 1 ? "\x00" : '');
          $xmp_kept = TRUE;
        }
      }
      elseif (!in_array($fourcc, self::WEBP_PICTURE_CHUNKS, TRUE)) {
        $found[] = MetadataReport::OTHER;
        if (self::blockHasLocation($data)) {
          $found[] = MetadataReport::LOCATION;
        }
      }
      elseif ($write) {
        if ($fourcc === 'VP8X') {
          $vp8x_at = strlen($body);
        }
        $body .= $fourcc . pack('V', $size) . $data . $pad;
      }
      $pos += 8 + $size + ($size & 1);
    }
    if ($riff_end < $len) {
      $found[] = MetadataReport::TRAILER;
    }

    $output = NULL;
    if ($write && $header_complete) {
      if ($add_orientation && $has_vp8x) {
        $tiff = self::orientationTiff($keep_orientation);
        $body .= 'EXIF' . pack('V', strlen($tiff)) . $tiff;
        $exif_kept = TRUE;
      }
      if ($vp8x_at >= 0) {
        // The EXIF (0x08) and XMP (0x04) flags say whether those chunks exist.
        $flags = ord($body[$vp8x_at + 8]) & ~0x0C;
        $flags |= ($exif_kept ? 0x08 : 0) | ($xmp_kept ? 0x04 : 0);
        $body[$vp8x_at + 8] = chr($flags);
      }
      $output = 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
    }

    $report = new MetadataReport('webp', $well_formed, $orientation, array_values(array_unique($found)), $animated, $header_complete);
    return [$report, $output];
  }

  /**
   * Reports a GIF: whether it is animated. GIF metadata is not removed.
   */
  private function inspectGif(string $b): MetadataReport {
    $len = strlen($b);
    $pos = 13;
    if ($len > 10 && (ord($b[10]) & 0x80)) {
      $pos += 3 * (2 ** ((ord($b[10]) & 0x07) + 1));
    }
    $frames = 0;
    $well_formed = FALSE;
    $skip = static function (int $at) use ($b, $len): int {
      while ($at < $len && ord($b[$at]) !== 0) {
        $at += ord($b[$at]) + 1;
      }
      return $at + 1;
    };
    for ($blocks = 0; $pos < $len; $blocks++) {
      if ($blocks >= self::MAX_GIF_BLOCKS) {
        // Too many blocks to read on: browsers would play on past them, so
        // the GIF is treated as animated and never decoded.
        $frames = max($frames, 2);
        break;
      }
      $block = ord($b[$pos]);
      if ($block === 0x3B) {
        $well_formed = TRUE;
        break;
      }
      if ($block === 0x21) {
        $pos = $skip($pos + 2);
      }
      elseif ($block === 0x2C && $pos + 10 <= $len) {
        $frames++;
        if ($frames > 1) {
          break;
        }
        $at = $pos + 10;
        if (ord($b[$pos + 9]) & 0x80) {
          $at += 3 * (2 ** ((ord($b[$pos + 9]) & 0x07) + 1));
        }
        $pos = $skip($at + 1);
      }
      else {
        break;
      }
    }
    return new MetadataReport('gif', $well_formed || $frames > 1, 1, [], $frames > 1, FALSE);
  }

  /**
   * Reads orientation, GPS and thumbnail presence from TIFF-structured EXIF.
   *
   * @param string $tiff
   *   EXIF data starting at the TIFF header.
   * @param list<string> $found
   *   Kinds of metadata found so far; appended to.
   * @param int $orientation
   *   Set to the orientation tag's value when it is valid.
   *
   * @return bool
   *   FALSE when the EXIF holds nothing but the orientation tag, as the block
   *   strip() writes does: that alone is not personal data, and counting it
   *   would make cleaned files look uncleaned. TRUE otherwise, including for
   *   EXIF that cannot be read, which also counts as a location: readers
   *   still take what they can from a directory that runs past the end, so
   *   it may well hold the GPS pointer this cannot see.
   */
  private function readTiff(string $tiff, array &$found, int &$orientation): bool {
    $header = self::tiffHeader($tiff);
    if ($header === NULL) {
      $found[] = MetadataReport::LOCATION;
      return TRUE;
    }
    [$u16, $u32, $ifd, $count] = $header;
    $len = strlen($tiff);
    $only_orientation = $count === 1 && $u16($ifd + 2) === 0x0112;
    for ($i = 0; $i < $count; $i++) {
      $entry = $ifd + 2 + $i * 12;
      $tag = $u16($entry);
      if ($tag === 0x0112 && $u16($entry + 2) === 3) {
        $value = $u16($entry + 8);
        if ($value >= 1 && $value <= 8) {
          $orientation = $value;
        }
      }
      elseif ($tag === 0x8825) {
        $gps = $u32($entry + 8);
        if ($this->gpsIfdHasCoordinates($gps, $len, $u16)) {
          $found[] = MetadataReport::LOCATION;
        }
      }
    }
    $next = $ifd + 2 + $count * 12;
    if ($next + 4 <= $len && $u32($next) !== 0) {
      $found[] = MetadataReport::THUMBNAIL;
      return TRUE;
    }
    return !$only_orientation;
  }

  /**
   * Reads a TIFF header and IFD0's entry count, bounds-checked.
   *
   * @return array{0: \Closure(int): int, 1: \Closure(int): int, 2: int, 3: int}|null
   *   Readers for 16 and 32-bit values in the TIFF's byte order, IFD0's
   *   offset and its entry count; NULL when the header is unusable.
   */
  private static function tiffHeader(string $tiff): ?array {
    $len = strlen($tiff);
    if ($len < 8) {
      return NULL;
    }
    $order = substr($tiff, 0, 2);
    if ($order !== 'II' && $order !== 'MM') {
      return NULL;
    }
    $le = $order === 'II';
    $u16 = static fn(int $at): int => $le ? self::u16le($tiff, $at) : self::u16be($tiff, $at);
    $u32 = static fn(int $at): int => $le ? self::u32le($tiff, $at) : self::u32be($tiff, $at);
    if ($u16(2) !== 42) {
      return NULL;
    }
    $ifd = $u32(4);
    if ($ifd < 8 || $ifd + 2 > $len) {
      return NULL;
    }
    $count = min($u16($ifd), self::MAX_IFD_ENTRIES);
    if ($ifd + 2 + $count * 12 > $len) {
      return NULL;
    }
    return [$u16, $u32, $ifd, $count];
  }

  /**
   * Returns TIFF-structured EXIF with its GPS directory emptied.
   *
   * The GPS IFD's entries, and the values they point to, are overwritten
   * with zeros in place, so every other offset stays valid and the rest of
   * the EXIF (camera, date, creator, rights) is untouched.
   *
   * @return string|null
   *   The EXIF, or NULL when its first directory cannot be read, so the GPS
   *   pointer cannot be found: the block must then go whole.
   */
  private static function zeroGps(string $tiff): ?string {
    $header = self::tiffHeader($tiff);
    if ($header === NULL) {
      return NULL;
    }
    [$u16, $u32, $ifd, $count] = $header;
    $len = strlen($tiff);
    // Bytes per value for each TIFF field type, 1 to 13.
    $sizes = array_combine(range(1, 13), [1, 1, 2, 4, 8, 1, 1, 2, 4, 8, 4, 8, 4]);
    for ($i = 0; $i < $count; $i++) {
      $entry = $ifd + 2 + $i * 12;
      if ($u16($entry) !== 0x8825) {
        continue;
      }
      $gps = $u32($entry + 8);
      if ($gps < 8 || $gps + 2 > $len) {
        continue;
      }
      $gps_count = min($u16($gps), self::MAX_IFD_ENTRIES);
      for ($j = 0; $j < $gps_count && $gps + 2 + ($j + 1) * 12 <= $len; $j++) {
        $at = $gps + 2 + $j * 12;
        $bytes = ($sizes[$u16($at + 2)] ?? 1) * $u32($at + 4);
        if ($bytes > 4) {
          $data = $u32($at + 8);
          if ($data >= 8 && $data < $len) {
            $bytes = min($bytes, $len - $data);
            $tiff = substr_replace($tiff, str_repeat("\x00", $bytes), $data, $bytes);
          }
        }
        $tiff = substr_replace($tiff, str_repeat("\x00", 12), $at, 12);
      }
      // An empty directory: no entries.
      $tiff = substr_replace($tiff, "\x00\x00", $gps, 2);
    }
    return $tiff;
  }

  /**
   * Whether a GPS IFD holds latitude or longitude, not just a version tag.
   *
   * @param int $offset
   *   The GPS IFD offset within the TIFF data.
   * @param int $len
   *   The TIFF data length.
   * @param \Closure(int): int $u16
   *   Reads a 16-bit value in the TIFF's byte order.
   */
  private function gpsIfdHasCoordinates(int $offset, int $len, \Closure $u16): bool {
    if ($offset < 8 || $offset + 2 > $len) {
      // A pointer that cannot be followed still says location was recorded.
      return TRUE;
    }
    $count = min($u16($offset), self::MAX_IFD_ENTRIES);
    for ($i = 0; $i < $count && $offset + 2 + ($i + 1) * 12 <= $len; $i++) {
      $tag = $u16($offset + 2 + $i * 12);
      // GPSLatitudeRef, GPSLatitude, GPSLongitudeRef, GPSLongitude, and the
      // destination and area tags that also locate the photo.
      if (($tag >= 1 && $tag <= 4) || ($tag >= 19 && $tag <= 22) || $tag === 28) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether bytes that were not walked carry a metadata signature.
   *
   * @param string $b
   *   The file.
   * @param int $from
   *   Where the part that was not walked starts.
   * @param int $to
   *   Where it ends.
   * @param string $format
   *   A key of TAIL_SIGNATURES.
   */
  private static function holdsMetadata(string $b, int $from, int $to, string $format): bool {
    foreach (self::TAIL_SIGNATURES[$format] as $signature) {
      $at = strpos($b, $signature, min($from, strlen($b)));
      if ($at !== FALSE && $at + strlen($signature) <= $to) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * What location-only cleaning keeps of an XMP packet, if anything.
   *
   * @param string $xmp
   *   The packet, with whatever header its container puts before it.
   * @param bool $located
   *   Whether xmpHasLocation() found a location in it.
   *
   * @return string|null
   *   The packet to keep, or NULL to drop it.
   */
  private static function locationOnlyXmp(string $xmp, bool $located): ?string {
    // Extended XMP splits one packet across segments, so a property can
    // straddle two of them, and a UTF-16 packet does not match the patterns
    // below: neither is edited, both are dropped.
    if (str_starts_with($xmp, 'http://ns.adobe.com/xmp/extension/') || self::isUtf16($xmp) || strlen($xmp) > self::XMP_SCAN_LIMIT) {
      return NULL;
    }
    return $located ? self::removeXmpLocation($xmp) : $xmp;
  }

  /**
   * Removes the location from an XMP packet, keeping everything else.
   *
   * Every property xmpLocationNames() finds is removed, as an attribute or as
   * an element with its content, and replaced with spaces of the same
   * length, so the packet keeps its size and stays well-formed XML.
   * Namespace declarations are left alone. Creator, rights, captions and
   * textual places (photoshop:City, Iptc4xmpCore:Location) are untouched.
   * If anything that looks like a location remains, such as coordinates under
   * another name, the whole packet must go. This removes structured location
   * data; it does not read free text such as a caption that gives a place's
   * coordinates in words, which only full removal guarantees to drop.
   *
   * @return string|null
   *   The packet without its location, or NULL when it must be dropped.
   */
  private static function removeXmpLocation(string $xmp): ?string {
    $names = self::xmpLocationNames($xmp);
    if ($names === NULL || count($names) > self::XMP_MAX_EDITS) {
      return NULL;
    }
    $len = strlen($xmp);
    $blanked = 0;
    foreach ($names as [$start, $end, $kind]) {
      if ($start < $blanked) {
        // Inside a property already removed.
        continue;
      }
      $from = $start - 1;
      if ($kind === 'attribute') {
        $at = $end + strspn($xmp, " \t\r\n", $end);
        $at += 1 + strspn($xmp, " \t\r\n", $at + 1);
        $quote = $xmp[$at] ?? '';
        $close = $quote === '"' || $quote === "'" ? strpos($xmp, $quote, $at + 1) : FALSE;
        if ($close === FALSE) {
          return NULL;
        }
        $to = $close;
      }
      elseif ($kind === 'element') {
        $gt = strpos($xmp, '>', $end);
        if ($gt === FALSE) {
          return NULL;
        }
        if ($xmp[$gt - 1] === '/') {
          $to = $gt;
        }
        else {
          $closing = stripos($xmp, '</' . substr($xmp, $start, $end - $start), $gt);
          $to = $closing === FALSE ? FALSE : strpos($xmp, '>', $closing);
          if ($to === FALSE) {
            return NULL;
          }
        }
      }
      else {
        // A closing tag whose element was not found: not something to edit.
        return NULL;
      }
      $xmp = substr_replace($xmp, str_repeat(' ', $to - $from + 1), $from, $to - $from + 1);
      $blanked = $to + 1;
    }
    return strlen($xmp) === $len && !self::xmpHasLocation($xmp) ? $xmp : NULL;
  }

  /**
   * Whether a block of a kind this does not read records a location.
   *
   * Content Credentials, vendor segments and chunks, and XMP behind a header
   * of its own are searched as an XMP packet is, which finds the names and
   * coordinate values XMP and JSON-LD use. A block over XMP_SCAN_LIMIT is
   * not searched: such blocks are vendor data, and every one is dropped by
   * full and location-only cleaning alike, so this only decides whether the
   * file is counted as holding a location.
   */
  private static function blockHasLocation(string $block): bool {
    return strlen($block) <= self::XMP_SCAN_LIMIT && self::xmpHasLocation($block);
  }

  /**
   * Whether an XMP packet records a location.
   *
   * A location property (see xmpLocationNames()), or a value that is a
   * coordinate (see XMP_COORDINATE_VALUE). A packet over XMP_SCAN_LIMIT is
   * assumed to hold one. Every step is linear in the packet's length.
   */
  private static function xmpHasLocation(string $xmp): bool {
    if (strlen($xmp) > self::XMP_SCAN_LIMIT) {
      return TRUE;
    }
    if (self::isUtf16($xmp)) {
      $xmp = str_replace("\x00", '', $xmp);
    }
    $names = self::xmpLocationNames($xmp);
    return $names === NULL || $names !== [] || self::xmpHasCoordinateValue($xmp);
  }

  /**
   * Whether any value in an XMP packet is a coordinate.
   *
   * Character references to ASCII characters are read first, so a value
   * written as "45.5231,&#xA;-122.6765" (the XMP Toolkit's newline in an
   * attribute) is seen as the toolkit's readers see it; a reference to a
   * no-break space becomes one.
   */
  private static function xmpHasCoordinateValue(string $xmp): bool {
    $xmp = self::xmpValueText($xmp);
    if ($xmp === NULL) {
      // The references could not be read: assume the worst.
      return TRUE;
    }
    $exempt = NULL;
    $skipped = 0;
    $offset = 0;
    while (($found = preg_match(self::XMP_COORDINATE_VALUE, $xmp, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
      $at = $match[0][1];
      $exempt ??= self::exemptPrefixes($xmp);
      if (!self::ownerIsExempt($xmp, $at, $exempt) || ++$skipped > self::XMP_MAX_EXEMPT) {
        return TRUE;
      }
      $offset = $at + strlen($match[0][0]);
    }
    // A pattern that fails to run (FALSE) counts as a match.
    return $found === FALSE;
  }

  /**
   * An XMP packet as its values read, for the coordinate check.
   *
   * Character references to ASCII characters, &quot; and &apos; are read
   * (the XMP Toolkit writes a line break in an attribute as &#xA;), a
   * reference to a no-break space or a degree sign becomes its UTF-8 bytes,
   * and a no-break space (UTF-8, or a lone byte from a UTF-16 packet whose
   * zero bytes were taken out) becomes a plain space.
   *
   * @return string|null
   *   The text, or NULL when the references could not be read.
   */
  private static function xmpValueText(string $xmp): ?string {
    if (str_contains($xmp, '&')) {
      $xmp = preg_replace_callback('/&#(?:[xX]([0-9a-fA-F]{1,6})|([0-9]{1,7}));|&(quot|apos);/i', static function (array $match): string {
        if (isset($match[3])) {
          return strtolower($match[3]) === 'quot' ? '"' : "'";
        }
        $code = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : (int) hexdec($match[1] ?? '0');
        return match (TRUE) {
          $code < 128 => chr($code),
          $code === 160 => "\xC2\xA0",
          $code === 176 => "\xC2\xB0",
          default => $match[0],
        };
      }, $xmp);
      if ($xmp === NULL) {
        return NULL;
      }
    }
    return str_replace(["\xC2\xA0", "\xA0"], ' ', $xmp);
  }

  /**
   * The prefixes a packet binds to Camera Raw's namespace, anywhere in it.
   *
   * @return array<string, true>
   *   The prefixes, as keys.
   */
  private static function exemptPrefixes(string $xmp): array {
    $prefixes = [];
    if (preg_match_all('#xmlns:([^ \t\r\n=/<>"\']{1,128})[ \t\r\n]*=[ \t\r\n]*["\']' . preg_quote(self::CRS_NAMESPACE, '#') . '["\']#', $xmp, $matches)) {
      foreach ($matches[1] as $prefix) {
        $prefixes[$prefix] = TRUE;
      }
    }
    return $prefixes;
  }

  /**
   * Whether the value starting at a delimiter belongs to an exempt namespace.
   *
   * For an attribute value, the attribute's name; for an element's text or a
   * list item, the nearest enclosing element that is not one of RDF's own
   * (rdf:li, rdf:Seq and the like), found by walking back over the tags
   * within XMP_OWNER_WINDOW bytes and stepping over closed siblings. A
   * value whose owner cannot be found that way is not exempt.
   *
   * @param string $xmp
   *   The packet, as xmpValueText() returns it.
   * @param int $at
   *   The offset of the value's delimiter.
   * @param array<string, true> $prefixes
   *   From exemptPrefixes().
   */
  private static function ownerIsExempt(string $xmp, int $at, array $prefixes): bool {
    if ($prefixes === []) {
      return FALSE;
    }
    $delimiter = $xmp[$at] ?? '';
    if ($delimiter === '"' || $delimiter === "'") {
      // An attribute, name = "value": up to 64 whitespace characters either
      // side of the '='.
      $k = $at - 1 - min(64, strspn(strrev(substr($xmp, max(0, $at - 64), min($at, 64))), " \t\r\n"));
      if ($k < 0 || $xmp[$k] !== '=') {
        return FALSE;
      }
      $end = $k - min(64, strspn(strrev(substr($xmp, max(0, $k - 64), min($k, 64))), " \t\r\n"));
      $length = strspn(strrev(substr($xmp, max(0, $end - 129), min($end, 129))), self::nameBytes());
      return $length > 0 && $length <= 128 && self::prefixIsExempt(substr($xmp, $end - $length, $length), $prefixes);
    }
    if ($delimiter !== '>') {
      return FALSE;
    }
    $floor = max(0, $at - self::XMP_OWNER_WINDOW + 1);
    $window = substr($xmp, $floor, $at - $floor + 1);
    if (!preg_match_all('/<[^<>]*>/', $window, $tags, PREG_OFFSET_CAPTURE)) {
      return FALSE;
    }
    $tags = $tags[0];
    $last = $tags[count($tags) - 1];
    if ($last[1] + strlen($last[0]) !== strlen($window)) {
      // The delimiter does not close a tag.
      return FALSE;
    }
    $depth = 0;
    for ($i = count($tags) - 1; $i >= 0; $i--) {
      $tag = $tags[$i][0];
      $second = $tag[1];
      if ($second === '!' || $second === '?' || str_ends_with($tag, '/>')) {
        // A comment, CDATA, a processing instruction, or an empty sibling.
        continue;
      }
      if ($second === '/') {
        $depth++;
        continue;
      }
      if ($depth > 0) {
        $depth--;
        continue;
      }
      $name = substr($tag, 1, strcspn($tag, " \t\r\n/>", 1));
      if (!str_starts_with($name, 'rdf:')) {
        return self::prefixIsExempt($name, $prefixes);
      }
    }
    return FALSE;
  }

  /**
   * Whether a qualified name's prefix is one of the exempt ones.
   *
   * @param string $name
   *   The name.
   * @param array<string, true> $prefixes
   *   From exemptPrefixes().
   */
  private static function prefixIsExempt(string $name, array $prefixes): bool {
    $colon = strpos($name, ':');
    return $colon !== FALSE && isset($prefixes[substr($name, 0, $colon)]);
  }

  /**
   * Finds the location properties named in an XMP packet.
   *
   * A property whose name, in any namespace and any case, contains GPS,
   * latitude, longitude (or DJI's misspelt longtitude) or altitude, is a bare
   * lat, lon, lng or long, or is IPTC's LocationCreated or LocationShown;
   * with a prefix or without, in any characters (a byte from 0x80 up is part
   * of a name). Each keyword hit is widened to the XML name
   * around it, at most 128 characters each way, and counts only as an
   * element or attribute name, never in text or in a namespace declaration.
   * The search resumes after each name looked at, so the work is linear,
   * and stops after XMP_MAX_NAMES of them.
   *
   * @return list<array{0: int, 1: int, 2: string}>|null
   *   Start and end offset and kind ('element', 'attribute' or 'close') of
   *   each name, in order; NULL when a name is too long to be a real one,
   *   when there are too many to read, or when the pattern fails to run.
   */
  private static function xmpLocationNames(string $xmp): ?array {
    $names = [];
    $len = strlen($xmp);
    $reached = 0;
    $examined = 0;
    while (($found = preg_match(self::XMP_NAME_HITS, $xmp, $match, PREG_OFFSET_CAPTURE, $reached)) === 1) {
      if (++$examined > self::XMP_MAX_NAMES) {
        return NULL;
      }
      [$word, $index] = $match[0];
      // A bare name's hit starts at the ':' or '<' before it.
      $at = $word[0] === ':' || $word[0] === '<' ? $index + 1 : $index;
      $floor = max($reached, $at - 128);
      $start = $at - strspn(strrev(substr($xmp, $floor, $at - $floor)), self::nameBytes());
      $end = $index + strlen($word);
      $end += strspn($xmp, self::nameBytes(), $end, 128 - ($end - $at));
      if (($start > 0 && $at - $start >= 128 && strspn($xmp, self::nameBytes(), $start - 1, 1)) || ($end < $len && $end - $at >= 128 && strspn($xmp, self::nameBytes(), $end, 1))) {
        return NULL;
      }
      // Hits inside the name just looked at are not looked at again.
      $reached = $end;
      $name = strtolower(substr($xmp, $start, $end - $start));
      if ($name === 'xmlns' || str_starts_with($name, 'xmlns:')) {
        continue;
      }
      $before = $start > 0 ? $xmp[$start - 1] : '';
      $after = $xmp[$end] ?? '';
      if ($before === '<' && ($after === '' || str_contains(" \t\r\n/>", $after))) {
        $names[] = [$start, $end, 'element'];
      }
      elseif ($before === '/' && $start > 1 && $xmp[$start - 2] === '<') {
        $names[] = [$start, $end, 'close'];
      }
      elseif ($before !== '' && str_contains(" \t\r\n", $before) && ($xmp[$end + strspn($xmp, " \t\r\n", $end)] ?? '') === '=') {
        $names[] = [$start, $end, 'attribute'];
      }
    }
    // A pattern that fails to run counts like a name too long to read.
    return $found === FALSE ? NULL : $names;
  }

  /**
   * Every byte that can be part of an XML name, for strspn().
   */
  private static function nameBytes(): string {
    return self::$nameBytes ??= self::NAME_BYTES . implode('', array_map('chr', range(0x80, 0xFF)));
  }

  /**
   * Whether an XMP packet is encoded in UTF-16.
   */
  private static function isUtf16(string $xmp): bool {
    return str_contains($xmp, "\xFE\xFF") || str_contains($xmp, "\xFF\xFE") || preg_match('#<\x00[?x]\x00|\x00<\x00[?x]#', $xmp) !== 0;
  }

  /**
   * Whether a PNG chunk is kept: a critical one, or one that shows the picture.
   */
  private static function isPngPictureChunk(string $type): bool {
    // Bit 5 of the first letter is clear (upper case) for critical chunks.
    return strlen($type) === 4 && ((ord($type[0]) & 0x20) === 0 || in_array($type, self::PNG_PICTURE_CHUNKS, TRUE));
  }

  /**
   * A PNG chunk with its CRC.
   */
  private static function pngChunk(string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
  }

  /**
   * Reads a big-endian 16-bit integer; 0 past the end.
   */
  private static function u16be(string $b, int $at): int {
    return $at >= 0 && $at + 2 <= strlen($b) ? (ord($b[$at]) << 8) | ord($b[$at + 1]) : 0;
  }

  /**
   * Reads a little-endian 16-bit integer; 0 past the end.
   */
  private static function u16le(string $b, int $at): int {
    return $at >= 0 && $at + 2 <= strlen($b) ? ord($b[$at]) | (ord($b[$at + 1]) << 8) : 0;
  }

  /**
   * Reads a big-endian 32-bit unsigned integer; 0 past the end.
   */
  private static function u32be(string $b, int $at): int {
    if ($at < 0 || $at + 4 > strlen($b)) {
      return 0;
    }
    $value = unpack('N', $b, $at);
    return is_array($value) ? (int) $value[1] : 0;
  }

  /**
   * Reads a little-endian 32-bit unsigned integer; 0 past the end.
   */
  private static function u32le(string $b, int $at): int {
    if ($at < 0 || $at + 4 > strlen($b)) {
      return 0;
    }
    $value = unpack('V', $b, $at);
    return is_array($value) ? (int) $value[1] : 0;
  }

}
