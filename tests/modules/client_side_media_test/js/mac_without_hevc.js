/**
 * @file
 * Simulates Chrome on a Mac with no HEVC decoder, before any other script.
 *
 * The page is a secure context on macOS and has WebCodecs, whose decoders
 * turn HEVC and HEIC down, as Chrome's do on a Mac with no HEVC decoder.
 * The browser running the test is never asked, so what it can decode does
 * not matter. Every question the page asks is kept, in order, in
 * window.clientSideMediaTestDecoderQueries.
 */

(() => {
  const queries = [];
  window.clientSideMediaTestDecoderQueries = queries;
  const replace = (target, name, descriptor) => {
    Object.defineProperty(target, name, { configurable: true, ...descriptor });
  };
  replace(window, 'isSecureContext', { get: () => true });
  replace(navigator, 'platform', { get: () => 'MacIntel' });
  replace(navigator, 'userAgentData', {
    get: () => ({ platform: 'macOS', mobile: false, brands: [] }),
  });
  replace(window, 'ImageDecoder', {
    writable: true,
    value: {
      isTypeSupported: async (type) => {
        queries.push(`ImageDecoder ${type}`);
        return false;
      },
    },
  });
  replace(window, 'VideoDecoder', {
    writable: true,
    value: {
      isConfigSupported: async (config) => {
        queries.push(`VideoDecoder ${config.codec}`);
        return { supported: false, config };
      },
    },
  });
  replace(window, 'EncodedVideoChunk', { writable: true, value: {} });
})();
