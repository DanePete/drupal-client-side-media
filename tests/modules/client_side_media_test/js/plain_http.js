/**
 * @file
 * Simulates a site opened over plain HTTP, before any other script runs.
 *
 * Whether a test site is a secure context depends on its host: browsers
 * count http://localhost as secure, and drupal.org's CI serves its test site
 * from there, while other HTTP hosts are not. This makes the page what plain
 * HTTP on a public host gives, whatever the host: not a secure context, and
 * without WebCodecs, which browsers offer only in secure contexts.
 */

Object.defineProperty(window, 'isSecureContext', {
  get: () => false,
  configurable: true,
});
[
  'AudioData',
  'AudioDecoder',
  'AudioEncoder',
  'EncodedAudioChunk',
  'EncodedVideoChunk',
  'ImageDecoder',
  'ImageTrack',
  'ImageTrackList',
  'VideoColorSpace',
  'VideoDecoder',
  'VideoEncoder',
  'VideoFrame',
].forEach((name) => {
  Object.defineProperty(window, name, {
    value: undefined,
    configurable: true,
    writable: true,
  });
});
