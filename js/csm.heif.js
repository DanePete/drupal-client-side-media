/**
 * @file
 * Client-Side Media: HEIF and AVIF container reading, and HEIC decoding.
 *
 * HEIC photos hold HEVC-compressed tiles inside an ISO base media file
 * (ISO/IEC 23008-12). Browsers cannot show them in an <img>, but most have an
 * HEVC decoder from the operating system: Safari decodes HEIC directly, and
 * Chrome and Edge expose the platform's HEVC video decoder through WebCodecs.
 * This file reads the container, so each tile can be handed to that decoder
 * and drawn into place. No codec is shipped, so there is no patent or license
 * question, and nothing is downloaded.
 */

/* eslint-disable no-bitwise */

((Drupal) => {
  const csm = Drupal.clientSideMedia;
  const { fourcc, u16be, u32be, concat } = csm.bytes;

  /**
   * How long an ImageDecoder decode may take before it is given up on.
   *
   * ImageDecoder can claim a type from the container alone and then never
   * settle when the codec behind it is missing.
   */
  const IMAGE_DECODER_TIMEOUT = 15000;

  /**
   * How long a WebCodecs decode may take before it is given up on.
   */
  const CODEC_TIMEOUT = 30000;

  /**
   * Raised when no available decoder can read a HEIC file.
   *
   * Kept apart from damaged files: only this one says something about the
   * browser, and the message to the editor differs.
   */
  class HeicUnsupportedError extends Error {}

  /**
   * Reads an unsigned big-endian integer of 0, 4 or 8 bytes.
   *
   * @param {Uint8Array} b
   *   The bytes.
   * @param {number} at
   *   The offset.
   * @param {number} size
   *   The size in bytes.
   *
   * @return {number}
   *   The value; 8-byte values above 2^53 are not representable and lose
   *   precision, which no real image reaches.
   */
  function readN(b, at, size) {
    if (size === 0) {
      return 0;
    }
    if (size === 4) {
      return u32be(b, at);
    }
    if (size === 8) {
      return u32be(b, at) * 2 ** 32 + u32be(b, at + 4);
    }
    if (size === 2) {
      return u16be(b, at);
    }
    throw new Error('Unsupported field size');
  }

  /**
   * Limits on how much work one file can make the reader do.
   *
   * Real files are far below them: a 48-megapixel iPhone HEIC has about 200
   * items, one extent each, and a few hundred references. A crafted file can
   * otherwise ask for millions of zero-byte records or references in a few
   * kilobytes, and stall or crash the tab. Going over any limit throws, and
   * the file is then uploaded as it is, for the server to handle.
   */
  const LIMITS = {
    work: 200000,
    boxes: 4096,
    items: 4096,
    extents: 256,
    references: 16384,
    // Item bytes built, across the whole file, as a multiple of its size.
    // Extents may overlap, and every extent counts each time it is read, so
    // a file cannot make the reader copy more than this however its items
    // point at the same bytes.
    copies: 2,
    // The largest EXIF item read for its orientation.
    exif: 1048576,
    // The largest picture, in pixels, a HEVC grid may describe.
    pixels: 64000000,
    // Properties one item may have; real files have fewer than ten.
    associations: 32,
    // The longest string read from a property, such as auxC's type URN.
    text: 256,
  };

  /**
   * Creates a work budget for one parse.
   *
   * @return {function(number=): void}
   *   Charges units of work; throws once the budget is spent.
   */
  function workBudget() {
    let used = 0;
    return (units = 1) => {
      used += units;
      if (used > LIMITS.work) {
        throw new Error('The HEIF structure is too complex to read');
      }
    };
  }

  /**
   * Lists the boxes between two offsets.
   *
   * @param {Uint8Array} b
   *   The file.
   * @param {number} start
   *   Where the first box starts.
   * @param {number} end
   *   Where the parent ends.
   * @param {function(number=): void} spend
   *   The parse's work budget.
   *
   * @return {Array<{type: string, start: number, body: number, end: number}>}
   *   The boxes, in order.
   */
  function boxes(b, start, end, spend) {
    const list = [];
    let pos = start;
    while (pos + 8 <= end) {
      spend();
      if (list.length >= LIMITS.boxes) {
        throw new Error('Too many boxes');
      }
      let size = u32be(b, pos);
      const type = fourcc(b, pos + 4);
      let header = 8;
      if (size === 1) {
        size = readN(b, pos + 8, 8);
        header = 16;
      } else if (size === 0) {
        size = end - pos;
      }
      if (type === 'uuid') {
        header += 16;
      }
      if (size < header || pos + size > end) {
        throw new Error(`Box ${type} overruns its parent`);
      }
      list.push({ type, start: pos, body: pos + header, end: pos + size });
      pos += size;
    }
    return list;
  }

  /**
   * Reads a NUL-terminated string.
   *
   * @param {Uint8Array} b
   *   The bytes.
   * @param {number} at
   *   The offset.
   * @param {number} end
   *   The limit.
   *
   * @return {{value: string, next: number}}
   *   The string, of at most LIMITS.text bytes however long it is, and the
   *   offset after its terminator.
   */
  function cString(b, at, end) {
    let p = at;
    while (p < end && b[p] !== 0) {
      p += 1;
    }
    return {
      value: new TextDecoder().decode(
        b.subarray(at, Math.min(p, end, at + LIMITS.text)),
      ),
      next: p + 1,
    };
  }

  /**
   * Parses the item structure of a HEIF or AVIF file.
   *
   * Every count is checked against the bytes that would have to back it and
   * against LIMITS, and every unit of work is charged to one budget, so a
   * hostile file costs a bounded few milliseconds whatever it claims.
   *
   * @param {Uint8Array} b
   *   The whole file.
   *
   * @return {object}
   *   brands, primaryId, items (a Map of id to item), properties (the ipco
   *   boxes, 1-based) and idat (the box, or null).
   */
  function parse(b) {
    const spend = workBudget();
    const top = boxes(b, 0, b.length, spend);
    const ftyp = top.find((box) => box.type === 'ftyp');
    const meta = top.find((box) => box.type === 'meta');
    if (!ftyp || !meta) {
      throw new Error('Not a HEIF file');
    }
    const brands = [fourcc(b, ftyp.body)];
    for (
      let at = ftyp.body + 8;
      at + 4 <= ftyp.end && brands.length < 64;
      at += 4
    ) {
      brands.push(fourcc(b, at));
    }

    const children = boxes(b, meta.body + 4, meta.end, spend);
    const child = (type) => children.find((box) => box.type === type);
    const items = new Map();
    const item = (id) => {
      if (!items.has(id)) {
        if (items.size >= LIMITS.items) {
          throw new Error('Too many items');
        }
        spend();
        items.set(id, { id, type: '', refs: {}, props: [], location: null });
      }
      return items.get(id);
    };

    const pitm = child('pitm');
    if (!pitm) {
      throw new Error('No primary item');
    }
    const primaryId =
      b[pitm.body] === 0 ? u16be(b, pitm.body + 4) : u32be(b, pitm.body + 4);

    const iinf = child('iinf');
    if (iinf) {
      const v = b[iinf.body];
      const first = iinf.body + 4 + (v === 0 ? 2 : 4);
      boxes(b, first, iinf.end, spend).forEach((infe) => {
        if (infe.type !== 'infe' || b[infe.body] < 2) {
          return;
        }
        const version = b[infe.body];
        let p = infe.body + 4;
        const id = version === 2 ? u16be(b, p) : u32be(b, p);
        p += version === 2 ? 2 : 4;
        p += 2;
        const entry = item(id);
        entry.type = fourcc(b, p);
        entry.hidden = (b[infe.body + 3] & 1) === 1;
        const name = cString(b, p + 4, infe.end);
        if (entry.type === 'mime') {
          entry.contentType = cString(b, name.next, infe.end).value;
        }
      });
    }

    const iloc = child('iloc');
    if (iloc) {
      const v = b[iloc.body];
      let p = iloc.body + 4;
      const offsetSize = b[p] >> 4;
      const lengthSize = b[p] & 15;
      const baseOffsetSize = b[p + 1] >> 4;
      const indexSize = v === 1 || v === 2 ? b[p + 1] & 15 : 0;
      const extentSize = indexSize + offsetSize + lengthSize;
      const idSize = v < 2 ? 2 : 4;
      const headerSize =
        idSize + (v === 1 || v === 2 ? 2 : 0) + 2 + baseOffsetSize + 2;
      p += 2;
      const count = v < 2 ? u16be(b, p) : u32be(b, p);
      p += idSize;
      if (count > LIMITS.items || p + count * headerSize > iloc.end) {
        throw new Error('Item locations overrun');
      }
      for (let i = 0; i < count; i++) {
        spend();
        if (p + headerSize > iloc.end) {
          throw new Error('Item locations overrun');
        }
        const id = idSize === 2 ? u16be(b, p) : u32be(b, p);
        p += idSize;
        let method = 0;
        if (v === 1 || v === 2) {
          method = u16be(b, p) & 15;
          p += 2;
        }
        if (u16be(b, p) !== 0) {
          // Data in another file, which this reader cannot reach.
          throw new Error('Item data is in another file');
        }
        p += 2;
        const baseOffset = readN(b, p, baseOffsetSize);
        p += baseOffsetSize;
        const extentCount = u16be(b, p);
        p += 2;
        // Each extent record must be backed by bytes: a record of zero size
        // could otherwise repeat without end.
        if (
          extentCount < 1 ||
          extentCount > LIMITS.extents ||
          (extentSize === 0 && extentCount > 1) ||
          p + extentCount * extentSize > iloc.end
        ) {
          throw new Error('Item extents are malformed');
        }
        spend(extentCount);
        const extents = [];
        for (let e = 0; e < extentCount; e++) {
          p += indexSize;
          const offset = readN(b, p, offsetSize);
          p += offsetSize;
          const length = readN(b, p, lengthSize);
          p += lengthSize;
          // A length of 0 means "to the end of the source", which only makes
          // sense for an item's only extent.
          if (length < 1 && extentCount > 1) {
            throw new Error('Item extent has no length');
          }
          extents.push({ offset, length });
        }
        item(id).location = { method, baseOffset, extents };
      }
    }

    const iref = child('iref');
    if (iref) {
      const v = b[iref.body];
      const idSize = v === 0 ? 2 : 4;
      let references = 0;
      boxes(b, iref.body + 4, iref.end, spend).forEach((ref) => {
        let p = ref.body;
        const from = idSize === 2 ? u16be(b, p) : u32be(b, p);
        p += idSize;
        const count = u16be(b, p);
        p += 2;
        references += count;
        if (references > LIMITS.references || p + count * idSize > ref.end) {
          throw new Error('Item references are malformed');
        }
        spend(count);
        const entry = item(from);
        if (!entry.refs[ref.type]) {
          entry.refs[ref.type] = [];
        }
        const list = entry.refs[ref.type];
        for (let i = 0; i < count; i++) {
          list.push(idSize === 2 ? u16be(b, p) : u32be(b, p));
          p += idSize;
        }
      });
    }

    let properties = [];
    const iprp = child('iprp');
    if (iprp) {
      const parts = boxes(b, iprp.body, iprp.end, spend);
      const ipco = parts.find((box) => box.type === 'ipco');
      properties = ipco ? boxes(b, ipco.body, ipco.end, spend) : [];
      parts
        .filter((box) => box.type === 'ipma')
        .forEach((ipma) => {
          const v = b[ipma.body];
          const wide = (b[ipma.body + 3] & 1) === 1;
          const idSize = v < 1 ? 2 : 4;
          let p = ipma.body + 4;
          const count = u32be(b, p);
          p += 4;
          if (count > LIMITS.items) {
            throw new Error('Too many property associations');
          }
          for (let i = 0; i < count; i++) {
            spend();
            if (p + idSize + 1 > ipma.end) {
              throw new Error('Property associations overrun');
            }
            const id = idSize === 2 ? u16be(b, p) : u32be(b, p);
            p += idSize;
            const n = b[p];
            p += 1;
            if (p + n * (wide ? 2 : 1) > ipma.end) {
              throw new Error('Property associations overrun');
            }
            spend(n);
            const entry = item(id);
            if (!entry.propIndexes) {
              entry.propIndexes = new Set();
            }
            for (let j = 0; j < n; j++) {
              const value = wide ? u16be(b, p) : b[p];
              p += wide ? 2 : 1;
              const index = wide ? value & 0x7fff : value & 0x7f;
              if (index > 0 && properties[index - 1]) {
                // Each property counts once per item, and an item has few:
                // otherwise one item could name one box a hundred thousand
                // times, and every reader of its properties would pay again.
                if (entry.propIndexes.has(index)) {
                  throw new Error('Duplicate property association');
                }
                if (entry.props.length >= LIMITS.associations) {
                  throw new Error('Too many properties on one item');
                }
                // HEIF allows one property of each transforming kind per
                // item; each would otherwise cost a full-size canvas.
                const { type } = properties[index - 1];
                if (['clap', 'irot', 'imir'].includes(type)) {
                  if (!entry.transformTypes) {
                    entry.transformTypes = new Set();
                  }
                  if (entry.transformTypes.has(type)) {
                    throw new Error('Repeated transform property');
                  }
                  entry.transformTypes.add(type);
                }
                entry.propIndexes.add(index);
                entry.props.push(properties[index - 1]);
              }
            }
          }
        });
    }

    return {
      b,
      brands,
      spend,
      // Item data already built, by item ID, and bytes built so far.
      built: new Map(),
      copied: 0,
      primaryId,
      items,
      properties,
      idat: child('idat') || null,
    };
  }

  /**
   * Resolves an item's extents to byte ranges, without copying anything.
   *
   * @param {object} h
   *   The parsed file.
   * @param {number} id
   *   The item ID.
   *
   * @return {{ranges: Array<Array<number>>, total: number, source: number}}
   *   The ranges, their total length, and the length of the source they are
   *   taken from (the file, or the idat box).
   */
  function itemRanges(h, id) {
    const entry = h.items.get(id);
    if (!entry || !entry.location) {
      throw new Error('Item has no data');
    }
    const { method, baseOffset, extents } = entry.location;
    if (method !== 0 && method !== 1) {
      throw new Error('Unsupported item construction');
    }
    if (method === 1 && !h.idat) {
      throw new Error('Item data box missing');
    }
    const origin = method === 1 ? h.idat.body : 0;
    const limit = method === 1 ? h.idat.end : h.b.length;
    let total = 0;
    const ranges = extents.map((extent) => {
      const from = origin + baseOffset + extent.offset;
      // A length of 0 runs to the end of the source.
      const to = extent.length === 0 ? limit : from + extent.length;
      if (from < origin || to > limit || to <= from) {
        throw new Error('Item data out of range');
      }
      total += to - from;
      return [from, to];
    });
    return { ranges, total, source: limit - origin };
  }

  /**
   * Returns an item's bytes.
   *
   * @param {object} h
   *   The parsed file.
   * @param {number} id
   *   The item ID.
   *
   * @return {Uint8Array}
   *   The item data.
   */
  function itemData(h, id) {
    if (h.built && h.built.has(id)) {
      return h.built.get(id);
    }
    const { ranges, total, source } = itemRanges(h, id);
    // Every extent counts, overlapping or not: an item can never be larger
    // than the bytes it is taken from, and the file's items together can
    // never be built into more than a small multiple of the file.
    if (total > source) {
      throw new Error('Item data is larger than its source');
    }
    const budget = LIMITS.copies * h.b.length;
    if ((h.copied || 0) + total > budget) {
      throw new Error('The HEIF items are too large to read');
    }
    h.copied = (h.copied || 0) + total;
    if (h.spend) {
      h.spend(1 + Math.floor(total / 65536));
    }
    const parts = ranges.map(([from, to]) => h.b.subarray(from, to));
    const data = parts.length === 1 ? parts[0] : concat(parts);
    if (h.built) {
      h.built.set(id, data);
    }
    return data;
  }

  /**
   * Parses one property box, once for the whole file.
   *
   * @param {object} h
   *   The parsed file.
   * @param {object} box
   *   The property box.
   *
   * @return {object}
   *   The type and what is read from it; strings are read only up to
   *   LIMITS.text bytes.
   */
  function parseProperty(h, box) {
    if (!h.parsedBoxes) {
      h.parsedBoxes = new Map();
    }
    if (h.parsedBoxes.has(box.start)) {
      return h.parsedBoxes.get(box.start);
    }
    const { b } = h;
    const p = { type: box.type };
    switch (box.type) {
      case 'ispe':
        p.width = u32be(b, box.body + 4);
        p.height = u32be(b, box.body + 8);
        break;
      case 'hvcC':
      case 'av1C':
        p.config = b.subarray(box.body, box.end);
        break;
      case 'irot':
        p.transform = { type: 'rotate', angle: (b[box.body] & 3) * 90 };
        break;
      case 'imir':
        p.transform = { type: 'mirror', axis: b[box.body] & 1 };
        break;
      case 'clap': {
        const r = (i) => u32be(b, box.body + i * 4) | 0;
        const fraction = (n, d) => (d ? n / d : 0);
        p.transform = {
          type: 'crop',
          width: fraction(r(0), r(1)),
          height: fraction(r(2), r(3)),
          x: fraction(r(4), r(5)),
          y: fraction(r(6), r(7)),
        };
        break;
      }
      case 'auxC':
        p.auxType = cString(
          b,
          box.body + 4,
          Math.min(box.end, box.body + 4 + LIMITS.text),
        ).value;
        break;
      case 'colr':
        if (fourcc(b, box.body) === 'nclx') {
          p.nclx = {
            primaries: u16be(b, box.body + 4),
            transfer: u16be(b, box.body + 6),
            matrix: u16be(b, box.body + 8),
            fullRange: (b[box.body + 10] & 0x80) !== 0,
          };
        } else if (['prof', 'rICC'].includes(fourcc(b, box.body))) {
          p.icc = b.subarray(box.body + 4, box.end);
        }
        break;
      default:
        break;
    }
    h.parsedBoxes.set(box.start, p);
    if (h.spend) {
      h.spend();
    }
    return p;
  }

  /**
   * Reads the properties attached to an item.
   *
   * @param {object} h
   *   The parsed file.
   * @param {object} entry
   *   The item.
   *
   * @return {object}
   *   width, height, config (hvcC or av1C bytes), and transforms in the order
   *   they apply.
   */
  function itemProperties(h, entry) {
    if (entry.properties) {
      return entry.properties;
    }
    // Charged once per item, as the properties are combined; each box is
    // parsed once for the whole file, however many items name it.
    if (h.spend) {
      h.spend(1 + entry.props.length);
    }
    const out = { width: 0, height: 0, config: null, transforms: [] };
    entry.props.forEach((box) => {
      const p = parseProperty(h, box);
      switch (p.type) {
        case 'ispe':
          out.width = p.width;
          out.height = p.height;
          break;
        case 'hvcC':
        case 'av1C':
          out.config = p.config;
          break;
        case 'irot':
        case 'imir':
        case 'clap':
          out.transforms.push(p.transform);
          break;
        case 'auxC':
          out.auxType = p.auxType;
          break;
        case 'colr':
          if (p.nclx) {
            out.nclx = p.nclx;
          }
          if (p.icc) {
            out.icc = p.icc;
          }
          break;
        default:
          break;
      }
    });
    entry.properties = out;
    return out;
  }

  /**
   * Finds the items that point at an item through a reference type.
   *
   * @param {object} h
   *   The parsed file.
   * @param {string} type
   *   The reference type, such as 'cdsc' or 'auxl'.
   * @param {number} id
   *   The referenced item.
   *
   * @return {Array<object>}
   *   The referring items.
   */
  function referrers(h, type, id) {
    // Charged like any other walk over the items.
    if (h.spend) {
      h.spend(1 + h.items.size);
    }
    return Array.from(h.items.values()).filter((entry) =>
      (entry.refs[type] || []).includes(id),
    );
  }

  /**
   * The EXIF orientation recorded for the primary item, if any.
   *
   * @param {object} h
   *   The parsed file.
   * @param {Array<string>} found
   *   Kinds of metadata found so far; appended to.
   *
   * @return {number}
   *   The orientation, 1 to 8.
   */
  function readExif(h, found) {
    const exif = [];
    h.items.forEach((entry) => {
      if (entry.type === 'Exif') {
        found.push(csm.Found.exif);
        exif.push(entry);
      } else if (
        entry.type === 'mime' &&
        /rdf\+xml/.test(entry.contentType || '')
      ) {
        found.push(csm.Found.xmp);
      }
    });
    // Only the EXIF item describing the primary image is read (the first one
    // when none says which), and only up to a sane size: its orientation is
    // all that is needed, and other items can name the same bytes many times.
    const entry =
      exif.find((item) => (item.refs.cdsc || []).includes(h.primaryId)) ||
      exif[0];
    if (!entry) {
      return 1;
    }
    try {
      if (itemRanges(h, entry.id).total > LIMITS.exif) {
        return 1;
      }
      const data = itemData(h, entry.id);
      const tiff = data.subarray(4 + u32be(data, 0));
      const start = csm.bytes.startsWith(tiff, 0, 'Exif\0\0') ? 6 : 0;
      return csm.readTiff(tiff.subarray(start), found).orientation;
    } catch (e) {
      // An unreadable EXIF item changes nothing about the picture.
      return 1;
    }
  }

  /**
   * Reads what processing needs from a HEIF or AVIF file.
   *
   * @param {Uint8Array} b
   *   The whole file.
   * @param {string} format
   *   'heif' or 'avif'.
   *
   * @return {object}
   *   Info in the shape of csm.readInfo().
   */
  function readInfo(b, format) {
    const info = {
      format,
      width: 0,
      height: 0,
      orientation: 1,
      mayHaveAlpha: false,
      animated: false,
      found: [],
      wellFormed: false,
      // HEIF and AVIF metadata is never cleaned losslessly here.
      headerComplete: false,
    };
    try {
      const h = parse(b);
      const primary = h.items.get(h.primaryId);
      if (!primary) {
        return info;
      }
      const props = itemProperties(h, primary);
      let { width, height } = props;
      if (primary.type === 'grid' && (!width || !height)) {
        const grid = itemData(h, primary.id);
        const wide = (grid[1] & 1) === 1;
        width = wide ? u32be(grid, 4) : u16be(grid, 4);
        height = wide ? u32be(grid, 8) : u16be(grid, 6);
      }
      props.transforms.forEach((transform) => {
        if (transform.type === 'rotate' && transform.angle % 180 === 90) {
          [width, height] = [height, width];
        }
      });
      const exifOrientation = readExif(h, info.found);
      const hasTransform = props.transforms.some((t) => t.type !== 'crop');
      if (!hasTransform && exifOrientation >= 5) {
        [width, height] = [height, width];
      }
      info.width = width;
      info.height = height;
      info.codec = primary.type;
      info.exifOrientation = hasTransform ? 1 : exifOrientation;
      // An AVIF sequence plays; a HEIF sequence still has a primary image.
      info.animated = h.brands[0] === 'avis';
      info.mayHaveAlpha = referrers(h, 'auxl', h.primaryId).some((entry) =>
        /alpha/.test(itemProperties(h, entry).auxType || ''),
      );
      info.found = Array.from(new Set(info.found));
      info.wellFormed = true;
      info.parsed = h;
    } catch (e) {
      info.error = e;
    }
    return info;
  }

  /**
   * Builds the WebCodecs codec string for an hvcC record.
   *
   * ISO/IEC 14496-15 annex E: profile space and profile, compatibility flags
   * in reverse bit order, tier and level, then the constraint bytes with
   * trailing zero bytes left out.
   *
   * @param {Uint8Array} c
   *   The hvcC record.
   *
   * @return {string}
   *   For example 'hvc1.1.6.L93.B0'.
   */
  function hevcCodecString(c) {
    if (c.length < 13) {
      throw new Error('Short HEVC configuration');
    }
    const space = ['', 'A', 'B', 'C'][c[1] >> 6];
    const tier = (c[1] >> 5) & 1 ? 'H' : 'L';
    const profile = c[1] & 0x1f;
    let compat = u32be(c, 2);
    let reversed = 0;
    for (let i = 0; i < 32; i++) {
      reversed = (reversed << 1) | (compat & 1);
      compat >>>= 1;
    }
    const constraints = Array.from(c.subarray(6, 12));
    while (constraints.length && constraints[constraints.length - 1] === 0) {
      constraints.pop();
    }
    let codec = `hvc1.${space}${profile}.${(reversed >>> 0).toString(16).toUpperCase()}.${tier}${c[12]}`;
    constraints.forEach((byte) => {
      codec += `.${byte.toString(16).toUpperCase()}`;
    });
    return codec;
  }

  /**
   * WebCodecs names for the code points of ISO/IEC 23091-2 (H.273).
   */
  const PRIMARIES = {
    1: 'bt709',
    5: 'bt470bg',
    6: 'smpte170m',
    9: 'bt2020',
    12: 'smpte432',
  };
  const TRANSFER = {
    1: 'bt709',
    6: 'smpte170m',
    8: 'linear',
    13: 'iec61966-2-1',
    16: 'pq',
    18: 'hlg',
  };
  const MATRIX = {
    0: 'rgb',
    1: 'bt709',
    5: 'bt470bg',
    6: 'smpte170m',
    9: 'bt2020-ncl',
  };

  /**
   * Classifies an ICC profile's primaries by its red colorant.
   *
   * Phones and Macs tag photos with a Display P3 ICC profile rather than an
   * nclx box. The red colorant's X (D50-adapted) tells the common gamuts
   * apart: about 0.436 for sRGB, 0.515 for Display P3, 0.673 for BT.2020.
   *
   * @param {Uint8Array} icc
   *   The profile.
   *
   * @return {string}
   *   A WebCodecs primaries name; 'bt709' (sRGB) when unknown.
   */
  function iccPrimaries(icc) {
    const count = u32be(icc, 128);
    for (let i = 0; i < count && i < 100; i++) {
      const entry = 132 + i * 12;
      if (fourcc(icc, entry) === 'rXYZ') {
        const at = u32be(icc, entry + 4);
        if (fourcc(icc, at) !== 'XYZ ') {
          break;
        }
        const x = (u32be(icc, at + 8) | 0) / 65536;
        if (x > 0.6) {
          return 'bt2020';
        }
        return x > 0.475 ? 'smpte432' : 'bt709';
      }
    }
    return 'bt709';
  }

  /**
   * The color space to decode with, from the item's colr property.
   *
   * HEVC tiles in HEIC files often carry no color description of their own,
   * and a decoder then assumes BT.709. HEIF says the colr property is what
   * counts; without an nclx box MIAF's defaults apply: sRGB transfer, BT.601
   * coefficients, full range, with the primaries of the ICC profile. Getting
   * this wrong shifts every color visibly.
   *
   * @param {object} props
   *   From itemProperties().
   *
   * @return {object}
   *   A VideoColorSpaceInit.
   */
  function colorSpace(props) {
    if (props.nclx) {
      return {
        primaries: PRIMARIES[props.nclx.primaries] || 'bt709',
        transfer: TRANSFER[props.nclx.transfer] || 'iec61966-2-1',
        matrix: MATRIX[props.nclx.matrix] || 'smpte170m',
        fullRange: props.nclx.fullRange,
      };
    }
    return {
      primaries: props.icc ? iccPrimaries(props.icc) : 'bt709',
      transfer: 'iec61966-2-1',
      matrix: 'smpte170m',
      fullRange: true,
    };
  }

  /**
   * Collects what the HEVC decoder needs for the primary image.
   *
   * @param {object} h
   *   The parsed file.
   *
   * @return {object}
   *   codec, description, tileWidth, tileHeight, outputWidth, outputHeight,
   *   tiles ({data, x, y}) and transforms.
   */
  function hevcPlan(h) {
    const primary = h.items.get(h.primaryId);
    const props = itemProperties(h, primary);
    const plan = { transforms: props.transforms, tiles: [] };
    if (primary.type === 'grid') {
      const grid = itemData(h, primary.id);
      const wide = (grid[1] & 1) === 1;
      const rows = grid[2] + 1;
      const columns = grid[3] + 1;
      plan.outputWidth = wide ? u32be(grid, 4) : u16be(grid, 4);
      plan.outputHeight = wide ? u32be(grid, 8) : u16be(grid, 6);
      const ids = primary.refs.dimg || [];
      if (rows * columns > LIMITS.items || ids.length !== rows * columns) {
        throw new Error('Grid tile count does not match');
      }
      const first = itemProperties(h, h.items.get(ids[0]));
      plan.tileWidth = first.width;
      plan.tileHeight = first.height;
      // Bounded by pixels, not by tile count alone: the picture, and the
      // tiles that cover it, which may overhang it by at most one tile.
      const tilePixels = first.width * first.height * rows * columns;
      if (
        plan.outputWidth * plan.outputHeight > LIMITS.pixels ||
        tilePixels > 2 * LIMITS.pixels ||
        columns * first.width < plan.outputWidth ||
        rows * first.height < plan.outputHeight ||
        (columns - 1) * first.width >= plan.outputWidth ||
        (rows - 1) * first.height >= plan.outputHeight
      ) {
        throw new Error('The HEIC grid is too large or does not fit its tiles');
      }
      plan.description = first.config;
      plan.colorSpace = colorSpace(first.nclx || first.icc ? first : props);
      ids.forEach((id, index) => {
        const tile = h.items.get(id);
        if (!tile || tile.type !== 'hvc1') {
          throw new Error('Grid tile is not HEVC');
        }
        // HEIF requires every tile of a grid to be the same size.
        const size = itemProperties(h, tile);
        if (size.width !== first.width || size.height !== first.height) {
          throw new Error('Grid tiles differ in size');
        }
        plan.tiles.push({
          data: itemData(h, id),
          x: (index % columns) * first.width,
          y: Math.floor(index / columns) * first.height,
        });
      });
    } else if (primary.type === 'hvc1') {
      if (props.width * props.height > LIMITS.pixels) {
        throw new Error('The HEIC picture is too large');
      }
      plan.outputWidth = props.width;
      plan.outputHeight = props.height;
      plan.tileWidth = props.width;
      plan.tileHeight = props.height;
      plan.description = props.config;
      plan.colorSpace = colorSpace(props);
      plan.tiles.push({ data: itemData(h, primary.id), x: 0, y: 0 });
    } else {
      throw new Error(`Primary item is ${primary.type}, not HEVC`);
    }
    if (!plan.description || !plan.tileWidth || !plan.outputWidth) {
      throw new Error('Missing HEVC configuration or size');
    }
    plan.codec = hevcCodecString(plan.description);
    return plan;
  }

  /**
   * Applies HEIF transforms (crop, rotate, mirror) to a canvas, in order.
   *
   * @param {OffscreenCanvas|HTMLCanvasElement} source
   *   The decoded image.
   * @param {Array<object>} transforms
   *   From itemProperties().
   * @param {number} scale
   *   The scale the image was decoded at.
   *
   * @return {OffscreenCanvas|HTMLCanvasElement}
   *   The transformed image.
   */
  function applyTransforms(source, transforms, scale = 1) {
    let canvas = source;
    transforms.forEach((t) => {
      const w = canvas.width;
      const h = canvas.height;
      let out;
      let ctx;
      if (t.type === 'crop') {
        // Clean-aperture values are in full-size pixels.
        const cw = Math.max(1, Math.min(w, Math.round(t.width * scale)));
        const ch = Math.max(1, Math.min(h, Math.round(t.height * scale)));
        const left = Math.max(
          0,
          Math.round(t.x * scale + (w - 1) / 2 - (cw - 1) / 2),
        );
        const top = Math.max(
          0,
          Math.round(t.y * scale + (h - 1) / 2 - (ch - 1) / 2),
        );
        out = csm.makeCanvas(cw, ch);
        ctx = out.getContext('2d');
        ctx.drawImage(canvas, left, top, cw, ch, 0, 0, cw, ch);
      } else if (t.type === 'rotate' && t.angle) {
        const swap = t.angle % 180 === 90;
        out = csm.makeCanvas(swap ? h : w, swap ? w : h);
        ctx = out.getContext('2d');
        ctx.translate(out.width / 2, out.height / 2);
        // irot turns anti-clockwise; the canvas turns clockwise.
        ctx.rotate((-t.angle * Math.PI) / 180);
        ctx.drawImage(canvas, -w / 2, -h / 2);
      } else if (t.type === 'mirror') {
        out = csm.makeCanvas(w, h);
        ctx = out.getContext('2d');
        // Axis 0 is vertical (a left-right flip), axis 1 horizontal.
        if (t.axis === 0) {
          ctx.transform(-1, 0, 0, 1, w, 0);
        } else {
          ctx.transform(1, 0, 0, -1, 0, h);
        }
        ctx.drawImage(canvas, 0, 0);
      } else {
        return;
      }
      canvas = out;
    });
    return canvas;
  }

  /**
   * Decodes HEVC tiles with WebCodecs and draws them onto one canvas.
   *
   * One decoder is configured once and given every tile as an independent
   * key frame, which is how HEIF grids are coded.
   *
   * @param {object} plan
   *   From hevcPlan().
   * @param {number} scale
   *   The output scale, at most 1.
   *
   * @return {Promise<OffscreenCanvas|HTMLCanvasElement>}
   *   The assembled image, before transforms.
   */
  function decodeTiles(plan, scale = 1) {
    // Tiles are drawn straight at the output scale, so a large photo never
    // needs a full-size canvas.
    const sx = (x) => Math.round(x * scale);
    const canvas = csm.makeCanvas(
      Math.max(1, sx(plan.outputWidth)),
      Math.max(1, sx(plan.outputHeight)),
    );
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingQuality = 'high';
    return new Promise((resolve, reject) => {
      let drawn = 0;
      let settled = false;
      let timer = null;
      let decoder = null;
      const finish = (error) => {
        if (settled) {
          return;
        }
        settled = true;
        clearTimeout(timer);
        if (decoder && decoder.state !== 'closed') {
          decoder.close();
        }
        if (error) {
          reject(error);
        } else if (drawn !== plan.tiles.length) {
          reject(new Error('Some HEIC tiles did not decode'));
        } else {
          resolve(canvas);
        }
      };
      // A platform decoder that stalls on a bad bitstream never settles.
      timer = setTimeout(
        () => finish(new Error('The HEVC decoder did not finish')),
        CODEC_TIMEOUT,
      );
      try {
        decoder = new window.VideoDecoder({
          output: (frame) => {
            const tile = plan.tiles[frame.timestamp];
            try {
              if (tile) {
                const x = sx(tile.x);
                const y = sx(tile.y);
                ctx.drawImage(
                  frame,
                  x,
                  y,
                  sx(tile.x + plan.tileWidth) - x,
                  sx(tile.y + plan.tileHeight) - y,
                );
                drawn += 1;
              }
            } finally {
              frame.close();
            }
          },
          error: (error) => finish(error),
        });
        decoder.configure({
          codec: plan.codec,
          codedWidth: plan.tileWidth,
          codedHeight: plan.tileHeight,
          description: plan.description,
          colorSpace: plan.colorSpace,
        });
        plan.tiles.forEach((tile, index) => {
          decoder.decode(
            new window.EncodedVideoChunk({
              type: 'key',
              timestamp: index,
              data: tile.data,
            }),
          );
        });
        decoder.flush().then(
          () => finish(null),
          (error) => finish(error),
        );
      } catch (error) {
        finish(error);
      }
    });
  }

  /**
   * Applies an EXIF orientation (2 to 8) to a canvas.
   *
   * @param {OffscreenCanvas|HTMLCanvasElement} source
   *   The image.
   * @param {number} orientation
   *   The EXIF orientation.
   *
   * @return {OffscreenCanvas|HTMLCanvasElement}
   *   The upright image.
   */
  function applyExifOrientation(source, orientation) {
    if (orientation < 2 || orientation > 8) {
      return source;
    }
    const w = source.width;
    const h = source.height;
    const swap = orientation >= 5;
    const out = csm.makeCanvas(swap ? h : w, swap ? w : h);
    const ctx = out.getContext('2d');
    const matrices = {
      2: [-1, 0, 0, 1, w, 0],
      3: [-1, 0, 0, -1, w, h],
      4: [1, 0, 0, -1, 0, h],
      5: [0, 1, 1, 0, 0, 0],
      6: [0, 1, -1, 0, h, 0],
      7: [0, -1, -1, 0, h, w],
      8: [0, -1, 1, 0, 0, w],
    };
    ctx.transform(...matrices[orientation]);
    ctx.drawImage(source, 0, 0);
    return out;
  }

  /**
   * Draws an image source onto a new canvas of its own size.
   *
   * @param {CanvasImageSource} source
   *   An ImageBitmap or VideoFrame.
   * @param {number} width
   *   Its width.
   * @param {number} height
   *   Its height.
   *
   * @return {OffscreenCanvas|HTMLCanvasElement}
   *   The canvas.
   */
  function toCanvas(source, width, height) {
    const canvas = csm.makeCanvas(width, height);
    canvas.getContext('2d').drawImage(source, 0, 0);
    return canvas;
  }

  /**
   * Decodes a HEIC or HEIF photo into an upright canvas.
   *
   * Tries, in order: the browser's own image decoder through
   * createImageBitmap and then an image element (Safari 17), WebCodecs'
   * ImageDecoder, and the container parsed here with the platform HEVC video
   * decoder (Chrome and Edge on macOS, and on Windows with the HEVC
   * extension).
   *
   * @param {File} file
   *   The photo.
   * @param {object} info
   *   From csm.readInfo().
   * @param {number} scale
   *   The output scale, at most 1, so large photos are decoded small.
   *
   * @return {Promise<OffscreenCanvas|HTMLCanvasElement>}
   *   The decoded image.
   */
  async function decode(file, info, scale = 1) {
    try {
      // Scaled while decoding where the browser's own decoder is used.
      const bitmap = await createImageBitmap(
        file,
        scale < 1 && info.width
          ? {
              resizeWidth: Math.max(1, Math.round(info.width * scale)),
              resizeQuality: 'high',
            }
          : {},
      );
      try {
        return toCanvas(bitmap, bitmap.width, bitmap.height);
      } finally {
        bitmap.close();
      }
    } catch (e) {
      // Not decodable natively; try the next way.
    }

    // WebKit documents HEIC support for <img> (Safari 17); an image element
    // is tried as well in case createImageBitmap does not share it.
    if (typeof window.Image === 'function') {
      const url = URL.createObjectURL(file);
      try {
        const img = new window.Image();
        img.src = url;
        await img.decode();
        if (img.naturalWidth > 0) {
          return toCanvas(img, img.naturalWidth, img.naturalHeight);
        }
      } catch (e) {
        // Not decodable by the image element either.
      } finally {
        URL.revokeObjectURL(url);
      }
    }

    if (window.ImageDecoder) {
      const type = file.type || 'image/heic';
      let supported = false;
      try {
        supported = await window.ImageDecoder.isTypeSupported(type);
      } catch (e) {
        supported = false;
      }
      if (supported) {
        const decoder = new window.ImageDecoder({ type, data: file.stream() });
        let timer;
        try {
          const result = await Promise.race([
            decoder.decode(),
            new Promise((resolve, reject) => {
              timer = setTimeout(
                () => reject(new Error('timeout')),
                IMAGE_DECODER_TIMEOUT,
              );
            }),
          ]);
          const frame = result.image;
          try {
            return toCanvas(frame, frame.displayWidth, frame.displayHeight);
          } finally {
            frame.close();
          }
        } catch (e) {
          // Fall through to the HEVC decoder.
        } finally {
          clearTimeout(timer);
          decoder.close();
        }
      }
    }

    if (!info.parsed) {
      throw new Error('The HEIC file could not be read');
    }
    // No planning where nothing could decode the plan: it is the costliest
    // part of reading the file.
    if (
      !window.isSecureContext ||
      !window.VideoDecoder ||
      !window.EncodedVideoChunk
    ) {
      throw new HeicUnsupportedError('No HEVC decoder');
    }
    const plan = hevcPlan(info.parsed);
    let support = { supported: false };
    try {
      support = await window.VideoDecoder.isConfigSupported({
        codec: plan.codec,
        codedWidth: plan.tileWidth,
        codedHeight: plan.tileHeight,
        description: plan.description,
      });
    } catch (e) {
      support = { supported: false };
    }
    if (!support.supported) {
      throw new HeicUnsupportedError('HEVC is not supported');
    }
    const canvas = await decodeTiles(plan, scale);
    const hasTransform = plan.transforms.some((t) => t.type !== 'crop');
    const transformed = applyTransforms(canvas, plan.transforms, scale);
    return hasTransform
      ? transformed
      : applyExifOrientation(transformed, info.exifOrientation || 1);
  }

  /**
   * Explains, in the editor's terms, why a HEIC photo could not be converted.
   *
   * @return {string}
   *   A translated sentence or two.
   */
  function unsupportedMessage() {
    if (!window.isSecureContext) {
      return Drupal.t(
        'HEIC photos can only be converted when the site is opened over HTTPS. Upload a JPEG instead, or ask the site administrator.',
      );
    }
    const ua = navigator.userAgent || '';
    const platform =
      (navigator.userAgentData && navigator.userAgentData.platform) ||
      navigator.platform ||
      ua;
    if (/Firefox|FxiOS/i.test(ua)) {
      return Drupal.t(
        'Firefox cannot read HEIC photos. Try Safari, Chrome or Edge, or upload a JPEG instead.',
      );
    }
    if (/Win/i.test(platform)) {
      return Drupal.t(
        'This browser could not read the HEIC photo. Installing the HEVC Video Extensions from the Microsoft Store lets Chrome and Edge convert it; or upload a JPEG instead.',
      );
    }
    if (/Linux|X11/i.test(platform) && !/Android|CrOS/i.test(platform)) {
      return Drupal.t(
        'This computer has no HEIC decoder. Upload a JPEG instead.',
      );
    }
    return Drupal.t(
      'This browser could not read the HEIC photo. Try another browser, such as Safari, or upload a JPEG instead.',
    );
  }

  csm.heif = {
    parse,
    colorSpace,
    iccPrimaries,
    itemData,
    readInfo,
    hevcCodecString,
    hevcPlan,
    decode,
    unsupportedMessage,
    HeicUnsupportedError,
    LIMITS,
  };
})(Drupal);
