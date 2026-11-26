/**
 * @file
 * Client-side media: AVIF encoding with the browser's own AV1 encoder.
 *
 * No browser's canvas can write AVIF: asking for image/avif quietly returns a
 * PNG. But an AVIF file is one AV1 key frame in a HEIF container, and
 * WebCodecs exposes an AV1 encoder (Chrome, Edge and Firefox on desktop). So
 * the canvas is encoded as a single AV1 frame and wrapped here in the
 * container the AV1 Image File Format specification (AOM, v1.1) describes:
 * ftyp, then meta with hdlr, pitm, iloc, iinf and the av1C, ispe, pixi and
 * colr properties, then mdat. Nothing is downloaded and no codec is shipped.
 */

/* eslint-disable no-bitwise */

((Drupal) => {
  const csm = Drupal.clientSideMedia;
  const { concat } = csm.bytes;

  /**
   * How long one AV1 encode may take before it is given up on.
   */
  const ENCODE_TIMEOUT = 30000;

  /**
   * AV1 levels (seq_level_idx) with their maximum picture size and sides.
   */
  const LEVELS = [
    [0, 147456, 2048, 1152],
    [1, 278784, 2816, 1584],
    [4, 665856, 4352, 2448],
    [5, 1065024, 5504, 3096],
    [8, 2359296, 6144, 3456],
    [9, 2359296, 6144, 3456],
    [12, 8912896, 8192, 4352],
    [13, 8912896, 8192, 4352],
    [16, 35651584, 16384, 8704],
  ];

  /**
   * Reads bits most significant first.
   *
   * @param {Uint8Array} bytes
   *   The bytes.
   *
   * @return {{f: function(number): number, uvlc: function(): number}}
   *   Readers for fixed-width fields and uvlc() codes.
   */
  function bitReader(bytes) {
    let pos = 0;
    const f = (n) => {
      let value = 0;
      for (let i = 0; i < n; i++) {
        const byte = bytes[pos >> 3];
        if (byte === undefined) {
          throw new Error('Sequence header too short');
        }
        value = value * 2 + ((byte >> (7 - (pos & 7))) & 1);
        pos += 1;
      }
      return value;
    };
    const uvlc = () => {
      let zeros = 0;
      while (!f(1)) {
        zeros += 1;
        if (zeros >= 32) {
          return 2 ** 32 - 1;
        }
      }
      return f(zeros) + 2 ** zeros - 1;
    };
    return { f, uvlc };
  }

  /**
   * Parses an AV1 sequence header OBU payload (AV1 spec section 5.5).
   *
   * Only what the av1C, pixi and colr properties need is kept, but every
   * field before color_config has to be read to reach it.
   *
   * @param {Uint8Array} payload
   *   The OBU payload.
   *
   * @return {object}
   *   profile, level, tier, bitDepth, highBitdepth, twelveBit, mono,
   *   subsamplingX, subsamplingY, chromaSamplePosition, primaries, transfer,
   *   matrix and fullRange.
   */
  function parseSequenceHeader(payload) {
    const { f, uvlc } = bitReader(payload);
    const s = { tier: 0 };
    s.profile = f(3);
    f(1);
    const reduced = f(1);
    if (reduced) {
      s.level = f(5);
    } else {
      let decoderModel = 0;
      let bufferDelayLength = 0;
      if (f(1)) {
        f(32);
        f(32);
        if (f(1)) {
          uvlc();
        }
        decoderModel = f(1);
        if (decoderModel) {
          bufferDelayLength = f(5) + 1;
          f(32);
          f(5);
          f(5);
        }
      }
      const initialDisplayDelay = f(1);
      const points = f(5) + 1;
      for (let i = 0; i < points; i++) {
        f(12);
        const level = f(5);
        const tier = level > 7 ? f(1) : 0;
        if (i === 0) {
          s.level = level;
          s.tier = tier;
        }
        if (decoderModel && f(1)) {
          f(bufferDelayLength);
          f(bufferDelayLength);
          f(1);
        }
        if (initialDisplayDelay && f(1)) {
          f(4);
        }
      }
    }
    const widthBits = f(4) + 1;
    const heightBits = f(4) + 1;
    s.maxWidth = f(widthBits) + 1;
    s.maxHeight = f(heightBits) + 1;
    if (!reduced && f(1)) {
      f(4);
      f(3);
    }
    f(3);
    if (!reduced) {
      f(4);
      const orderHint = f(1);
      if (orderHint) {
        f(2);
      }
      let forceScreenContent = 2;
      if (!f(1)) {
        forceScreenContent = f(1);
      }
      if (forceScreenContent > 0 && !f(1)) {
        f(1);
      }
      if (orderHint) {
        f(3);
      }
    }
    f(3);
    s.highBitdepth = f(1);
    s.twelveBit = 0;
    s.bitDepth = s.highBitdepth ? 10 : 8;
    if (s.profile === 2 && s.highBitdepth) {
      s.twelveBit = f(1);
      s.bitDepth = s.twelveBit ? 12 : 10;
    }
    s.mono = s.profile === 1 ? 0 : f(1);
    s.primaries = 2;
    s.transfer = 2;
    s.matrix = 2;
    if (f(1)) {
      s.primaries = f(8);
      s.transfer = f(8);
      s.matrix = f(8);
    }
    s.subsamplingX = 1;
    s.subsamplingY = 1;
    s.chromaSamplePosition = 0;
    if (s.mono) {
      s.fullRange = f(1);
    } else if (s.primaries === 1 && s.transfer === 13 && s.matrix === 0) {
      s.fullRange = 1;
      s.subsamplingX = 0;
      s.subsamplingY = 0;
    } else {
      s.fullRange = f(1);
      if (s.profile === 1) {
        s.subsamplingX = 0;
        s.subsamplingY = 0;
      } else if (s.profile === 2) {
        if (s.bitDepth === 12) {
          s.subsamplingX = f(1);
          s.subsamplingY = s.subsamplingX ? f(1) : 0;
        } else {
          s.subsamplingY = 0;
        }
      }
      if (s.subsamplingX && s.subsamplingY) {
        s.chromaSamplePosition = f(2);
      }
    }
    return s;
  }

  /**
   * Splits an AV1 temporal unit into OBUs.
   *
   * @param {Uint8Array} data
   *   The encoded chunk, in low-overhead bitstream format.
   *
   * @return {Array<{type: number, whole: Uint8Array, payload: Uint8Array}>}
   *   The OBUs.
   */
  function splitObus(data) {
    const obus = [];
    let pos = 0;
    while (pos < data.length) {
      const start = pos;
      const header = data[pos];
      pos += 1;
      const type = (header >> 3) & 15;
      if ((header >> 2) & 1) {
        pos += 1;
      }
      let size = data.length - pos;
      if ((header >> 1) & 1) {
        size = 0;
        for (let i = 0; i < 8; i++) {
          const byte = data[pos];
          pos += 1;
          size += (byte & 0x7f) * 2 ** (i * 7);
          if (!(byte & 0x80)) {
            break;
          }
        }
      }
      if (pos + size > data.length) {
        throw new Error('OBU overruns the frame');
      }
      obus.push({
        type,
        whole: data.subarray(start, pos + size),
        payload: data.subarray(pos, pos + size),
      });
      pos += size;
    }
    return obus;
  }

  const u8 = (...values) => Uint8Array.from(values);
  const u16 = (v) => u8((v >> 8) & 255, v & 255);
  const u32 = (v) =>
    u8((v >>> 24) & 255, (v >>> 16) & 255, (v >>> 8) & 255, v & 255);
  const ascii = (text) => Uint8Array.from(text, (c) => c.charCodeAt(0));
  const box = (type, ...parts) => {
    const body = concat(parts);
    return concat([u32(body.length + 8), ascii(type), body]);
  };
  const fullBox = (type, version, flags, ...parts) =>
    box(
      type,
      u8(version, (flags >> 16) & 255, (flags >> 8) & 255, flags & 255),
      ...parts,
    );

  /**
   * Wraps one encoded AV1 key frame in an AVIF container.
   *
   * @param {Uint8Array} chunk
   *   The encoded frame.
   * @param {number} width
   *   The image width.
   * @param {number} height
   *   The image height.
   * @param {object|null} color
   *   What the pixels handed to the encoder actually are: primaries,
   *   transfer, matrix (ITU-T H.273 code points) and fullRange (0 or 1).
   *   NULL to take them from the encoder's sequence header, for a frame the
   *   browser converted itself.
   *
   * @return {Uint8Array}
   *   The AVIF file.
   */
  function mux(chunk, width, height, color = null) {
    // The item holds the frame's OBUs without temporal delimiters or padding.
    const obus = splitObus(chunk).filter(
      (obu) => obu.type !== 2 && obu.type !== 15,
    );
    const sequence = obus.find((obu) => obu.type === 1);
    if (!sequence) {
      throw new Error('The AV1 frame has no sequence header');
    }
    const s = parseSequenceHeader(sequence.payload);
    const item = concat(obus.map((obu) => obu.whole));

    const av1C = box(
      'av1C',
      u8(
        0x81,
        (s.profile << 5) | s.level,
        (s.tier << 7) |
          (s.highBitdepth << 6) |
          (s.twelveBit << 5) |
          (s.mono << 4) |
          (s.subsamplingX << 3) |
          (s.subsamplingY << 2) |
          s.chromaSamplePosition,
        0,
      ),
      sequence.whole,
    );
    const ispe = fullBox('ispe', 0, 0, u32(width), u32(height));
    const channels = s.mono ? 1 : 3;
    const pixi = fullBox(
      'pixi',
      0,
      0,
      u8(channels, ...new Array(channels).fill(s.bitDepth)),
    );
    // Unspecified color fields in the sequence header default to sRGB with
    // BT.601 coefficients, the AVIF defaults.
    const c = color || {
      primaries: s.primaries === 2 ? 1 : s.primaries,
      transfer: s.transfer === 2 ? 13 : s.transfer,
      matrix: s.matrix === 2 ? 6 : s.matrix,
      fullRange: s.fullRange,
    };
    const colr = box(
      'colr',
      ascii('nclx'),
      u16(c.primaries),
      u16(c.transfer),
      u16(c.matrix),
      u8(c.fullRange ? 0x80 : 0),
    );
    const ipco = box('ipco', ispe, pixi, av1C, colr);
    // Item 1: ispe, pixi, av1C (essential), colr.
    const ipma = fullBox('ipma', 0, 0, u32(1), u16(1), u8(4, 1, 2, 0x83, 4));
    const ftyp = box(
      'ftyp',
      ascii('avif'),
      u32(0),
      ascii('avif'),
      ascii('mif1'),
      ascii('miaf'),
    );
    const meta = (offset) =>
      fullBox(
        'meta',
        0,
        0,
        fullBox(
          'hdlr',
          0,
          0,
          u32(0),
          ascii('pict'),
          u32(0),
          u32(0),
          u32(0),
          u8(0),
        ),
        fullBox('pitm', 0, 0, u16(1)),
        fullBox(
          'iloc',
          0,
          0,
          u8(0x44, 0),
          u16(1),
          u16(1),
          u16(0),
          u16(1),
          u32(offset),
          u32(item.length),
        ),
        fullBox(
          'iinf',
          0,
          0,
          u16(1),
          fullBox('infe', 2, 0, u16(1), u16(0), ascii('av01'), u8(0)),
        ),
        box('iprp', ipco, ipma),
      );
    const metaLength = meta(0).length;
    const offset = ftyp.length + metaLength + 8;
    return concat([ftyp, meta(offset), box('mdat', item)]);
  }

  /**
   * The codec string for an AV1 encoder of this size.
   *
   * @param {number} width
   *   The width.
   * @param {number} height
   *   The height.
   *
   * @return {string|null}
   *   For example 'av01.0.08M.08', or null when no level fits.
   */
  function codecFor(width, height) {
    const long = Math.max(width, height);
    const short = Math.min(width, height);
    const level = LEVELS.find(
      ([, area, maxH, maxV]) =>
        width * height <= area && long <= maxH && short <= maxV,
    );
    return level ? `av01.0.${String(level[0]).padStart(2, '0')}M.08` : null;
  }

  /**
   * Whether this browser can write AVIF through WebCodecs.
   *
   * @return {Promise<boolean>}
   *   TRUE when an AV1 encoder with per-frame quantizer control is offered.
   */
  async function isSupported() {
    if (!window.isSecureContext || !window.VideoEncoder || !window.VideoFrame) {
      return false;
    }
    try {
      const result = await window.VideoEncoder.isConfigSupported({
        codec: 'av01.0.04M.08',
        width: 640,
        height: 480,
        bitrateMode: 'quantizer',
      });
      return result.supported === true;
    } catch (e) {
      return false;
    }
  }

  /**
   * The AV1 quantizer (0 best to 63 worst) for a quality from 1 to 100.
   *
   * libavif maps quality linearly ((100 - quality) * 63 / 100, so 82 is
   * quantizer 11). With WebCodecs' encoder that gives files three to ten
   * times the size of a JPEG of the same quality setting for about 0.5 dB
   * more PSNR. Measured on 2560 x 1920 photographs, fidelity flattens from
   * about quantizer 32, so this curve puts the shared default of 82 there:
   * 90 is 25, 75 is 36, 60 is 44, and 100 is lossless-grade 0.
   *
   * @param {number} quality
   *   From 1 to 100.
   *
   * @return {number}
   *   The quantizer.
   */
  function quantizerFor(quality) {
    const q = Math.min(100, Math.max(1, quality));
    return Math.round(63 * (1 - q / 100) ** 0.4);
  }

  /**
   * Converts a canvas to a BT.709 full-range I420 video frame.
   *
   * Handing the canvas to VideoFrame directly lets the browser do this
   * conversion, and Chrome's loses blue-difference chroma detail: measured on
   * a 2560 x 1920 photograph, Cb fidelity was 36 dB at every quantizer, where
   * a JPEG of the same picture keeps 44 dB. Averaging each 2 x 2 block here
   * keeps 45 dB, for about 90 ms per 5 megapixels.
   *
   * @param {OffscreenCanvas|HTMLCanvasElement} canvas
   *   The opaque image.
   *
   * @return {VideoFrame}
   *   The frame; the caller closes it.
   */
  function toI420(canvas) {
    const { width, height } = canvas;
    const rgba = canvas.getContext('2d').getImageData(0, 0, width, height).data;
    // I420 planes must have even dimensions; the extra row and column
    // repeat the edge and fall outside the visible rectangle.
    const cw = (width + 1) >> 1;
    const ch = (height + 1) >> 1;
    const codedWidth = cw * 2;
    const codedHeight = ch * 2;
    const data = new Uint8Array(codedWidth * codedHeight + 2 * cw * ch);
    const uAt = codedWidth * codedHeight;
    const vAt = uAt + cw * ch;
    for (let y = 0; y < codedHeight; y++) {
      const sy = Math.min(y, height - 1);
      for (let x = 0; x < codedWidth; x++) {
        const i = (sy * width + Math.min(x, width - 1)) * 4;
        data[y * codedWidth + x] = Math.round(
          0.2126 * rgba[i] + 0.7152 * rgba[i + 1] + 0.0722 * rgba[i + 2],
        );
      }
    }
    for (let y = 0; y < ch; y++) {
      for (let x = 0; x < cw; x++) {
        let r = 0;
        let g = 0;
        let b = 0;
        let n = 0;
        for (let dy = 0; dy < 2; dy++) {
          for (let dx = 0; dx < 2; dx++) {
            const px = x * 2 + dx;
            const py = y * 2 + dy;
            if (px < width && py < height) {
              const i = (py * width + px) * 4;
              r += rgba[i];
              g += rgba[i + 1];
              b += rgba[i + 2];
              n += 1;
            }
          }
        }
        r /= n;
        g /= n;
        b /= n;
        const luma = 0.2126 * r + 0.7152 * g + 0.0722 * b;
        data[uAt + y * cw + x] = Math.max(
          0,
          Math.min(255, Math.round((b - luma) / 1.8556 + 128)),
        );
        data[vAt + y * cw + x] = Math.max(
          0,
          Math.min(255, Math.round((r - luma) / 1.5748 + 128)),
        );
      }
    }
    return new window.VideoFrame(data, {
      format: 'I420',
      codedWidth,
      codedHeight,
      visibleRect: { x: 0, y: 0, width, height },
      displayWidth: width,
      displayHeight: height,
      timestamp: 0,
      colorSpace: {
        primaries: 'bt709',
        transfer: 'iec61966-2-1',
        matrix: 'bt709',
        fullRange: true,
      },
    });
  }

  /**
   * Encodes one frame as a single AV1 key frame.
   *
   * @param {VideoFrame} frame
   *   The frame.
   * @param {object} config
   *   The encoder configuration.
   * @param {number} quantizer
   *   The AV1 quantizer.
   *
   * @return {Promise<Uint8Array>}
   *   The encoded temporal unit.
   */
  async function encodeFrame(frame, config, quantizer) {
    const chunks = [];
    let failure = null;
    let timer;
    const encoder = new window.VideoEncoder({
      output: (chunk) => {
        const data = new Uint8Array(chunk.byteLength);
        chunk.copyTo(data);
        chunks.push(data);
      },
      error: (error) => {
        failure = error;
      },
    });
    try {
      encoder.configure(config);
      encoder.encode(frame, { keyFrame: true, av1: { quantizer } });
      // A hardware encoder can stall; give up rather than wait for ever.
      await Promise.race([
        encoder.flush(),
        new Promise((resolve, reject) => {
          timer = setTimeout(
            () => reject(new Error('The AV1 encoder timed out')),
            ENCODE_TIMEOUT,
          );
        }),
      ]);
    } finally {
      clearTimeout(timer);
      if (encoder.state !== 'closed') {
        encoder.close();
      }
    }
    if (failure || chunks.length !== 1) {
      throw failure || new Error('The AV1 encoder produced no frame');
    }
    return chunks[0];
  }

  /**
   * Encodes a canvas as an AVIF file.
   *
   * @param {OffscreenCanvas|HTMLCanvasElement} canvas
   *   The image, without transparency (the caller picks another format for
   *   images that have it).
   * @param {number} quality
   *   From 1 to 100; see quantizerFor().
   *
   * @return {Promise<Blob>}
   *   The AVIF file.
   */
  async function encode(canvas, quality) {
    const { width, height } = canvas;
    const codec = codecFor(width, height);
    if (!codec) {
      throw new Error('Too large for AV1');
    }
    const config = {
      codec,
      width,
      height,
      bitrateMode: 'quantizer',
      latencyMode: 'quality',
    };
    const support = await window.VideoEncoder.isConfigSupported(config);
    if (!support.supported) {
      throw new Error('AV1 encoding is not supported at this size');
    }
    const quantizer = quantizerFor(quality);
    let chunk;
    let frame = null;
    // The frame this module converts is BT.709, full range, sRGB transfer,
    // whatever the encoder then writes in its sequence header.
    let color = { primaries: 1, transfer: 13, matrix: 1, fullRange: 1 };
    try {
      frame = toI420(canvas);
      chunk = await encodeFrame(frame, config, quantizer);
    } catch (e) {
      color = null;
      // An encoder that refuses a hand-made frame still takes the canvas.
      if (frame) {
        frame.close();
      }
      frame = new window.VideoFrame(canvas, { timestamp: 0, alpha: 'discard' });
      chunk = await encodeFrame(frame, config, quantizer);
    } finally {
      if (frame) {
        frame.close();
      }
    }
    return new Blob([mux(chunk, width, height, color)], { type: 'image/avif' });
  }

  csm.avif = {
    parseSequenceHeader,
    splitObus,
    mux,
    codecFor,
    quantizerFor,
    isSupported,
    encode,
  };
})(Drupal);
