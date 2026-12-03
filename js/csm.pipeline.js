/**
 * @file
 * Client-Side Media: deciding what to do with a file, and doing it.
 *
 * The rules, in order of importance:
 * - Never make a file worse than the server would. Anything this code cannot
 *   do well is uploaded untouched, and the server applies the same limits.
 * - Never re-encode without a reason. Resizing, rotating a sideways photo and
 *   converting the format are reasons; removing metadata is not, because it
 *   can be done on the container without touching the picture.
 * - Never produce a file the field would refuse: only formats the field
 *   accepts are written, and never smaller than the field's minimum size.
 */

((Drupal) => {
  const csm = Drupal.clientSideMedia;

  /**
   * Images above this many pixels are left for the server.
   *
   * Decoding needs four bytes per pixel, so 100 megapixels is 400 MB before
   * any working copy; phones and tablets kill tabs well before that. JPEG,
   * PNG and WebP are decoded straight to the output size where the browser
   * can, which keeps most of that from being allocated.
   */
  const MAX_PIXELS = 100000000;

  /**
   * The same limit for HEIC.
   *
   * A HEIC is decoded tile by tile into a canvas of the output size, but
   * Safari's own decoder, used first, decodes the whole picture before
   * scaling it, so HEIC gets a lower ceiling. Phone cameras stay below it:
   * 48 megapixels is the largest an iPhone writes.
   */
  const HEIC_MAX_PIXELS = 64000000;

  /**
   * The canonical extension for each output format.
   */
  const EXTENSION = { jpeg: 'jpg', png: 'png', webp: 'webp', avif: 'avif' };
  const MIME = {
    jpeg: 'image/jpeg',
    png: 'image/png',
    webp: 'image/webp',
    avif: 'image/avif',
  };
  const ALPHA = { png: true, webp: true, jpeg: false, avif: false };

  /**
   * Creates a canvas, offscreen where the browser allows.
   *
   * @param {number} width
   *   The width.
   * @param {number} height
   *   The height.
   *
   * @return {OffscreenCanvas|HTMLCanvasElement}
   *   The canvas.
   */
  csm.makeCanvas = (width, height) => {
    if (typeof window.OffscreenCanvas === 'function') {
      return new window.OffscreenCanvas(width, height);
    }
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    return canvas;
  };

  /**
   * Encodes a canvas with the browser's own encoder.
   *
   * @param {OffscreenCanvas|HTMLCanvasElement} canvas
   *   The image.
   * @param {string} type
   *   The MIME type.
   * @param {number} quality
   *   From 0 to 1.
   *
   * @return {Promise<Blob|null>}
   *   The file, or null when the browser cannot write that type. Browsers
   *   quietly substitute PNG for types they cannot write, so the result's
   *   type is checked.
   */
  async function canvasEncode(canvas, type, quality) {
    let blob = null;
    if (typeof canvas.convertToBlob === 'function') {
      blob = await canvas.convertToBlob({ type, quality });
    } else {
      blob = await new Promise((resolve) => {
        canvas.toBlob(resolve, type, quality);
      });
    }
    return blob && blob.type === type ? blob : null;
  }

  /**
   * Whether the decoder turns JPEGs upright from their EXIF orientation.
   *
   * Rotation is done by decoding with imageOrientation 'from-image' (Safari
   * 16 and later, Chrome, Firefox). A browser that ignores it would produce a
   * sideways photo with its orientation tag removed, which is worse than
   * leaving it alone, so this is checked rather than assumed: a 2 x 1 JPEG
   * tagged "rotate 90 degrees" must decode as 1 x 2.
   *
   * @return {Promise<boolean>}
   *   TRUE when orientation is applied.
   */
  async function appliesOrientation() {
    try {
      const wide = csm.makeCanvas(2, 1);
      wide.getContext('2d').fillRect(0, 0, 2, 1);
      const blob = await canvasEncode(wide, 'image/jpeg', 0.9);
      if (!blob) {
        return false;
      }
      const jpeg = new Uint8Array(await blob.arrayBuffer());
      // A minimal EXIF block: big-endian TIFF, one IFD entry, orientation 6.
      const exif = Uint8Array.of(
        0xff,
        0xe1,
        0x00,
        0x22,
        0x45,
        0x78,
        0x69,
        0x66,
        0x00,
        0x00,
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
        0x00,
        0x06,
        0x00,
        0x00,
        0x00,
        0x00,
        0x00,
        0x00,
      );
      const tagged = csm.bytes.concat([
        jpeg.subarray(0, 2),
        exif,
        jpeg.subarray(2),
      ]);
      const bitmap = await createImageBitmap(
        new Blob([tagged], { type: 'image/jpeg' }),
        {
          imageOrientation: 'from-image',
        },
      );
      const upright = bitmap.width === 1 && bitmap.height === 2;
      bitmap.close();
      return upright;
    } catch (e) {
      return false;
    }
  }

  /**
   * Whether the decoder turns PNGs upright from an eXIf orientation.
   *
   * Checked the same way as for JPEG, with the eXIf chunk the metadata
   * cleaner writes. A browser that ignores it shows such a PNG as stored, so
   * re-encoding it there would change how it looks elsewhere.
   *
   * @return {Promise<boolean>}
   *   TRUE when orientation is applied.
   */
  async function appliesPngOrientation() {
    try {
      const wide = csm.makeCanvas(2, 1);
      wide.getContext('2d').fillRect(0, 0, 2, 1);
      const blob = await canvasEncode(wide, 'image/png', 1);
      if (!blob) {
        return false;
      }
      const tagged = csm.stripLossless(
        new Uint8Array(await blob.arrayBuffer()),
        6,
      );
      if (!tagged) {
        return false;
      }
      const bitmap = await createImageBitmap(
        new Blob([tagged], { type: 'image/png' }),
        { imageOrientation: 'from-image' },
      );
      const upright = bitmap.width === 1 && bitmap.height === 2;
      bitmap.close();
      return upright;
    } catch (e) {
      return false;
    }
  }

  let capabilitiesPromise = null;

  /**
   * Detects what this browser can do. The result is cached.
   *
   * @return {Promise<object>}
   *   supported (whether processing can run at all), reason (when not),
   *   formats (writable formats), avif, heicNative (Safari's decoder),
   *   hevc (WebCodecs video decoding is offered) and secure.
   */
  csm.capabilities = () => {
    if (capabilitiesPromise) {
      return capabilitiesPromise;
    }
    capabilitiesPromise = (async () => {
      const caps = {
        supported: false,
        reason: '',
        formats: { jpeg: false, png: false, webp: false, avif: false },
        secure: !!window.isSecureContext,
        hevc: !!(window.isSecureContext && window.VideoDecoder),
      };
      if (typeof window.createImageBitmap !== 'function') {
        caps.reason = Drupal.t('The browser cannot decode images in scripts.');
        return caps;
      }
      try {
        const transfer = new DataTransfer();
        transfer.items.add(new File(['x'], 'x.txt', { type: 'text/plain' }));
        const input = document.createElement('input');
        input.type = 'file';
        input.files = transfer.files;
        if (!input.files || input.files.length !== 1) {
          throw new Error('files is read-only');
        }
      } catch (e) {
        caps.reason = Drupal.t(
          'The browser cannot replace the files of an upload field.',
        );
        return caps;
      }
      const probe = csm.makeCanvas(2, 2);
      const ctx = probe.getContext('2d');
      if (!ctx) {
        caps.reason = Drupal.t('The browser has no 2D canvas.');
        return caps;
      }
      ctx.fillRect(0, 0, 1, 1);
      const writes = await Promise.all(
        ['jpeg', 'png', 'webp'].map((format) =>
          canvasEncode(probe, MIME[format], 0.8).then(
            (blob) => !!blob,
            () => false,
          ),
        ),
      );
      caps.formats.jpeg = writes[0];
      caps.formats.png = writes[1];
      caps.formats.webp = writes[2];
      caps.orientation = await appliesOrientation();
      caps.pngOrientation = await appliesPngOrientation();
      caps.formats.avif = await csm.avif.isSupported();
      caps.supported = caps.formats.jpeg && caps.formats.png;
      if (!caps.supported) {
        caps.reason = Drupal.t('The browser cannot write JPEG and PNG.');
      }
      return caps;
    })();
    return capabilitiesPromise;
  };

  /**
   * Whether an extension list allows a format.
   *
   * @param {Array<string>} extensions
   *   Allowed extensions; empty allows everything.
   * @param {string} format
   *   The format.
   *
   * @return {boolean}
   *   TRUE when allowed.
   */
  function allows(extensions, format) {
    if (!extensions || !extensions.length) {
      return true;
    }
    const names = format === 'jpeg' ? ['jpg', 'jpeg'] : [EXTENSION[format]];
    return names.some((name) => extensions.includes(name));
  }

  /**
   * Lists the formats to try, best first.
   *
   * @param {string} source
   *   The source format.
   * @param {object} settings
   *   The element settings.
   * @param {object} caps
   *   From csm.capabilities().
   * @param {boolean} needsAlpha
   *   Whether the result must keep transparency.
   *
   * @return {Array<string>}
   *   Writable, allowed formats in order of preference.
   */
  function candidates(source, settings, caps, needsAlpha) {
    let preferred = settings.format;
    if (preferred === 'original') {
      preferred = { heif: 'jpeg', bmp: 'png', gif: 'png' }[source] || source;
    }
    const order = [preferred];
    // Fallbacks apply to a format the site chose. Keeping the original
    // format means exactly that: an AVIF this browser cannot write is left
    // for the server, not turned into a JPEG.
    if (settings.format === 'avif') {
      order.push('webp', 'jpeg');
    } else if (settings.format === 'webp') {
      order.push('jpeg');
    }
    if (needsAlpha) {
      // Keep the chosen format if it has transparency, then the source's own
      // format, and only then another one.
      const keeping = order.filter((f) => ALPHA[f]);
      if (ALPHA[source]) {
        keeping.push(source);
      }
      order.splice(0, order.length, ...keeping, 'webp', 'png');
    }
    // The source format itself is the last resort when it can be written.
    order.push(source === 'heif' ? 'jpeg' : source);
    return Array.from(new Set(order)).filter(
      (format) => caps.formats[format] && allows(settings.extensions, format),
    );
  }
  csm.candidates = candidates;

  /**
   * Computes the output size: within the maximum, never upscaled, never
   * below the minimum.
   *
   * @param {number} width
   *   The upright width.
   * @param {number} height
   *   The upright height.
   * @param {object} settings
   *   The element settings.
   *
   * @return {{width: number, height: number, resized: boolean}}
   *   The target size.
   */
  function targetSize(width, height, settings) {
    let scale = 1;
    if (settings.maxWidth > 0) {
      scale = Math.min(scale, settings.maxWidth / width);
    }
    if (settings.maxHeight > 0) {
      scale = Math.min(scale, settings.maxHeight / height);
    }
    if (settings.minWidth > 0) {
      scale = Math.max(scale, settings.minWidth / width);
    }
    if (settings.minHeight > 0) {
      scale = Math.max(scale, settings.minHeight / height);
    }
    scale = Math.min(scale, 1);
    if (scale >= 1) {
      return { width, height, resized: false };
    }
    return {
      width: Math.max(1, Math.round(width * scale)),
      height: Math.max(1, Math.round(height * scale)),
      resized: true,
    };
  }
  csm.targetSize = targetSize;

  /**
   * Whether the plan for a file needs its HEIF or AVIF container parsed.
   *
   * csm.readInfo() leaves those containers unparsed, so a file the browser
   * will not touch is never parsed at all: a HEIC with conversion off, or an
   * AVIF when no format the field accepts can be written here.
   *
   * @param {object} info
   *   From csm.readInfo().
   * @param {object} settings
   *   The element settings.
   * @param {object} caps
   *   From csm.capabilities().
   *
   * @return {boolean}
   *   TRUE when csm.heif.readInfo() should run.
   */
  csm.needsContainer = (info, settings, caps) => {
    if (info.container !== 'unparsed') {
      return false;
    }
    if (info.format === 'heif') {
      return !!settings.convertHeic;
    }
    return candidates(info.format, settings, caps, false).length > 0;
  };

  /**
   * Decides what to do with a file.
   *
   * @param {object} info
   *   From csm.readInfo(), with HEIF and AVIF containers parsed where
   *   csm.needsContainer() says so.
   * @param {object} settings
   *   The element settings.
   * @param {object} caps
   *   From csm.capabilities().
   *
   * @return {object}
   *   action ('pass', 'strip' or 'encode'), reason, and for 'encode' the
   *   target size, the candidate formats and why it re-encodes. metadataKept
   *   is set when metadata that should go could not be removed here.
   */
  csm.plan = (info, settings, caps) => {
    const pass = (reason, extra = {}) => ({ action: 'pass', reason, ...extra });
    if (!info.format) {
      return pass('not-image');
    }
    const canStrip = ['jpeg', 'png', 'webp'].includes(info.format);
    const hasMetadata = info.found.length > 0;
    if (canStrip && !info.headerComplete) {
      // The part of the file that can hold metadata could not be walked, so
      // a lossless clean cannot be trusted. Re-encoding writes no metadata.
      if (!settings.stripMetadata) {
        return pass('unreadable');
      }
      if (info.animated) {
        return pass('damaged', { metadataKept: true });
      }
      const formats = candidates(info.format, settings, caps, false);
      if (!formats.length) {
        return pass('damaged', { metadataKept: true });
      }
      return {
        action: 'encode',
        reasons: ['strip'],
        // Unknown until decoded: the header may not have been reached.
        width: 0,
        height: 0,
        formats,
        damaged: true,
      };
    }
    if (!info.wellFormed) {
      // Cut short or damaged after the header: everything that can hold
      // metadata was walked, so it is cleaned without decoding. Anything
      // more is left to the server, which sees what the toolkit can read.
      return settings.stripMetadata && canStrip && hasMetadata
        ? { action: 'strip', reason: 'damaged' }
        : pass('unreadable');
    }
    if (info.animated) {
      return settings.stripMetadata && canStrip && hasMetadata
        ? { action: 'strip', reason: 'animated' }
        : pass('animated');
    }
    if (info.container === 'unparsed') {
      return pass(info.format === 'heif' ? 'heic-off' : 'no-format');
    }
    if (info.format === 'heif' && !settings.convertHeic) {
      return pass('heic-off');
    }
    if (!info.width || !info.height) {
      return pass('unreadable');
    }
    if (
      info.width * info.height >
      (info.format === 'heif' ? HEIC_MAX_PIXELS : MAX_PIXELS)
    ) {
      return pass('too-large');
    }

    // The decoder applies EXIF orientation, so the target size is computed
    // on the upright picture.
    const swap = canStrip && info.orientation >= 5;
    const width = swap ? info.height : info.width;
    const height = swap ? info.width : info.height;
    const size = targetSize(width, height, settings);
    const formats = candidates(info.format, settings, caps, false);
    const preferred = formats[0];
    const reasons = [];
    if (info.format === 'heif') {
      reasons.push('convert');
    }
    if (size.resized) {
      reasons.push('resize');
    }
    if (preferred && preferred !== info.format && info.format !== 'heif') {
      reasons.push('convert');
    }
    if (
      settings.stripMetadata &&
      info.format === 'jpeg' &&
      info.orientation > 1
    ) {
      // Without a decoder that applies orientation, the server rotates.
      if (caps.orientation === false) {
        return pass('no-orientation');
      }
      reasons.push('rotate');
    }
    if (reasons.length && info.orientation > 1) {
      // A re-encode writes no orientation tag, so the decoder must apply it.
      // Where it is not known to, the file is left for the server.
      const applied =
        (info.format === 'jpeg' && caps.orientation !== false) ||
        (info.format === 'png' && caps.pngOrientation === true);
      if (!applied) {
        return pass('no-orientation');
      }
      if (!reasons.includes('rotate')) {
        reasons.push('rotate');
      }
    }
    // Work is needed but no format the field accepts can be written here:
    // the server gets the original.
    if (!preferred && (reasons.length || info.format === 'bmp')) {
      return pass('no-format');
    }
    // A GIF is only converted when it has to be resized; a static GIF that
    // fits is not worth turning into a PNG.
    if (info.format === 'gif' && !size.resized) {
      return pass('nothing-to-do');
    }
    if (reasons.length) {
      return {
        action: 'encode',
        reasons: Array.from(new Set(reasons)),
        width: size.width,
        height: size.height,
        formats,
      };
    }
    if (settings.stripMetadata && hasMetadata) {
      if (canStrip) {
        return { action: 'strip', reason: 'metadata' };
      }
      if (info.format === 'avif' && formats.includes('avif')) {
        return {
          action: 'encode',
          reasons: ['strip'],
          width: size.width,
          height: size.height,
          formats,
        };
      }
    }
    return pass('nothing-to-do');
  };

  /**
   * Decodes a file into an upright canvas of the target size.
   *
   * @param {File} file
   *   The file.
   * @param {object} info
   *   From csm.readInfo().
   * @param {number} width
   *   The planned width, from the file's own header.
   * @param {number} height
   *   The planned height.
   * @param {object} settings
   *   The element settings, to recompute the size from what the browser
   *   actually decoded.
   *
   * @return {Promise<{canvas: (OffscreenCanvas|HTMLCanvasElement), width: number, height: number}>}
   *   The image at the target size, and the upright size it was decoded
   *   from (when decoded at the output size, the planned size).
   */
  async function decodeScaled(file, info, width, height, settings) {
    let source;
    let sourceWidth;
    let sourceHeight;
    let release = () => {};
    let targetWidth = width;
    let targetHeight = height;
    if (info.format === 'heif') {
      // Decoded straight to the planned size where the decoder allows.
      const scale = width && info.width ? Math.min(1, width / info.width) : 1;
      source = await csm.heif.decode(file, info, scale);
      sourceWidth = source.width;
      sourceHeight = source.height;
      ({ width: targetWidth, height: targetHeight } = targetSize(
        sourceWidth,
        sourceHeight,
        settings,
      ));
    } else {
      // Scaling while decoding keeps memory to the output size. Only the
      // width is given, so the browser keeps the proportions of the picture
      // as it shows it; if that is not the shape the plan expected (the
      // browser read the orientation differently, or ignores the option),
      // the full decode below decides.
      let bitmap = null;
      const swap = info.orientation >= 5;
      const uprightWidth = swap ? info.height : info.width;
      if (width > 0 && width < uprightWidth) {
        try {
          bitmap = await createImageBitmap(file, {
            imageOrientation: 'from-image',
            resizeWidth: width,
            resizeQuality: 'high',
          });
          if (bitmap.width !== width || Math.abs(bitmap.height - height) > 1) {
            bitmap.close();
            bitmap = null;
          }
        } catch (e) {
          bitmap = null;
        }
      }
      if (!bitmap) {
        bitmap = await createImageBitmap(file, {
          imageOrientation: 'from-image',
        });
        ({ width: targetWidth, height: targetHeight } = targetSize(
          bitmap.width,
          bitmap.height,
          settings,
        ));
      }
      source = bitmap;
      sourceWidth = bitmap.width;
      sourceHeight = bitmap.height;
      release = () => bitmap.close();
    }
    try {
      // Halve repeatedly first: one large bilinear step aliases in browsers
      // whose high-quality smoothing is still bilinear.
      let current = source;
      let cw = sourceWidth;
      let ch = sourceHeight;
      while (
        cw / 2 >= targetWidth &&
        ch / 2 >= targetHeight &&
        cw > 1 &&
        ch > 1
      ) {
        const half = csm.makeCanvas(
          Math.max(targetWidth, Math.round(cw / 2)),
          Math.max(targetHeight, Math.round(ch / 2)),
        );
        const halfContext = half.getContext('2d');
        halfContext.imageSmoothingQuality = 'high';
        halfContext.drawImage(current, 0, 0, half.width, half.height);
        current = half;
        cw = half.width;
        ch = half.height;
      }
      const out = csm.makeCanvas(targetWidth, targetHeight);
      const ctx = out.getContext('2d');
      if (!ctx) {
        throw new Error('Canvas too large for this device');
      }
      ctx.imageSmoothingQuality = 'high';
      ctx.drawImage(current, 0, 0, targetWidth, targetHeight);
      // A HEIC's size is already upright in info; a JPEG, PNG or WebP's is
      // as stored. A decode at the output size says nothing of the original.
      let decodedWidth = sourceWidth;
      let decodedHeight = sourceHeight;
      if (info.format === 'heif' && info.width && info.height) {
        decodedWidth = info.width;
        decodedHeight = info.height;
      } else if (info.width && sourceWidth === width) {
        const swap = info.orientation >= 5;
        decodedWidth = swap ? info.height : info.width;
        decodedHeight = swap ? info.width : info.height;
      }
      return { canvas: out, width: decodedWidth, height: decodedHeight };
    } finally {
      release();
    }
  }

  /**
   * Whether any pixel of a canvas is not fully opaque.
   *
   * @param {OffscreenCanvas|HTMLCanvasElement} canvas
   *   The image.
   *
   * @return {boolean}
   *   TRUE when transparency is present.
   */
  function hasTransparency(canvas) {
    const { data } = canvas
      .getContext('2d')
      .getImageData(0, 0, canvas.width, canvas.height);
    for (let i = 3; i < data.length; i += 4) {
      if (data[i] < 255) {
        return true;
      }
    }
    return false;
  }

  /**
   * Draws an image over white, for formats without transparency.
   *
   * @param {OffscreenCanvas|HTMLCanvasElement} canvas
   *   The image.
   *
   * @return {OffscreenCanvas|HTMLCanvasElement}
   *   An opaque copy.
   */
  function flatten(canvas) {
    const out = csm.makeCanvas(canvas.width, canvas.height);
    const ctx = out.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, out.width, out.height);
    ctx.drawImage(canvas, 0, 0);
    return out;
  }

  /**
   * Replaces a file name's extension.
   *
   * @param {string} name
   *   The original name.
   * @param {string} format
   *   The new format.
   *
   * @return {string}
   *   The new name.
   */
  function rename(name, format) {
    const base = name.replace(/\.[^./\\]+$/, '') || 'image';
    return `${base}.${EXTENSION[format]}`;
  }

  /**
   * Processes one file.
   *
   * @param {File} file
   *   The selected file.
   * @param {object} settings
   *   The element settings.
   *
   * @return {Promise<object>}
   *   file (the file to upload, possibly the original), changed, actions
   *   (what was done: resize, convert, rotate, strip, location), before and
   *   after (format, width, height, size), reason when passed through, and
   *   ms (the time taken).
   */
  csm.processFile = async (file, settings) => {
    const started = performance.now();
    const caps = await csm.capabilities();
    const bytes = new Uint8Array(await file.arrayBuffer());
    let info = csm.readInfo(bytes);
    if (caps.supported && csm.needsContainer(info, settings, caps)) {
      // Bounded: a hostile container throws within a fixed amount of work,
      // and the file then goes up as it is.
      info = csm.heif.readInfo(bytes, info.format);
    }
    const before = {
      format: info.format,
      width: info.width,
      height: info.height,
      size: file.size,
    };
    const swapped =
      ['jpeg', 'png', 'webp'].includes(info.format) && info.orientation >= 5;
    const result = {
      file,
      changed: false,
      actions: [],
      before,
      after: before,
      // The size as the picture is shown, for messages.
      upright: {
        width: swapped ? info.height : info.width,
        height: swapped ? info.width : info.height,
      },
      info,
    };
    const done = () => {
      result.ms = Math.round(performance.now() - started);
      return result;
    };
    if (!caps.supported) {
      result.reason = 'unsupported';
      return done();
    }
    const plan = csm.plan(info, settings, caps);
    result.plan = plan;
    result.metadataKept = !!plan.metadataKept;
    if (plan.action === 'pass') {
      result.reason = plan.reason;
      return done();
    }
    const located = info.found.includes(csm.Found.location);
    // Removes the metadata without re-encoding, keeping the orientation as a
    // tag; FALSE when there is nothing to remove or it cannot be done.
    const stripInPlace = () => {
      const clean = csm.stripLossless(bytes, info.orientation);
      if (!clean || clean.length >= bytes.length) {
        return false;
      }
      result.file = new File([clean], file.name, {
        type: file.type || MIME[info.format],
        lastModified: file.lastModified,
      });
      result.changed = true;
      result.actions = ['strip'];
      if (located) {
        result.actions.push('location');
      }
      result.after = { ...before, size: clean.length };
      return true;
    };

    if (plan.action === 'strip') {
      // A PNG or WebP keeps its orientation as a minimal tag; a JPEG that
      // needed turning was planned as a re-encode instead.
      if (!stripInPlace()) {
        result.reason = 'nothing-to-do';
      }
      return done();
    }

    let canvas;
    let decoded;
    try {
      decoded = await decodeScaled(
        file,
        info,
        plan.width,
        plan.height,
        settings,
      );
      ({ canvas } = decoded);
    } catch (error) {
      if (plan.damaged) {
        // A damaged file this browser cannot decode either: the server tries
        // again, and the editor is told its metadata may remain.
        result.reason = 'damaged';
        result.metadataKept = true;
        return done();
      }
      // The caller words a failed HEIC conversion differently.
      error.format = info.format;
      throw error;
    }
    let { formats } = plan;
    let transparent = false;
    if (info.mayHaveAlpha && formats.some((f) => !ALPHA[f])) {
      transparent = hasTransparency(canvas);
      if (transparent) {
        const keeping = candidates(info.format, settings, caps, true);
        if (keeping.length) {
          formats = keeping;
        }
      }
    }

    let blob = null;
    let format = null;
    const quality = settings.quality / 100;
    for (let i = 0; i < formats.length && !blob; i++) {
      format = formats[i];
      // A format without transparency gets the picture over white rather
      // than over black.
      const source = transparent && !ALPHA[format] ? flatten(canvas) : canvas;
      try {
        if (format === 'avif') {
          // eslint-disable-next-line no-await-in-loop
          blob = await csm.avif.encode(source, settings.quality);
        } else {
          // eslint-disable-next-line no-await-in-loop
          blob = await canvasEncode(source, MIME[format], quality);
        }
      } catch (e) {
        blob = null;
      }
    }
    if (!blob) {
      result.reason = 'encode-failed';
      result.metadataKept = !!plan.damaged;
      return done();
    }
    let output = new Uint8Array(await blob.arrayBuffer());
    if (
      !settings.stripMetadata &&
      info.format === 'jpeg' &&
      format === 'jpeg'
    ) {
      output = csm.copyJpegMetadata(bytes, output);
    }
    if (
      settings.maxBytes > 0 &&
      output.length > settings.maxBytes &&
      file.size <= settings.maxBytes &&
      ['jpeg', 'png', 'webp', 'gif'].includes(info.format)
    ) {
      // Re-encoding made the file larger than the field accepts, as it can
      // for a heavily compressed photo, and the field accepts the original.
      // The server keeps such a photo at its size and orientation, with its
      // metadata removed without decoding, and so does this.
      const cleaned =
        settings.stripMetadata &&
        info.found.length > 0 &&
        info.headerComplete &&
        stripInPlace();
      if (!cleaned) {
        result.reason = 'too-large-output';
        result.metadataKept = !!plan.damaged;
      }
      return done();
    }

    result.file = new File(
      [output],
      format === info.format ? file.name : rename(file.name, format),
      {
        type: MIME[format],
        lastModified: file.lastModified,
      },
    );
    result.changed = true;
    result.actions = plan.reasons.filter((reason) => reason !== 'strip');
    if (format !== info.format && !result.actions.includes('convert')) {
      result.actions.push('convert');
    }
    if (
      !result.actions.includes('resize') &&
      (canvas.width < decoded.width || canvas.height < decoded.height)
    ) {
      result.actions.push('resize');
    }
    if (settings.stripMetadata && (info.found.length || plan.damaged)) {
      result.actions.push('strip');
      if (located) {
        result.actions.push('location');
      }
    }
    result.upright = { width: decoded.width, height: decoded.height };
    result.after = {
      format,
      width: canvas.width,
      height: canvas.height,
      size: output.length,
    };
    return done();
  };

  /**
   * How long one file may take before its original is uploaded instead.
   *
   * Every decoder and encoder has a deadline of its own; this one covers the
   * whole file, so a stalled step can never leave the field busy and keep
   * the form from being saved. Kept on the shared object so tests can
   * shorten it.
   */
  if (typeof csm.processTimeout !== 'number') {
    csm.processTimeout = 120000;
  }

  /**
   * Processes one file within the overall deadline.
   *
   * @param {File} file
   *   The file.
   * @param {object} settings
   *   The element settings.
   *
   * @return {Promise<object>}
   *   The result of csm.processFile(), or a pass-through when it took too
   *   long.
   */
  csm.processWithDeadline = (file, settings) => {
    let timer;
    const deadline = new Promise((resolve) => {
      timer = setTimeout(
        () => resolve({ file, changed: false, reason: 'timeout' }),
        csm.processTimeout,
      );
    });
    return Promise.race([csm.processFile(file, settings), deadline]).finally(
      () => clearTimeout(timer),
    );
  };

  /**
   * Formats a byte count for people.
   *
   * @param {number} bytes
   *   The size.
   *
   * @return {string}
   *   For example "3.1 MB".
   */
  function formatSize(bytes) {
    const lang = document.documentElement.lang || undefined;
    const number = (value) =>
      value.toLocaleString(lang, { maximumFractionDigits: 1 });
    if (bytes >= 1048576) {
      return Drupal.t('@size MB', { '@size': number(bytes / 1048576) });
    }
    return Drupal.t('@size KB', { '@size': number(Math.max(1, bytes / 1024)) });
  }

  /**
   * The display name of a format.
   *
   * @param {string} format
   *   The format.
   *
   * @return {string}
   *   For example "JPEG".
   */
  function formatName(format) {
    return (
      {
        jpeg: 'JPEG',
        png: 'PNG',
        webp: 'WebP',
        avif: 'AVIF',
        heif: 'HEIC',
        gif: 'GIF',
        bmp: 'BMP',
      }[format] || format
    );
  }

  /**
   * Describes what happened to one file, in one sentence.
   *
   * @param {object} result
   *   From csm.processFile().
   *
   * @return {string|null}
   *   The sentence, or null when there is nothing worth saying.
   */
  csm.describe = (result) => {
    const name = result.file.name;
    if (!result.changed) {
      if (result.reason === 'too-large') {
        return Drupal.t(
          '@name is too large to prepare in this browser, so it will be uploaded as it is and handled by the server.',
          { '@name': name },
        );
      }
      if (result.metadataKept) {
        return Drupal.t(
          '@name is damaged, so its location and camera data could not be removed in this browser. It will be uploaded as it is, and the server will try again.',
          { '@name': name },
        );
      }
      if (
        ['encode-failed', 'error', 'timeout', 'too-large-output'].includes(
          result.reason,
        )
      ) {
        return Drupal.t(
          '@name could not be prepared in this browser, so it will be uploaded as it is and handled by the server.',
          { '@name': name },
        );
      }
      return null;
    }
    const { before, after, actions } = result;
    const parts = [];
    if (actions.includes('convert')) {
      parts.push(
        Drupal.t('converted from @from to @to', {
          '@from': formatName(before.format),
          '@to': formatName(after.format),
        }),
      );
    }
    if (actions.includes('resize')) {
      parts.push(
        Drupal.t('resized from @w1 × @h1 to @w2 × @h2 pixels', {
          '@w1': result.upright.width,
          '@h1': result.upright.height,
          '@w2': after.width,
          '@h2': after.height,
        }),
      );
    }
    if (actions.includes('rotate')) {
      parts.push(Drupal.t('turned upright'));
    }
    if (actions.includes('location')) {
      parts.push(Drupal.t('location data removed'));
    } else if (actions.includes('strip')) {
      parts.push(Drupal.t('camera data removed'));
    }
    return Drupal.t('@name: @changes (@before, now @after).', {
      '@name': name,
      '@changes': parts.join(Drupal.t(', ')),
      '@before': formatSize(before.size),
      '@after': formatSize(after.size),
    });
  };
})(Drupal);
