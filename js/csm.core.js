/**
 * @file
 * Client-Side Media: format sniffing, header reading and lossless cleaning.
 *
 * Everything here works on bytes and needs no canvas, so it runs in every
 * browser. The metadata rules match
 * \Drupal\client_side_media\Metadata\MetadataStripper on the server.
 */

/* eslint-disable no-bitwise */

((Drupal) => {
  const csm = Drupal.clientSideMedia || {};
  Drupal.clientSideMedia = csm;

  /**
   * Kinds of metadata reported in `info.found`.
   */
  const Found = {
    exif: 'exif',
    location: 'location',
    thumbnail: 'thumbnail',
    xmp: 'xmp',
    iptc: 'iptc',
    comment: 'comment',
    text: 'text',
    extraImages: 'extra_images',
    trailer: 'trailer',
    other: 'other',
  };
  csm.Found = Found;

  const PNG_METADATA_CHUNKS = ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME'];

  /**
   * Ancillary PNG chunks that say how the picture is shown, which are kept.
   *
   * Critical chunks are always kept; any other ancillary chunk is dropped,
   * as what it holds cannot be checked (Content Credentials in caBX can
   * carry GPS). Matches MetadataStripper.
   */
  const PNG_PICTURE_CHUNKS = [
    'tRNS',
    'cHRM',
    'gAMA',
    'iCCP',
    'sBIT',
    'sRGB',
    'cICP',
    'mDCV',
    'cLLI',
    'bKGD',
    'hIST',
    'pHYs',
    'sPLT',
    'acTL',
    'fcTL',
    'fdAT',
  ];

  /**
   * WebP chunks that make up the picture; any other chunk is dropped.
   */
  const WEBP_PICTURE_CHUNKS = [
    'VP8 ',
    'VP8L',
    'VP8X',
    'ALPH',
    'ANIM',
    'ANMF',
    'ICCP',
  ];

  /**
   * EXIF, XMP or Photoshop resources stored by ImageMagick as a hex "raw
   * profile" in PNG text.
   */
  const PNG_RAW_PROFILE = /^Raw profile type (?:exif|app1|xmp|8bim)\0/i;

  /**
   * Whether a PNG chunk is kept: a critical one, or one that shows the picture.
   *
   * @param {string} type
   *   The chunk type.
   *
   * @return {boolean}
   *   TRUE when it is kept.
   */
  function isPngPictureChunk(type) {
    return (
      type.length === 4 &&
      ((type.charCodeAt(0) & 0x20) === 0 || PNG_PICTURE_CHUNKS.includes(type))
    );
  }

  /**
   * How an XMP location is found; the same rules as MetadataStripper.
   *
   * Keywords first, with a literal alternation, which is linear; each hit is
   * then examined in a bounded window (see xmpLocationNamed()). A value that
   * is exactly one coordinate, trimmed (a decimal pair, GPSCoordinate, WKT
   * POINT or a bracketed pair, plausible as degrees), whatever its name:
   * see MetadataStripper::XMP_COORDINATE_VALUE for the rules, which this
   * pattern is built from. Every quantifier inside a value is bounded and a
   * value starts only at a delimiter, so nothing here can backtrack over a
   * long run more than once.
   */
  const XMP_NAME_HITS =
    /latitude|longitude|longtitude|altitude|gps|locationcreated|locationshown|[:<](?:lat|lon|lng|long)(?![\w.-])/gi;
  const XMP_COORDINATE_VALUE =
    /(?:^|[>"'])[ \t\r\n]*(?:<!\[CDATA\[[ \t\r\n]*)?(?:(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?|(?:[-+]?(?:0?[0-8]?\d,\d{3,20}|0?90,0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?[ \t\r\n]{0,32};[ \t\r\n]{0,32}[-+]?(?:(?:1[0-7]\d|0?\d{1,2}),\d{3,20}|180,0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2}),\d{3,20}|180,0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?[ \t\r\n]{0,32};[ \t\r\n]{0,32}[-+]?(?:0?[0-8]?\d,\d{3,20}|0?90,0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:[ \t\r\n]{0,32};[ \t\r\n]{0,32}[-+]?\d{1,6}(?:,\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?|(?:1[0-7]\d|0?\d{1,2}|180),[0-5]?\d(?:\.\d{1,20}|,[0-5]?\d(?:\.\d{1,20})?)[NSEW](?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})(?:1[0-7]\d|0?\d{1,2}|180),[0-5]?\d(?:\.\d{1,20}|,[0-5]?\d(?:\.\d{1,20})?)[NSEW])?|POINT[ \t\r\n]{0,8}(?:Z[ \t\r\n]{0,8})?\([ \t\r\n]{0,32}(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})[ \t\r\n]{1,64}[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})[ \t\r\n]{1,64}[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20}))(?:[ \t\r\n]{1,64}[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?[ \t\r\n]{0,32}\)|\[[ \t\r\n]{0,32}(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?[ \t\r\n]{0,32}\]|\([ \t\r\n]{0,32}(?:[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?|[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})(?:[ \t\r\n]{0,4}(?:\u00C2?\u00B0|degrees|deg))?(?:[ \t\r\n]{0,4}[NSEW])?)(?:(?:[ \t\r\n]{0,32}[,;][ \t\r\n]{0,32}|[ \t\r\n]{1,64})[-+]?\d{1,6}(?:\.\d{1,20})?(?:[ \t\r\n]{0,4}m)?)?[ \t\r\n]{0,32}\)|\{[ \t\r\n]{0,8}(?:"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?(?:[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?)?|"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?(?:[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?)?|"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?|"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?|"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?|"(?:longitude|long|lng|lon)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:(?:1[0-7]\d|0?\d{1,2})\.\d{3,20}|180\.0{3,20})"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:altitude|elevation|height|alt|ele)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?\d{1,6}(?:\.\d{1,20})?"?[ \t\r\n]{0,8},[ \t\r\n]{0,8}"(?:latitude|lat)"[ \t\r\n]{0,8}:[ \t\r\n]{0,8}"?[-+]?(?:0?[0-8]?\d\.\d{3,20}|0?90\.0{3,20})"?)[ \t\r\n]{0,8}\})[ \t\r\n]*(?:\]\]>[ \t\r\n]*)?(?=[<"']|$)/gi;

  /**
   * Camera Raw's namespace, whose values are never coordinates (develop
   * settings such as crs:ReferencePoint hold pairs of decimals).
   */
  const CRS_NAMESPACE = 'http://ns.adobe.com/camera-raw-settings/1.0/';
  const XMP_EXEMPT_PREFIXES = new RegExp(
    `xmlns:([^ \\t\\r\\n=/<>"']{1,128})[ \\t\\r\\n]*=[ \\t\\r\\n]*["']${CRS_NAMESPACE.replace(/[./]/g, '\\$&')}["']`,
    'g',
  );

  /**
   * The most coordinate values skipped for their namespace in one packet,
   * and how far back a value's owning element is looked for.
   */
  const XMP_MAX_EXEMPT = 64;
  const XMP_OWNER_WINDOW = 8192;

  /**
   * The largest XMP packet examined; a larger one is assumed to hold a
   * location.
   */
  const XMP_SCAN_LIMIT = 1048576;

  /**
   * The most names examined in one packet; past it, a location is assumed.
   */
  const XMP_MAX_NAMES = 1024;
  const MAX_IFD_ENTRIES = 1000;

  /**
   * Byte strings that mark metadata in a part of a file that was not walked.
   *
   * A file cut short or damaged after its header is cleaned up to the damage
   * and the rest kept as it is. If that rest carries one of these, a reader
   * that resynchronises past the damage could still find metadata in it, so
   * the file is treated as not walked. Matches MetadataStripper.
   */
  const TAIL_SIGNATURES = {
    jpeg: ['Exif\0\0', 'http://ns.adobe.com/', 'Photoshop 3.0\0'],
    png: ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'caBX', 'exIf', 'zxIf'],
    webp: ['EXIF', 'XMP ', 'C2PA'],
  };

  /**
   * Reads a 4-character code.
   *
   * @param {Uint8Array} b
   *   The bytes.
   * @param {number} at
   *   The offset.
   *
   * @return {string}
   *   The code.
   */
  function fourcc(b, at) {
    if (at < 0 || at + 4 > b.length) {
      return '';
    }
    return String.fromCharCode(b[at], b[at + 1], b[at + 2], b[at + 3]);
  }

  /**
   * Whether bytes at an offset equal an ASCII string.
   *
   * @param {Uint8Array} b
   *   The bytes.
   * @param {number} at
   *   The offset.
   * @param {string} text
   *   The ASCII text, which may contain NUL characters.
   *
   * @return {boolean}
   *   TRUE when they match.
   */
  function startsWith(b, at, text) {
    if (at < 0 || at + text.length > b.length) {
      return false;
    }
    for (let i = 0; i < text.length; i++) {
      if (b[at + i] !== text.charCodeAt(i)) {
        return false;
      }
    }
    return true;
  }

  const u16be = (b, at) =>
    at >= 0 && at + 2 <= b.length ? (b[at] << 8) | b[at + 1] : 0;
  const u16le = (b, at) =>
    at >= 0 && at + 2 <= b.length ? b[at] | (b[at + 1] << 8) : 0;
  const u24le = (b, at) =>
    at >= 0 && at + 3 <= b.length
      ? b[at] | (b[at + 1] << 8) | (b[at + 2] << 16)
      : 0;
  const u32be = (b, at) =>
    at >= 0 && at + 4 <= b.length
      ? ((b[at] << 24) >>> 0) +
        ((b[at + 1] << 16) | (b[at + 2] << 8) | b[at + 3])
      : 0;
  const u32le = (b, at) =>
    at >= 0 && at + 4 <= b.length
      ? ((b[at + 3] << 24) >>> 0) +
        ((b[at + 2] << 16) | (b[at + 1] << 8) | b[at])
      : 0;

  csm.bytes = { fourcc, startsWith, u16be, u16le, u24le, u32be, u32le };

  /**
   * Concatenates byte arrays.
   *
   * @param {Array<Uint8Array>} parts
   *   The parts.
   *
   * @return {Uint8Array}
   *   The joined bytes.
   */
  function concat(parts) {
    let total = 0;
    parts.forEach((part) => {
      total += part.length;
    });
    const out = new Uint8Array(total);
    let at = 0;
    parts.forEach((part) => {
      out.set(part, at);
      at += part.length;
    });
    return out;
  }
  csm.bytes.concat = concat;

  /**
   * Identifies an image format from its first bytes.
   *
   * File names and MIME types are not trusted: Windows reports HEIC photos
   * with an empty type, and renamed files are common.
   *
   * @param {Uint8Array} b
   *   At least the first 64 bytes of the file.
   *
   * @return {string|null}
   *   'jpeg', 'png', 'webp', 'gif', 'avif', 'heif', 'bmp', or null.
   */
  csm.sniff = (b) => {
    if (b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff) {
      return 'jpeg';
    }
    if (startsWith(b, 0, '\x89PNG\r\n\x1a\n')) {
      return 'png';
    }
    if (startsWith(b, 0, 'RIFF') && startsWith(b, 8, 'WEBP')) {
      return 'webp';
    }
    if (startsWith(b, 0, 'GIF87a') || startsWith(b, 0, 'GIF89a')) {
      return 'gif';
    }
    if (startsWith(b, 0, 'BM') && b.length > 26) {
      return 'bmp';
    }
    if (fourcc(b, 4) === 'ftyp') {
      const size = Math.min(u32be(b, 0), 64, b.length);
      const brands = [];
      for (let at = 8; at + 4 <= size; at += 4) {
        brands.push(fourcc(b, at));
      }
      if (brands.includes('avif') || brands.includes('avis')) {
        return 'avif';
      }
      const heif = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1'];
      if (brands.some((brand) => heif.includes(brand))) {
        return 'heif';
      }
    }
    return null;
  };

  /**
   * Whether a byte can be part of an XML name as XMP writes them.
   *
   * @param {number} c
   *   The character code.
   *
   * @return {boolean}
   *   TRUE for letters, digits, '_', '-', '.', ':' and any byte from 0x80
   *   up (a non-ASCII prefix is still a prefix).
   */
  function isNameCode(c) {
    return (
      c >= 128 ||
      (c >= 48 && c <= 58) ||
      (c >= 65 && c <= 90) ||
      (c >= 97 && c <= 122) ||
      c === 95 ||
      c === 45 ||
      c === 46
    );
  }

  /**
   * Whether an XMP packet names a location property.
   *
   * A property whose name, in any namespace and any case, contains GPS,
   * latitude, longitude (or DJI's misspelt longtitude) or altitude, is a
   * bare lat, lon, lng or long, or is IPTC's LocationCreated or
   * LocationShown; with a prefix or without, in any characters. Each keyword
   * hit is widened to the XML name around it, at most 128 characters each
   * way, and counts only as an element or attribute name. A longer name
   * counts too: no real one is that long. The search resumes after each name
   * looked at, and stops with a location assumed after XMP_MAX_NAMES of them.
   *
   * @param {string} text
   *   The packet.
   *
   * @return {boolean}
   *   TRUE when one is found.
   */
  function xmpLocationNamed(text) {
    const len = text.length;
    const space = (c) => c === 32 || c === 9 || c === 13 || c === 10;
    const pattern = XMP_NAME_HITS;
    pattern.lastIndex = 0;
    let m = pattern.exec(text);
    let reached = 0;
    let examined = 0;
    while (m !== null) {
      examined += 1;
      if (examined > XMP_MAX_NAMES) {
        return true;
      }
      // A bare name's hit starts at the ':' or '<' before it.
      const first = m[0].charCodeAt(0);
      const at = first === 58 || first === 60 ? m.index + 1 : m.index;
      let start = at;
      while (
        start > reached &&
        at - start < 128 &&
        isNameCode(text.charCodeAt(start - 1))
      ) {
        start -= 1;
      }
      let end = m.index + m[0].length;
      while (end < len && end - at < 128 && isNameCode(text.charCodeAt(end))) {
        end += 1;
      }
      if (
        (start > 0 &&
          at - start >= 128 &&
          isNameCode(text.charCodeAt(start - 1))) ||
        (end < len && end - at >= 128 && isNameCode(text.charCodeAt(end)))
      ) {
        return true;
      }
      reached = end;
      const c = text.charCodeAt(start);
      const declaration =
        (c === 120 || c === 88) &&
        /^xmlns(?::|$)/i.test(text.slice(start, Math.min(end, start + 6)));
      if (!declaration) {
        const before = start > 0 ? text.charCodeAt(start - 1) : -1;
        const after = end < len ? text.charCodeAt(end) : -1;
        // An element, '<name' followed by a space, '/', '>' or the end.
        if (
          before === 60 &&
          (after === -1 || space(after) || after === 47 || after === 62)
        ) {
          return true;
        }
        // A closing tag, '</name'.
        if (before === 47 && start > 1 && text.charCodeAt(start - 2) === 60) {
          return true;
        }
        // An attribute, ' name =' .
        if (space(before)) {
          let k = end;
          while (k < len && space(text.charCodeAt(k))) {
            k += 1;
          }
          if (text.charCodeAt(k) === 61) {
            return true;
          }
        }
      }
      // Hits inside the name just looked at are not looked at again.
      pattern.lastIndex = end;
      m = pattern.exec(text);
    }
    return false;
  }

  /**
   * An XMP packet as its values read; see MetadataStripper::xmpValueText().
   *
   * @param {string} text
   *   The packet, decoded as latin1.
   *
   * @return {string}
   *   ASCII references, &quot; and &apos; read; a reference to a no-break
   *   space or a degree sign written as its UTF-8 bytes; no-break spaces as
   *   plain spaces.
   */
  function xmpValueText(text) {
    let out = text;
    if (out.indexOf('&') !== -1) {
      out = out.replace(
        /&#(?:x([0-9a-f]{1,6})|(\d{1,7}));|&(quot|apos);/gi,
        (m, hex, dec, named) => {
          if (named) {
            return named.toLowerCase() === 'quot' ? '"' : "'";
          }
          const code = dec ? parseInt(dec, 10) : parseInt(hex, 16);
          if (code < 128) {
            return String.fromCharCode(code);
          }
          if (code === 160) {
            return '\u00C2\u00A0';
          }
          return code === 176 ? '\u00C2\u00B0' : m;
        },
      );
    }
    return out.replace(/\u00C2\u00A0/g, ' ').replace(/\u00A0/g, ' ');
  }

  /**
   * Whether a qualified name's prefix is one of the exempt ones.
   *
   * @param {string} name
   *   The name.
   * @param {Set<string>} prefixes
   *   Prefixes bound to Camera Raw's namespace.
   *
   * @return {boolean}
   *   TRUE when it is.
   */
  function prefixIsExempt(name, prefixes) {
    const colon = name.indexOf(':');
    return colon !== -1 && prefixes.has(name.slice(0, colon));
  }

  /**
   * Counts the whitespace characters just before an offset, up to 64.
   *
   * @param {string} text
   *   The text.
   * @param {number} at
   *   The offset.
   *
   * @return {number}
   *   How many.
   */
  function spacesBefore(text, at) {
    let n = 0;
    while (n < 64 && at - n > 0 && /[ \t\r\n]/.test(text[at - n - 1])) {
      n += 1;
    }
    return n;
  }

  /**
   * Whether a value belongs to an exempt namespace; the same rules as
   * MetadataStripper::ownerIsExempt().
   *
   * @param {string} text
   *   The packet, from xmpValueText().
   * @param {number} at
   *   The offset of the value's delimiter.
   * @param {Set<string>} prefixes
   *   Prefixes bound to Camera Raw's namespace.
   *
   * @return {boolean}
   *   TRUE when the value's attribute or owning element is in one.
   */
  function ownerIsExempt(text, at, prefixes) {
    if (!prefixes.size) {
      return false;
    }
    const delimiter = text[at] || '';
    if (delimiter === '"' || delimiter === "'") {
      const k = at - 1 - spacesBefore(text, at);
      if (k < 0 || text[k] !== '=') {
        return false;
      }
      const end = k - spacesBefore(text, k);
      let length = 0;
      while (
        length < 129 &&
        end - length > 0 &&
        isNameCode(text.charCodeAt(end - length - 1))
      ) {
        length += 1;
      }
      return (
        length > 0 &&
        length <= 128 &&
        prefixIsExempt(text.slice(end - length, end), prefixes)
      );
    }
    if (delimiter !== '>') {
      return false;
    }
    const floor = Math.max(0, at - XMP_OWNER_WINDOW + 1);
    const window = text.slice(floor, at + 1);
    const tags = [];
    const pattern = /<[^<>]*>/g;
    let m = pattern.exec(window);
    while (m !== null) {
      tags.push([m[0], m.index]);
      m = pattern.exec(window);
    }
    if (!tags.length) {
      return false;
    }
    const [lastTag, lastAt] = tags[tags.length - 1];
    if (lastAt + lastTag.length !== window.length) {
      // The delimiter does not close a tag.
      return false;
    }
    let depth = 0;
    for (let i = tags.length - 1; i >= 0; i--) {
      const tag = tags[i][0];
      const second = tag[1];
      if (second === '!' || second === '?' || tag.endsWith('/>')) {
        // A comment, CDATA, a processing instruction, or an empty sibling.
      } else if (second === '/') {
        depth += 1;
      } else if (depth > 0) {
        depth -= 1;
      } else {
        const name = tag.slice(1).split(/[ \t\r\n/>]/)[0];
        if (!name.startsWith('rdf:')) {
          return prefixIsExempt(name, prefixes);
        }
      }
    }
    return false;
  }

  /**
   * Whether any value in an XMP packet is a coordinate, outside Camera Raw's
   * namespace; the same rules as MetadataStripper::xmpHasCoordinateValue().
   *
   * @param {string} text
   *   The packet, from xmpValueText().
   *
   * @return {boolean}
   *   TRUE when one is.
   */
  function xmpHasCoordinateValue(text) {
    let prefixes = null;
    let skipped = 0;
    const pattern = XMP_COORDINATE_VALUE;
    pattern.lastIndex = 0;
    let m = pattern.exec(text);
    while (m !== null) {
      if (prefixes === null) {
        prefixes = new Set();
        XMP_EXEMPT_PREFIXES.lastIndex = 0;
        let declared = XMP_EXEMPT_PREFIXES.exec(text);
        while (declared !== null) {
          prefixes.add(declared[1]);
          declared = XMP_EXEMPT_PREFIXES.exec(text);
        }
      }
      skipped += 1;
      if (!ownerIsExempt(text, m.index, prefixes) || skipped > XMP_MAX_EXEMPT) {
        return true;
      }
      pattern.lastIndex = m.index + m[0].length;
      m = pattern.exec(text);
    }
    return false;
  }

  /**
   * Whether an XMP packet records a location.
   *
   * @param {Uint8Array} b
   *   The XMP bytes.
   *
   * @return {boolean}
   *   TRUE when GPS or location tags are present.
   */
  function xmpHasLocation(b) {
    if (b.length > XMP_SCAN_LIMIT) {
      return true;
    }
    let text = new TextDecoder('latin1').decode(b);
    // A UTF-16 packet is read with its zero bytes taken out.
    if (/\xfe\xff|\xff\xfe|<\0[?x]\0|\0<\0[?x]/.test(text)) {
      text = text.replace(/\0/g, '');
    }
    if (xmpLocationNamed(text)) {
      return true;
    }
    return xmpHasCoordinateValue(xmpValueText(text));
  }

  /**
   * Reads orientation, GPS and thumbnail presence from TIFF-structured EXIF.
   *
   * @param {Uint8Array} t
   *   EXIF data starting at the TIFF header.
   * @param {Array<string>} found
   *   Kinds found so far; appended to.
   *
   * @return {{orientation: number, orientationAt: number, le: boolean}}
   *   The orientation (1 when absent) and where its value sits, for patching.
   */
  function readTiff(t, found) {
    // onlyOrientation: the EXIF holds nothing but the orientation tag, as the
    // block the server keeps does; that alone is not personal data.
    const result = {
      orientation: 1,
      orientationAt: -1,
      le: false,
      onlyOrientation: false,
    };
    // EXIF that cannot be read counts as a location: readers still take
    // what they can from a directory that runs past the end.
    const unreadable = () => {
      found.push(Found.location);
      return result;
    };
    if (t.length < 8) {
      return unreadable();
    }
    let le;
    if (t[0] === 0x49 && t[1] === 0x49) {
      le = true;
    } else if (t[0] === 0x4d && t[1] === 0x4d) {
      le = false;
    } else {
      return unreadable();
    }
    result.le = le;
    const r16 = (at) => (le ? u16le(t, at) : u16be(t, at));
    const r32 = (at) => (le ? u32le(t, at) : u32be(t, at));
    if (r16(2) !== 42) {
      return unreadable();
    }
    const ifd = r32(4);
    if (ifd < 8 || ifd + 2 > t.length) {
      return unreadable();
    }
    const count = Math.min(r16(ifd), MAX_IFD_ENTRIES);
    if (ifd + 2 + count * 12 > t.length) {
      return unreadable();
    }
    for (let i = 0; i < count; i++) {
      const entry = ifd + 2 + i * 12;
      const tag = r16(entry);
      if (tag === 0x0112 && r16(entry + 2) === 3) {
        const value = r16(entry + 8);
        if (value >= 1 && value <= 8) {
          result.orientation = value;
          result.orientationAt = entry + 8;
        }
      } else if (tag === 0x8825) {
        const gps = r32(entry + 8);
        let located = gps < 8 || gps + 2 > t.length;
        if (!located) {
          const n = Math.min(r16(gps), MAX_IFD_ENTRIES);
          for (let j = 0; j < n && gps + 2 + (j + 1) * 12 <= t.length; j++) {
            const g = r16(gps + 2 + j * 12);
            if ((g >= 1 && g <= 4) || (g >= 19 && g <= 22) || g === 28) {
              located = true;
              break;
            }
          }
        }
        if (located) {
          found.push(Found.location);
        }
      }
    }
    const next = ifd + 2 + count * 12;
    if (next + 4 <= t.length && r32(next) !== 0) {
      found.push(Found.thumbnail);
    } else {
      result.onlyOrientation = count === 1 && r16(ifd + 2) === 0x0112;
    }
    return result;
  }
  csm.readTiff = readTiff;

  /**
   * Whether a block of a kind this does not read records a location.
   *
   * Searched as an XMP packet is, as MetadataStripper::blockHasLocation()
   * does; a block over the scan limit is not searched.
   *
   * @param {Uint8Array} b
   *   The block.
   *
   * @return {boolean}
   *   TRUE when it names a location or holds a coordinate.
   */
  function blockHasLocation(b) {
    return b.length <= XMP_SCAN_LIMIT && xmpHasLocation(b);
  }

  /**
   * Whether Photoshop image resources (JPEG's APP13) record a location.
   *
   * The same walk as MetadataStripper::resourcesHaveLocation(): EXIF
   * (0x0422, 0x0423) is read for GPS, XMP (0x0424) as everywhere else, and
   * resources that cannot be walked to their end count as a location when
   * they name either, or when the walk cannot even start.
   *
   * @param {Uint8Array} p
   *   The APP13 payload.
   *
   * @return {boolean}
   *   TRUE when they do.
   */
  function resourcesHaveLocation(p) {
    const header = 'Photoshop 3.0\0';
    if (!startsWith(p, 0, header)) {
      return false;
    }
    let pos = header.length;
    while (pos + 12 <= p.length && startsWith(p, pos, '8BIM')) {
      const id = u16be(p, pos + 4);
      // A Pascal string name, padded to an even length with its length byte.
      const sizeAt = pos + 6 + ((p[pos + 6] + 2) & ~1);
      const size = u32be(p, sizeAt);
      const dataAt = sizeAt + 4;
      if (dataAt > p.length || size > p.length - dataAt) {
        break;
      }
      const data = p.subarray(dataAt, dataAt + size);
      if (id === 0x0422 || id === 0x0423) {
        const exif = [];
        readTiff(
          startsWith(data, 0, 'Exif\0\0') ? data.subarray(6) : data,
          exif,
        );
        if (exif.includes(Found.location)) {
          return true;
        }
      } else if (id === 0x0424 && xmpHasLocation(data)) {
        return true;
      }
      pos = dataAt + size + (size & 1);
    }
    if (p.subarray(pos).every((byte) => byte === 0)) {
      return false;
    }
    if (pos === header.length) {
      return true;
    }
    const rest = p.subarray(pos);
    return [0x22, 0x23, 0x24].some((low) => {
      for (let at = 0; at + 6 <= rest.length; at++) {
        if (
          startsWith(rest, at, '8BIM') &&
          rest[at + 4] === 0x04 &&
          rest[at + 5] === low
        ) {
          return true;
        }
      }
      return false;
    });
  }

  /**
   * Whether bytes that were not walked carry a metadata signature.
   *
   * @param {Uint8Array} b
   *   The file.
   * @param {number} from
   *   Where the part that was not walked starts.
   * @param {number} to
   *   Where it ends.
   * @param {string} format
   *   A key of TAIL_SIGNATURES.
   *
   * @return {boolean}
   *   TRUE when one is found.
   */
  function holdsMetadata(b, from, to, format) {
    return TAIL_SIGNATURES[format].some((signature) => {
      const first = signature.charCodeAt(0);
      const last = to - signature.length;
      for (
        let at = b.indexOf(first, from);
        at !== -1 && at <= last;
        at = b.indexOf(first, at + 1)
      ) {
        if (startsWith(b, at, signature)) {
          return true;
        }
      }
      return false;
    });
  }

  /**
   * TIFF-structured EXIF holding only an orientation tag.
   *
   * @param {number} orientation
   *   The orientation, 2 to 8.
   *
   * @return {Uint8Array}
   *   The TIFF bytes, as MetadataStripper::orientationTiff() writes them.
   */
  function orientationTiff(orientation) {
    return Uint8Array.of(
      0x4d,
      0x4d,
      0x00,
      0x2a,
      0x00,
      0x00,
      0x00,
      0x08,
      0x00,
      0x01,
      0x01,
      0x12,
      0x00,
      0x03,
      0x00,
      0x00,
      0x00,
      0x01,
      (orientation >> 8) & 0xff,
      orientation & 0xff,
      0x00,
      0x00,
      0x00,
      0x00,
      0x00,
      0x00,
    );
  }

  /**
   * A big-endian 32-bit value.
   *
   * @param {number} v
   *   The value.
   *
   * @return {Uint8Array}
   *   Four bytes.
   */
  const be32 = (v) =>
    Uint8Array.of((v >>> 24) & 255, (v >>> 16) & 255, (v >>> 8) & 255, v & 255);

  /**
   * A little-endian 32-bit value.
   *
   * @param {number} v
   *   The value.
   *
   * @return {Uint8Array}
   *   Four bytes.
   */
  const le32 = (v) =>
    Uint8Array.of(v & 255, (v >>> 8) & 255, (v >>> 16) & 255, (v >>> 24) & 255);

  let crcTable = null;

  /**
   * CRC-32 as PNG uses it.
   *
   * @param {Uint8Array} bytes
   *   The chunk type and data.
   *
   * @return {number}
   *   The CRC.
   */
  function crc32(bytes) {
    if (!crcTable) {
      crcTable = new Uint32Array(256);
      for (let n = 0; n < 256; n++) {
        let c = n;
        for (let k = 0; k < 8; k++) {
          c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
        }
        crcTable[n] = c >>> 0;
      }
    }
    let crc = 0xffffffff;
    for (let i = 0; i < bytes.length; i++) {
      crc = crcTable[(crc ^ bytes[i]) & 0xff] ^ (crc >>> 8);
    }
    return (crc ^ 0xffffffff) >>> 0;
  }

  /**
   * A PNG chunk with its CRC.
   *
   * @param {string} type
   *   The chunk type.
   * @param {Uint8Array} data
   *   The chunk data.
   *
   * @return {Uint8Array}
   *   The chunk.
   */
  function pngChunk(type, data) {
    const typed = concat([Uint8Array.from(type, (c) => c.charCodeAt(0)), data]);
    return concat([be32(data.length), typed, be32(crc32(typed))]);
  }

  /**
   * Walks a JPEG's segments: reads its header and, optionally, cleans it.
   *
   * A file cut short inside its picture data is still cleaned: every
   * segment that can hold metadata comes before the first scan, so once the
   * walk reaches a scan the header is complete and the rest is kept as it is.
   *
   * @param {Uint8Array} b
   *   The file.
   * @param {boolean} write
   *   Whether to build the cleaned file.
   * @param {number} keepOrientation
   *   An orientation (2 to 8) to keep in a minimal EXIF block; 1 for none.
   *
   * @return {object}
   *   Info: width, height, orientation, progressive, found, wellFormed,
   *   headerComplete, metadataSegments (for copying) and, when writing with a
   *   complete header, output.
   */
  function walkJpeg(b, write, keepOrientation = 1) {
    const len = b.length;
    const out = write ? [b.subarray(0, 2)] : null;
    const info = {
      format: 'jpeg',
      width: 0,
      height: 0,
      orientation: 1,
      progressive: false,
      found: [],
      wellFormed: false,
      headerComplete: false,
      metadataSegments: [],
    };
    let exifWritten = !(keepOrientation >= 2 && keepOrientation <= 8);
    let exifSeen = false;
    let pos = 2;
    let inScan = false;
    while (pos < len) {
      if (inScan) {
        const start = pos;
        let markerAt = -1;
        let ff = b.indexOf(0xff, pos);
        while (ff !== -1 && ff + 1 < len) {
          const next = b[ff + 1];
          if (next === 0x00 || (next >= 0xd0 && next <= 0xd7)) {
            ff = b.indexOf(0xff, ff + 2);
          } else if (next === 0xff) {
            ff += 1;
          } else {
            markerAt = ff;
            break;
          }
        }
        if (markerAt === -1) {
          // Cut short inside the picture: keep what there is.
          info.headerComplete =
            info.headerComplete && !holdsMetadata(b, start, len, 'jpeg');
          if (write) {
            out.push(b.subarray(start));
          }
          break;
        }
        if (write) {
          out.push(b.subarray(start, markerAt));
        }
        pos = markerAt;
        inScan = false;
      } else {
        const segmentStart = pos;
        if (b[pos] !== 0xff) {
          info.headerComplete =
            info.headerComplete && !holdsMetadata(b, segmentStart, len, 'jpeg');
          if (info.headerComplete && write) {
            out.push(b.subarray(segmentStart));
          }
          break;
        }
        while (pos < len && b[pos] === 0xff) {
          pos += 1;
        }
        if (pos >= len) {
          break;
        }
        const marker = b[pos];
        pos += 1;
        if (marker === 0xd9) {
          if (write) {
            out.push(Uint8Array.of(0xff, 0xd9));
          }
          if (pos < len) {
            const rest = b.subarray(pos, Math.min(len, pos + 65536));
            let extra = false;
            for (let i = 0; i + 2 < rest.length; i++) {
              if (
                rest[i] === 0xff &&
                rest[i + 1] === 0xd8 &&
                rest[i + 2] === 0xff
              ) {
                extra = true;
                break;
              }
            }
            info.found.push(extra ? Found.extraImages : Found.trailer);
          }
          info.wellFormed = true;
          break;
        }
        if (
          (marker >= 0xd0 && marker <= 0xd7) ||
          marker === 0x01 ||
          marker === 0xd8
        ) {
          if (write) {
            out.push(Uint8Array.of(0xff, marker));
          }
        } else {
          const segLen = pos + 2 <= len ? u16be(b, pos) : 0;
          if (segLen < 2 || pos + segLen > len) {
            info.headerComplete =
              info.headerComplete &&
              !holdsMetadata(b, segmentStart, len, 'jpeg');
            if (info.headerComplete && write) {
              out.push(b.subarray(segmentStart));
            }
            break;
          }
          const payload = b.subarray(pos + 2, pos + segLen);
          let keep = true;
          let replacement = null;
          if (marker === 0xfe) {
            info.found.push(Found.comment);
            keep = false;
          } else if (
            marker >= 0xc0 &&
            marker <= 0xcf &&
            ![0xc4, 0xc8, 0xcc].includes(marker)
          ) {
            if (!info.height) {
              info.height = u16be(payload, 1);
              info.width = u16be(payload, 3);
              info.progressive = [0xc2, 0xc6, 0xca, 0xce].includes(marker);
            }
          } else if (marker >= 0xe0 && marker <= 0xef) {
            keep = false;
            if (marker === 0xe0 && startsWith(payload, 0, 'JFIF\0')) {
              keep = true;
              // A thumbnail after the 14-byte header goes; the header stays.
              if (
                payload.length > 14 ||
                (payload.length === 14 && (payload[12] || payload[13]))
              ) {
                info.found.push(Found.thumbnail);
                replacement = concat([
                  Uint8Array.of(0x00, 0x10),
                  payload.subarray(0, 12),
                  Uint8Array.of(0, 0),
                ]);
              }
            } else if (
              marker === 0xe2 &&
              startsWith(payload, 0, 'ICC_PROFILE\0')
            ) {
              keep = true;
            } else if (marker === 0xee && startsWith(payload, 0, 'Adobe')) {
              keep = true;
            } else if (marker === 0xe1 && startsWith(payload, 0, 'Exif\0\0')) {
              const tiff = readTiff(payload.subarray(6), info.found);
              if (!tiff.onlyOrientation) {
                info.found.push(Found.exif);
              }
              // Decoders take the first EXIF block; a second one, added by
              // an editing tool, is ignored when the picture is shown.
              if (!exifSeen) {
                info.orientation = tiff.orientation;
                exifSeen = true;
              }
              info.metadataSegments.push({ marker, payload, tiff });
            } else if (
              marker === 0xe1 &&
              startsWith(payload, 0, 'http://ns.adobe.com/')
            ) {
              info.found.push(Found.xmp);
              if (xmpHasLocation(payload)) {
                info.found.push(Found.location);
              }
              info.metadataSegments.push({ marker, payload });
            } else if (marker === 0xe2 && startsWith(payload, 0, 'MPF\0')) {
              info.found.push(Found.extraImages);
            } else if (marker === 0xe0 && startsWith(payload, 0, 'JFXX\0')) {
              info.found.push(Found.thumbnail);
            } else if (marker === 0xed) {
              info.found.push(Found.iptc);
              if (resourcesHaveLocation(payload)) {
                info.found.push(Found.location);
              }
              info.metadataSegments.push({ marker, payload });
            } else {
              // Content Credentials, vendor segments, and XMP behind a header
              // of its own.
              info.found.push(Found.other);
              if (blockHasLocation(payload)) {
                info.found.push(Found.location);
              }
            }
          }
          if (write && keep) {
            if (!exifWritten && marker !== 0xe0) {
              const tiff = orientationTiff(keepOrientation);
              out.push(
                Uint8Array.of(0xff, 0xe1, 0x00, 0x22),
                Uint8Array.from('Exif\0\0', (c) => c.charCodeAt(0)),
                tiff,
              );
              exifWritten = true;
            }
            // Rebuilt from the marker, which also drops any fill bytes.
            out.push(
              Uint8Array.of(0xff, marker),
              replacement || b.subarray(pos, pos + segLen),
            );
          }
          pos += segLen;
          if (marker === 0xda) {
            inScan = true;
            info.headerComplete = true;
          }
        }
      }
    }
    info.found = Array.from(new Set(info.found));
    if (write && info.headerComplete) {
      info.output = concat(out);
    }
    return info;
  }

  /**
   * Walks a PNG's chunks: reads its header and, optionally, cleans it.
   *
   * @param {Uint8Array} b
   *   The file.
   * @param {boolean} write
   *   Whether to build the cleaned file.
   * @param {number} keepOrientation
   *   An orientation (2 to 8) to keep in a minimal eXIf chunk; 1 for none.
   *
   * @return {object}
   *   Info: width, height, mayHaveAlpha, animated, found, wellFormed, output.
   */
  function walkPng(b, write, keepOrientation = 1) {
    const info = {
      format: 'png',
      width: 0,
      height: 0,
      orientation: 1,
      mayHaveAlpha: false,
      animated: false,
      found: [],
      wellFormed: false,
      headerComplete: true,
    };
    const addOrientation = keepOrientation >= 2 && keepOrientation <= 8;
    const out = write ? [b.subarray(0, 8)] : null;
    let exifSeen = false;
    let pos = 8;
    while (pos + 12 <= b.length) {
      const chunkLen = u32be(b, pos);
      const type = fourcc(b, pos + 4);
      if (chunkLen > b.length - pos - 12) {
        // Cut short, or a bogus length: keep the rest unless it would have
        // been dropped.
        if (isPngPictureChunk(type)) {
          info.headerComplete = !holdsMetadata(b, pos, b.length, 'png');
          if (write) {
            out.push(b.subarray(pos));
          }
        }
        pos = b.length;
        break;
      }
      const data = b.subarray(pos + 8, pos + 8 + chunkLen);
      if (type === 'IHDR' && chunkLen >= 13) {
        info.width = u32be(data, 0);
        info.height = u32be(data, 4);
        info.mayHaveAlpha = data[9] === 4 || data[9] === 6;
      } else if (type === 'tRNS') {
        info.mayHaveAlpha = true;
      } else if (type === 'acTL') {
        info.animated = true;
      }
      if (PNG_METADATA_CHUNKS.includes(type)) {
        if (type === 'eXIf') {
          const tiff = readTiff(data, info.found);
          if (!exifSeen) {
            info.orientation = tiff.orientation;
            exifSeen = true;
          }
          if (!tiff.onlyOrientation) {
            info.found.push(Found.exif);
          }
        } else if (
          type !== 'tIME' &&
          startsWith(data, 0, 'XML:com.adobe.xmp\0')
        ) {
          info.found.push(Found.xmp);
          // A compressed packet cannot be read, so it is assumed to hold one.
          // In iTXt the byte after the keyword is the compression flag; zTXt
          // is always compressed.
          if (
            type === 'zTXt' ||
            (type === 'iTXt' && data.length > 18 && data[18] !== 0) ||
            xmpHasLocation(data)
          ) {
            info.found.push(Found.location);
          }
        } else {
          info.found.push(Found.text);
          // A raw profile is assumed to hold a location, as MetadataStripper
          // assumes.
          if (
            type !== 'tIME' &&
            PNG_RAW_PROFILE.test(
              String.fromCharCode(
                ...data.subarray(0, Math.min(80, data.length)),
              ),
            )
          ) {
            info.found.push(Found.location);
          }
        }
      } else if (!isPngPictureChunk(type)) {
        info.found.push(Found.other);
        if (blockHasLocation(data)) {
          info.found.push(Found.location);
        }
      } else if (write) {
        out.push(b.subarray(pos, pos + 12 + chunkLen));
        if (type === 'IHDR' && addOrientation) {
          out.push(pngChunk('eXIf', orientationTiff(keepOrientation)));
        }
      }
      pos += 12 + chunkLen;
      if (type === 'IEND') {
        if (pos < b.length) {
          info.found.push(Found.trailer);
        }
        info.wellFormed = true;
        break;
      }
    }
    if (!info.wellFormed && pos < b.length) {
      // Fewer than 12 bytes left: a fragment, kept as it is.
      info.headerComplete = !holdsMetadata(b, pos, b.length, 'png');
      if (write) {
        out.push(b.subarray(pos));
      }
    }
    info.found = Array.from(new Set(info.found));
    if (write && info.headerComplete) {
      info.output = concat(out);
    }
    return info;
  }

  /**
   * Walks a WebP's chunks: reads its header and, optionally, cleans it.
   *
   * @param {Uint8Array} b
   *   The file.
   * @param {boolean} write
   *   Whether to build the cleaned file.
   * @param {number} keepOrientation
   *   An orientation (2 to 8) to keep in a minimal EXIF chunk; 1 for none.
   *
   * @return {object}
   *   Info: width, height, mayHaveAlpha, animated, found, wellFormed, output.
   */
  function walkWebp(b, write, keepOrientation = 1) {
    const info = {
      format: 'webp',
      width: 0,
      height: 0,
      orientation: 1,
      mayHaveAlpha: false,
      animated: false,
      found: [],
      wellFormed: true,
      headerComplete: true,
    };
    const addOrientation = keepOrientation >= 2 && keepOrientation <= 8;
    const riffEnd = Math.min(b.length, 8 + u32le(b, 4));
    const body = [];
    let bodyLength = 0;
    let vp8xAt = -1;
    let hasVp8x = false;
    let exifSeen = false;
    const push = (part) => {
      body.push(part);
      bodyLength += part.length;
    };
    let pos = 12;
    while (pos < riffEnd) {
      const type = fourcc(b, pos);
      const size = pos + 8 <= riffEnd ? u32le(b, pos + 4) : 0;
      if (pos + 8 > riffEnd || size > riffEnd - pos - 8) {
        // Cut short: keep the rest unless it would have been dropped.
        info.wellFormed = false;
        if (WEBP_PICTURE_CHUNKS.includes(type)) {
          info.headerComplete = !holdsMetadata(b, pos, riffEnd, 'webp');
          if (write) {
            push(b.subarray(pos, riffEnd));
          }
        }
        break;
      }
      const data = b.subarray(pos + 8, pos + 8 + size);
      if (type === 'VP8X' && size >= 10) {
        hasVp8x = true;
        info.mayHaveAlpha = (data[0] & 0x10) !== 0;
        info.animated = (data[0] & 0x02) !== 0;
        info.width = u24le(data, 4) + 1;
        info.height = u24le(data, 7) + 1;
      } else if (type === 'VP8 ' && size >= 10 && !info.width) {
        info.width = u16le(data, 6) & 0x3fff;
        info.height = u16le(data, 8) & 0x3fff;
      } else if (type === 'VP8L' && size >= 5 && !info.width) {
        const bits = u32le(data, 1);
        info.width = (bits & 0x3fff) + 1;
        info.height = ((bits >>> 14) & 0x3fff) + 1;
        info.mayHaveAlpha = ((bits >>> 28) & 1) === 1;
      } else if (type === 'ALPH') {
        info.mayHaveAlpha = true;
      }
      if (type === 'EXIF') {
        const tiff = readTiff(
          startsWith(data, 0, 'Exif\0\0') ? data.subarray(6) : data,
          info.found,
        );
        if (!exifSeen) {
          info.orientation = tiff.orientation;
          exifSeen = true;
        }
        if (!tiff.onlyOrientation) {
          info.found.push(Found.exif);
        }
      } else if (type === 'XMP ') {
        info.found.push(Found.xmp);
        if (xmpHasLocation(data)) {
          info.found.push(Found.location);
        }
      } else if (!WEBP_PICTURE_CHUNKS.includes(type)) {
        info.found.push(Found.other);
        if (blockHasLocation(data)) {
          info.found.push(Found.location);
        }
      } else if (write) {
        if (type === 'VP8X') {
          vp8xAt = bodyLength;
        }
        push(b.subarray(pos, pos + 8 + size));
        if (size & 1) {
          push(Uint8Array.of(0));
        }
      }
      pos += 8 + size + (size & 1);
    }
    if (riffEnd < b.length) {
      info.found.push(Found.trailer);
    }
    info.found = Array.from(new Set(info.found));
    if (write && info.headerComplete) {
      const exifKept = addOrientation && hasVp8x;
      if (exifKept) {
        const tiff = orientationTiff(keepOrientation);
        push(
          concat([
            Uint8Array.from('EXIF', (c) => c.charCodeAt(0)),
            le32(tiff.length),
            tiff,
          ]),
        );
      }
      const joined = concat(body);
      if (vp8xAt >= 0) {
        // The EXIF (0x08) and XMP (0x04) flags say whether those chunks exist.
        joined[vp8xAt + 8] =
          (joined[vp8xAt + 8] & ~0x0c) | (exifKept ? 0x08 : 0);
      }
      info.output = concat([
        Uint8Array.from('RIFF', (c) => c.charCodeAt(0)),
        le32(4 + joined.length),
        Uint8Array.from('WEBP', (c) => c.charCodeAt(0)),
        joined,
      ]);
    }
    return info;
  }

  /**
   * Reads a GIF's size, transparency and frame count.
   *
   * @param {Uint8Array} b
   *   The file.
   *
   * @return {object}
   *   Info: width, height, mayHaveAlpha, animated.
   */
  function readGif(b) {
    const info = {
      format: 'gif',
      width: u16le(b, 6),
      height: u16le(b, 8),
      orientation: 1,
      mayHaveAlpha: false,
      animated: false,
      found: [],
      wellFormed: false,
    };
    let pos = 13;
    if (b[10] & 0x80) {
      pos += 3 * 2 ** ((b[10] & 0x07) + 1);
    }
    let frames = 0;
    const skipSubBlocks = (at) => {
      let p = at;
      while (p < b.length && b[p] !== 0) {
        p += b[p] + 1;
      }
      return p + 1;
    };
    while (pos < b.length) {
      const block = b[pos];
      if (block === 0x3b) {
        info.wellFormed = true;
        break;
      }
      if (block === 0x21) {
        if (b[pos + 1] === 0xf9 && b[pos + 3] & 0x01) {
          info.mayHaveAlpha = true;
        }
        pos = skipSubBlocks(pos + 2);
      } else if (block === 0x2c) {
        frames += 1;
        if (frames > 1) {
          info.animated = true;
          info.wellFormed = true;
          break;
        }
        let p = pos + 10;
        if (b[pos + 9] & 0x80) {
          p += 3 * 2 ** ((b[pos + 9] & 0x07) + 1);
        }
        pos = skipSubBlocks(p + 1);
      } else {
        break;
      }
    }
    return info;
  }

  /**
   * Reads what processing needs to know about an image, from its bytes.
   *
   * HEIF and AVIF containers are not parsed here: only their format is
   * reported, and csm.heif parses them later if, and only if, the plan needs
   * their structure (a HEIC to convert, or an AVIF to check for animation).
   *
   * @param {Uint8Array} b
   *   The whole file.
   *
   * @return {object}
   *   Info with at least format (or null), width, height, orientation,
   *   mayHaveAlpha, animated, found, wellFormed and headerComplete.
   */
  csm.readInfo = (b) => {
    const format = csm.sniff(b);
    switch (format) {
      case 'jpeg':
        return walkJpeg(b, false);
      case 'png':
        return walkPng(b, false);
      case 'webp':
        return walkWebp(b, false);
      case 'gif':
        return { ...readGif(b), headerComplete: false };
      case 'bmp':
        return {
          format,
          width: Math.abs(u32le(b, 18) | 0),
          height: Math.abs(u32le(b, 22) | 0),
          orientation: 1,
          mayHaveAlpha: u16le(b, 28) === 32,
          animated: false,
          found: [],
          wellFormed: true,
          headerComplete: true,
        };
      case 'avif':
      case 'heif':
        return {
          format,
          width: 0,
          height: 0,
          orientation: 1,
          mayHaveAlpha: false,
          animated: false,
          found: [],
          wellFormed: true,
          headerComplete: false,
          container: 'unparsed',
        };
      default:
        return {
          format: null,
          width: 0,
          height: 0,
          orientation: 1,
          found: [],
          wellFormed: false,
          headerComplete: false,
        };
    }
  };

  /**
   * Removes metadata from a JPEG, PNG or WebP without re-encoding.
   *
   * @param {Uint8Array} b
   *   The file.
   * @param {number} orientation
   *   An EXIF orientation (2 to 8) to keep in a minimal EXIF block that holds
   *   nothing else; 1 to keep none.
   *
   * @return {Uint8Array|null}
   *   The cleaned file, or null when the format is not supported or the part
   *   of the file that can hold metadata could not be walked.
   */
  csm.stripLossless = (b, orientation = 1) => {
    let info = null;
    switch (csm.sniff(b)) {
      case 'jpeg':
        info = walkJpeg(b, true, orientation);
        break;
      case 'png':
        info = walkPng(b, true, orientation);
        break;
      case 'webp':
        info = walkWebp(b, true, orientation);
        break;
      default:
        return null;
    }
    return info.headerComplete && info.output ? info.output : null;
  };

  /**
   * Carries EXIF, XMP and IPTC from one JPEG into a re-encoded one.
   *
   * Used only when the field keeps metadata. The orientation is set to 1,
   * since the new pixels are already upright; leaving it would turn the
   * picture twice.
   *
   * @param {Uint8Array} source
   *   The original JPEG.
   * @param {Uint8Array} encoded
   *   The re-encoded JPEG, as written by a canvas.
   *
   * @return {Uint8Array}
   *   The re-encoded JPEG with the metadata segments inserted.
   */
  csm.copyJpegMetadata = (source, encoded) => {
    const info = walkJpeg(source, false);
    if (!info.metadataSegments.length || csm.sniff(encoded) !== 'jpeg') {
      return encoded;
    }
    const segments = info.metadataSegments.map((segment) => {
      const payload = segment.payload.slice();
      if (segment.tiff && segment.tiff.orientationAt >= 0) {
        const at = 6 + segment.tiff.orientationAt;
        payload[at] = segment.tiff.le ? 1 : 0;
        payload[at + 1] = segment.tiff.le ? 0 : 1;
      } else if (segment.marker === 0xe1) {
        // XMP can repeat the orientation; reset it the same way. The packet
        // is UTF-8, so only the ASCII digit byte is changed.
        ['tiff:Orientation="', '<tiff:Orientation>'].forEach((needle) => {
          for (let i = 0; i + needle.length < payload.length; i++) {
            if (startsWith(payload, i, needle)) {
              const digit = i + needle.length;
              if (payload[digit] >= 0x32 && payload[digit] <= 0x38) {
                payload[digit] = 0x31;
              }
            }
          }
        });
      }
      const head = Uint8Array.of(
        0xff,
        segment.marker,
        ((payload.length + 2) >> 8) & 0xff,
        (payload.length + 2) & 0xff,
      );
      return concat([head, payload]);
    });
    // Insert after SOI and a leading JFIF segment.
    let at = 2;
    if (encoded[2] === 0xff && encoded[3] === 0xe0) {
      at = 4 + u16be(encoded, 4);
    }
    return concat([encoded.subarray(0, at), ...segments, encoded.subarray(at)]);
  };
})(Drupal);
