<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\FunctionalJavascript;

use Drupal\client_side_media\Metadata\MetadataReport;
use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\SettingsResolver;
use Drupal\field\Entity\FieldConfig;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests processing in a real browser, as CI runs it.
 *
 * This covers everything that needs only canvas and bytes: resizing,
 * rotation, lossless cleaning, WebP, transparency, pass-through, the HEIC
 * messages, and the server fallback. None of it depends on whether the test
 * site is a secure context, which its host decides (http://localhost is, as
 * on drupal.org's CI; other HTTP hosts are not); the HEIC messages that do
 * set up the browser they describe (simulateBrowser()). SecureContextTest
 * covers AVIF and the HEVC path in a real secure context.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class ProcessingTest extends ClientSideMediaTestBase {

  /**
   * Milliseconds after which a reader counts as hung, never as merely slow.
   *
   * The inputs here were built because they hung the tab: 13 to 47 seconds
   * each before their fixes, or still running after minutes. Fixed, they
   * take 0.1 to 52 ms on a developer's machine and 253 ms at worst on a
   * loaded drupal.org CI runner (a cold first call). A limit in milliseconds
   * failed there under load; this one is in seconds, so only a hang can
   * reach it. What bounds the work is asserted directly where the reader
   * exposes it: which of its own limits refused each input, and how many
   * bytes it built.
   */
  private const HANG_MS = 5000;

  /**
   * A large sideways phone photo is fixed in the browser before upload.
   */
  public function testProcessedPhoto(): void {
    $original = TestImages::phoneJpeg(3000, 2000, 6);
    $this->drupalGet('node/add/article');
    $this->choose('files[field_image_0]', [$this->fixture($original, 'sideways.jpg')]);

    $received = $this->waitForReceived();
    $this->assertCount(1, $received);
    $upload = $received[0];
    // The browser did the work: the server received an upright, resized,
    // clean JPEG, much smaller than the original.
    $this->assertSame('jpeg', $upload['format']);
    $this->assertSame([1707, 2560], [$upload['width'], $upload['height']]);
    $this->assertSame([], $upload['found']);
    $this->assertLessThan(strlen($original) / 2, $upload['size']);
    $this->assertSame('sideways.jpg', $upload['name']);

    $lines = $this->statusLines();
    $this->assertStringContainsString('sideways.jpg: resized from 2000 × 3000 to 1707 × 2560 pixels, turned upright, location data removed', $lines[0]);
    // The same sentence reaches screen readers through core's live region.
    $this->assertStringContainsString('sideways.jpg: resized from 2000 × 3000', $this->getSession()->getPage()->find('css', '#drupal-live-announce')?->getText() ?? '');
    $this->assertSession()->elementNotExists('css', '[aria-busy="true"]');

    // Upright: the stored bottom-left quadrant (blue) is now at the top left.
    $stored = $this->describeFile($this->newestFile());
    [$r, , $b] = $this->pixel($stored['bytes'], 40, 40);
    $this->assertGreaterThan($r + 80, $b);
  }

  /**
   * Metadata alone is removed from the container, without re-encoding.
   *
   * The result is byte-identical to the server's own stripper, which proves
   * the two implementations follow the same rules.
   */
  public function testLosslessCleaning(): void {
    $original = TestImages::phoneJpeg(800, 600, 1);
    $this->drupalGet('node/add/article');
    // The file name is shown as it is, neither escaped twice nor as markup.
    $this->choose('files[field_image_0]', [$this->fixture($original, "Tom & Jerry's <b>.jpg")]);
    $upload = $this->waitForReceived()[0];
    $this->assertSame(sha1((string) (new MetadataStripper())->strip($original)), $upload['sha1']);
    $this->assertSame([800, 600], [$upload['width'], $upload['height']]);
    $this->assertStringContainsString("Tom & Jerry's <b>.jpg: location data removed", $this->statusLines()[0]);
    $this->assertSession()->elementNotExists('css', '.client-side-media-status b');
  }

  /**
   * PNG and WebP are cleaned the same way.
   */
  public function testLosslessPngAndWebp(): void {
    // Tagged sideways: the cleaned files keep the tag, as a minimal block.
    $png = TestImages::phonePng(200, 100, FALSE, 6);
    $webp = TestImages::phoneWebp(200, 100, 6);
    $this->drupalGet('node/add/article');
    $this->choose('files[field_gallery_0][]', [$this->fixture($png, 'shot.png'), $this->fixture($webp, 'shot.webp')]);
    $received = $this->waitForReceived(2);
    $stripper = new MetadataStripper();
    $this->assertSame(sha1((string) $stripper->strip($png, 6)), $received[0]['sha1']);
    $this->assertSame(sha1((string) $stripper->strip($webp, 6)), $received[1]['sha1']);
    $this->assertCount(2, $this->statusLines(2));
  }

  /**
   * Transparency survives a conversion to a format that has none.
   */
  public function testTransparencyIsKept(): void {
    $this->setFieldSettings('field_gallery', ['format' => 'jpeg', 'max_width' => 1000, 'max_height' => 1000]);
    $this->drupalGet('node/add/article');
    $this->choose('files[field_gallery_0][]', [
      $this->fixture(TestImages::png(2000, 1000, TRUE), 'logo.png'),
      $this->fixture(TestImages::png(2000, 1000, FALSE), 'flat.png'),
    ]);
    $received = $this->waitForReceived(2);
    // The transparent one stays PNG at the new size; the opaque one is JPEG.
    $this->assertSame(['png', 1000, 500], $this->facts($received[0], ['format', 'width', 'height']));
    $this->assertSame(['jpeg', 1000, 500, 'flat.jpg'], $this->facts($received[1], ['format', 'width', 'height', 'name']));
  }

  /**
   * The browser never sends a file larger than the field accepts.
   *
   * Turned upright at the quality setting, a small, heavily compressed photo
   * comes out several times larger. The field accepts the original, so the
   * browser keeps the original's size and orientation, removing the
   * metadata without re-encoding: exactly what the server does with it.
   */
  public function testStaysWithinFileSizeLimit(): void {
    $original = TestImages::noisySidewaysJpeg();
    $limit = strlen($original) + 100;
    $field = $this->articleField('field_image');
    assert($field instanceof FieldConfig);
    $field->setSetting('max_filesize', (string) $limit)->save();
    $this->drupalGet('node/add/article');
    $this->choose('files[field_image_0]', [$this->fixture($original, 'grainy.jpg')]);
    $upload = $this->waitForReceived()[0];
    $this->assertLessThanOrEqual($limit, $upload['size']);
    $this->assertSame(sha1((string) (new MetadataStripper())->strip($original, 6)), $upload['sha1'], 'The same bytes the server would store.');
    $this->assertStringContainsString('grainy.jpg: location data removed', $this->statusLines()[0]);
    $this->assertSession()->pageTextNotContains('exceeding the maximum file size');
    $stored = $this->describeFile($this->newestFile());
    $this->assertSame([[], 6], [$stored['found'], $stored['orientation']]);
  }

  /**
   * A field set to WebP gets WebP.
   */
  public function testWebpOutput(): void {
    $this->setFieldSettings('field_gallery', ['format' => 'webp', 'quality' => 75]);
    $this->drupalGet('node/add/article');
    $this->choose('files[field_gallery_0][]', [$this->fixture(TestImages::jpeg(1600, 1200), 'photo.jpg')]);
    $upload = $this->waitForReceived()[0];
    $this->assertSame(['webp', 'photo.webp', 1600, 1200], $this->facts($upload, ['format', 'name', 'width', 'height']));
    $this->assertStringContainsString('converted from JPEG to WebP', $this->statusLines()[0]);
  }

  /**
   * Animated images, other files and unchanged images pass through.
   */
  public function testPassThrough(): void {
    $this->setFieldSettings('field_attachment', ['max_width' => 100, 'max_height' => 100]);
    $gif = TestImages::animatedGif(3000, 200);
    $pdf = "%PDF-1.7\n% made-up test document\n";
    // GD writes a comment into every JPEG; without it there is nothing to do.
    $plain = (string) (new MetadataStripper())->strip(TestImages::jpeg(640, 480, 80));
    $this->drupalGet('node/add/article');
    $this->choose('files[field_gallery_0][]', [$this->fixture($gif, 'moving.gif'), $this->fixture($plain, 'plain.jpg')]);
    $received = $this->waitForReceived(2);
    $this->assertSame(sha1($gif), $received[0]['sha1']);
    $this->assertSame(sha1($plain), $received[1]['sha1']);

    // Core disables other upload fields while one uploads; wait for this one.
    $this->assertJsCondition('document.querySelector(\'input[name="files[field_attachment_0]"]\') && !document.querySelector(\'input[name="files[field_attachment_0]"]\').disabled', 30000);
    $this->choose('files[field_attachment_0]', [$this->fixture($pdf, 'notes.pdf')]);
    $received = $this->waitForReceived(3);
    $this->assertSame(sha1($pdf), $received[2]['sha1']);
    $this->assertSession()->elementNotExists('css', '.client-side-media-status__alert.messages');
  }

  /**
   * Over HTTP a HEIC photo cannot be converted, and the editor is told why.
   *
   * The page is made what plain HTTP gives before any script runs, because
   * the test site's own host decides otherwise: drupal.org's CI serves it
   * from http://localhost, which browsers count as secure.
   */
  public function testHeicOverHttp(): void {
    $this->simulateBrowser('plain_http');
    $this->drupalGet('node/add/article');
    $this->assertSame(
      ['secure' => FALSE, 'VideoDecoder' => 'undefined', 'ImageDecoder' => 'undefined'],
      // A string keeps the order of the keys; the driver sorts an object's.
      json_decode((string) $this->getSession()->evaluateScript('JSON.stringify({ secure: window.isSecureContext, VideoDecoder: typeof window.VideoDecoder, ImageDecoder: typeof window.ImageDecoder })'), TRUE),
      sprintf('The page at %s is what plain HTTP gives.', $this->getSession()->evaluateScript('location.origin')),
    );
    $this->choose('files[field_image_0]', [$this->fixture(TestImages::heicGrid(), 'IMG_0001.HEIC')]);
    $this->assertJsCondition('document.querySelector(".client-side-media-status__alert p") !== null', 30000);
    $alert = $this->assertSession()->elementExists('css', '.client-side-media-status__alert');
    $this->assertSame('alert', $alert->getAttribute('role'));
    $this->assertStringContainsString('IMG_0001.HEIC could not be converted. HEIC photos can only be converted when the site is opened over HTTPS.', $alert->getText());
    $this->assertSame('', $this->getSession()->evaluateScript('document.querySelector(\'input[name="files[field_image_0]"]\').value'));
    $this->assertSame([], $this->received());
  }

  /**
   * A secure page with no HEIC decoder at all points to another browser.
   *
   * What Chrome without an HEVC decoder on a Mac shows. The page is made one
   * before any script runs: secure, on macOS, with WebCodecs decoders that
   * turn HEVC and HEIC down, whatever the test's own browser can decode.
   * There is no server fallback for HEIC, so the photo is refused, not
   * uploaded.
   */
  public function testHeicWithNoDecoder(): void {
    $this->simulateBrowser('mac_without_hevc');
    $this->drupalGet('node/add/article');
    $this->assertSame(
      ['secure' => TRUE, 'platform' => 'MacIntel', 'userAgentData' => 'macOS', 'VideoDecoder' => 'object'],
      json_decode((string) $this->getSession()->evaluateScript('JSON.stringify({ secure: window.isSecureContext, platform: navigator.platform, userAgentData: navigator.userAgentData.platform, VideoDecoder: typeof window.VideoDecoder })'), TRUE),
      'The page is a secure one on macOS, with the simulated decoders.',
    );
    $this->choose('files[field_image_0]', [$this->fixture(TestImages::heicGrid(), 'IMG_0003.HEIC')]);
    $this->assertJsCondition('document.querySelector(".client-side-media-status__alert p") !== null', 30000);
    $text = $this->assertSession()->elementExists('css', '.client-side-media-status__alert')->getText();
    $this->assertStringContainsString('IMG_0003.HEIC could not be converted. This browser could not read the HEIC photo. Try another browser, such as Safari, or upload a JPEG instead.', $text);
    // The photo reached the HEVC path: the image decoder declined the file
    // (its type is the browser's guess from the name), then the grid's codec
    // was asked for and turned down.
    $queries = $this->getSession()->evaluateScript('window.clientSideMediaTestDecoderQueries');
    $this->assertIsArray($queries);
    $this->assertCount(2, $queries, (string) json_encode($queries));
    $this->assertStringStartsWith('ImageDecoder image/', $queries[0]);
    $this->assertSame('VideoDecoder hvc1.1.6.L93.B0', $queries[1]);
    $this->assertSame([], $this->received());
  }

  /**
   * A browser without support uploads the original; the server does the work.
   */
  public function testFallbackWithoutSupport(): void {
    $this->container->get('state')->set('client_side_media_test.no_support', TRUE);
    $original = TestImages::phoneJpeg(3000, 2000, 6);
    $this->drupalGet('node/add/article');
    $this->assertSame('undefined', $this->getSession()->evaluateScript('typeof window.createImageBitmap'));
    $this->choose('files[field_image_0]', [$this->fixture($original, 'sideways.jpg')]);

    $upload = $this->waitForReceived()[0];
    $this->assertSame(sha1($original), $upload['sha1'], 'The server received the original.');
    $this->assertSession()->elementNotExists('css', '.client-side-media-status__results li');

    $stored = $this->describeFile($this->newestFile());
    $this->assertSame([1707, 2560], [$stored['width'], $stored['height']]);
    $this->assertNotContains(MetadataReport::LOCATION, $stored['found']);
    [$r, , $b] = $this->pixel($stored['bytes'], 40, 40);
    $this->assertGreaterThan($r + 80, $b);
  }

  /**
   * The form cannot be submitted while images are being prepared.
   */
  public function testSubmitWhilePreparing(): void {
    $this->drupalGet('node/add/article');
    $this->getSession()->getPage()->fillField('title[0][value]', 'Acme');
    $this->getSession()->executeScript('document.querySelector(\'input[name="files[field_image_0]"]\').setAttribute("data-client-side-media-busy", "")');
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertJsCondition('document.querySelector(".client-side-media-status__alert p") !== null', 10000);
    $this->assertSession()->pageTextContains('Images are still being prepared.');
    $this->assertSession()->addressEquals('node/add/article');
  }

  /**
   * The decision table, the container readers and the AVIF writer.
   *
   * Run in the browser's own JavaScript engine.
   */
  public function testInBrowserLogic(): void {
    $this->drupalGet('node/add/article');
    $plans = $this->runInPage(<<<'JS'
      (() => {
        const caps = { supported: true, orientation: true, pngOrientation: true, formats: { jpeg: true, png: true, webp: true, avif: false } };
        const base = { maxWidth: 2560, maxHeight: 2560, minWidth: 0, minHeight: 0, format: 'original', quality: 82, stripMetadata: true, convertHeic: true, extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp'] };
        const info = (o) => Object.assign({ format: 'jpeg', width: 1000, height: 800, orientation: 1, found: [], wellFormed: true, headerComplete: true, mayHaveAlpha: false, animated: false }, o);
        const s = (o) => Object.assign({}, base, o);
        const cases = {
          'plain jpeg': [info({}), base],
          'jpeg with gps': [info({ found: ['exif', 'location'] }), base],
          'large jpeg': [info({ width: 4000, height: 3000 }), base],
          'sideways jpeg': [info({ orientation: 6 }), base],
          'sideways jpeg, metadata kept': [info({ orientation: 6 }), s({ stripMetadata: false })],
          'heic': [info({ format: 'heif', width: 4032, height: 3024 }), base],
          'heic, conversion off': [info({ format: 'heif' }), s({ convertHeic: false })],
          'to webp': [info({}), s({ format: 'webp' })],
          'to avif without an encoder': [info({}), s({ format: 'avif' })],
          'webp not allowed': [info({}), s({ format: 'webp', extensions: ['jpg'] })],
          'animated gif': [info({ format: 'gif', animated: true, width: 5000, height: 5000 }), base],
          'animated png with text': [info({ format: 'png', animated: true, found: ['text'] }), base],
          'small gif': [info({ format: 'gif', width: 100, height: 100 }), base],
          'wide gif': [info({ format: 'gif', width: 3000, height: 100 }), base],
          'huge': [info({ width: 20000, height: 20000 }), base],
          'not an image': [info({ format: null }), base],
          'damaged': [info({ wellFormed: false }), base],
          'cut short, with gps': [info({ wellFormed: false, found: ['exif', 'location'] }), base],
          'header not walked': [info({ wellFormed: false, headerComplete: false, width: 0, height: 0 }), base],
          'header not walked, metadata kept': [info({ wellFormed: false, headerComplete: false }), s({ stripMetadata: false })],
          'header not walked, animated': [info({ format: 'png', animated: true, headerComplete: false }), base],
          'header not walked, nothing writable': [info({ format: 'webp', headerComplete: false }), base, { supported: true, formats: { jpeg: true, png: true, webp: false, avif: false } }],
          'heic left unparsed': [info({ format: 'heif', container: 'unparsed', width: 0, height: 0 }), s({ convertHeic: false })],
          'avif left unparsed': [info({ format: 'avif', container: 'unparsed', width: 0, height: 0 }), base],
          'huge heic': [info({ format: 'heif', width: 9000, height: 8000 }), base],
          'large sideways png': [info({ format: 'png', orientation: 6, width: 4000, height: 3000 }), base],
          'large sideways png, decoder ignores its tag': [info({ format: 'png', orientation: 6, width: 4000, height: 3000 }), base, { supported: true, pngOrientation: false, formats: { jpeg: true, png: true, webp: true, avif: false } }],
          'large sideways webp': [info({ format: 'webp', orientation: 6, width: 4000, height: 3000 }), base],
          'sideways png with text, fits': [info({ format: 'png', orientation: 6, found: ['text'] }), base],
          'minimum wins': [info({ width: 4000, height: 3000 }), s({ minWidth: 3000 })],
          'height only': [info({ width: 4000, height: 3000 }), s({ maxWidth: 0, maxHeight: 1000 })],
          'bmp': [info({ format: 'bmp', width: 100, height: 100 }), base],
          'bmp, png not allowed': [info({ format: 'bmp', width: 100, height: 100 }), s({ extensions: ['jpg'] })],
          'avif with exif, no encoder': [info({ format: 'avif', found: ['exif'] }), s({ extensions: ['avif', 'jpg'] })],
          'large avif, no encoder': [info({ format: 'avif', width: 4000, height: 3000 }), s({ extensions: ['avif', 'jpg'] })],
          'webp source in safari': [info({ format: 'webp', width: 4000, height: 3000 }), base, { supported: true, formats: { jpeg: true, png: true, webp: false, avif: false } }],
          'sideways jpeg, decoder ignores orientation': [info({ orientation: 6 }), base, { supported: true, orientation: false, formats: { jpeg: true, png: true, webp: true, avif: false } }],
        };
        const out = {};
        Object.keys(cases).forEach((name) => {
          const p = csm.plan(cases[name][0], cases[name][1], cases[name][2] || caps);
          out[name] = p.action === 'encode' ? `encode:${p.reasons.join(',')}:${p.formats[0]}:${p.width}x${p.height}` : `${p.action}:${p.reason}`;
        });
        out['alpha keeps png'] = csm.candidates('png', s({ format: 'jpeg' }), caps, true).join(',');
        const unparsed = (format) => ({ format, container: 'unparsed' });
        out['parse heic'] = [csm.needsContainer(unparsed('heif'), base, caps), csm.needsContainer(unparsed('heif'), s({ convertHeic: false }), caps)].join(',');
        out['parse avif'] = [csm.needsContainer(unparsed('avif'), base, caps), csm.needsContainer(unparsed('avif'), s({ format: 'webp' }), caps)].join(',');
        out['alpha from heic'] = csm.candidates('heif', base, caps, true).join(',');
        return out;
      })()
      JS);
    $this->assertSame([
      'plain jpeg' => 'pass:nothing-to-do',
      'jpeg with gps' => 'strip:metadata',
      'large jpeg' => 'encode:resize:jpeg:2560x1920',
      'sideways jpeg' => 'encode:rotate:jpeg:800x1000',
      'sideways jpeg, metadata kept' => 'pass:nothing-to-do',
      'heic' => 'encode:convert,resize:jpeg:2560x1920',
      'heic, conversion off' => 'pass:heic-off',
      'to webp' => 'encode:convert:webp:1000x800',
      'to avif without an encoder' => 'encode:convert:webp:1000x800',
      'webp not allowed' => 'pass:nothing-to-do',
      'animated gif' => 'pass:animated',
      'animated png with text' => 'strip:animated',
      'small gif' => 'pass:nothing-to-do',
      'wide gif' => 'encode:resize,convert:png:2560x85',
      'huge' => 'pass:too-large',
      'not an image' => 'pass:not-image',
      'damaged' => 'pass:unreadable',
      'cut short, with gps' => 'strip:damaged',
      'header not walked' => 'encode:strip:jpeg:0x0',
      'header not walked, metadata kept' => 'pass:unreadable',
      'header not walked, animated' => 'pass:damaged',
      'header not walked, nothing writable' => 'pass:damaged',
      'heic left unparsed' => 'pass:heic-off',
      'avif left unparsed' => 'pass:no-format',
      'huge heic' => 'pass:too-large',
      'large sideways png' => 'encode:resize,rotate:png:1920x2560',
      'large sideways png, decoder ignores its tag' => 'pass:no-orientation',
      'large sideways webp' => 'pass:no-orientation',
      'sideways png with text, fits' => 'strip:metadata',
      'minimum wins' => 'encode:resize:jpeg:3000x2250',
      'height only' => 'encode:resize:jpeg:1333x1000',
      'bmp' => 'encode:convert:png:100x100',
      'bmp, png not allowed' => 'pass:no-format',
      'avif with exif, no encoder' => 'pass:nothing-to-do',
      'large avif, no encoder' => 'pass:no-format',
      'webp source in safari' => 'pass:no-format',
      'sideways jpeg, decoder ignores orientation' => 'pass:no-orientation',
      'alpha keeps png' => 'png,webp',
      'parse heic' => 'true,false',
      'parse avif' => 'false,true',
      'alpha from heic' => 'webp,png,jpeg',
    ], $plans);

    // The HEIF reader understands an iPhone-style grid.
    $heic = base64_encode(TestImages::heicGrid());
    $parsed = $this->runInPage(<<<JS
      (() => {
        const info = csm.heif.readInfo(bytes('$heic'), 'heif');
        const plan = csm.heif.hevcPlan(info.parsed);
        return {
          width: info.width,
          height: info.height,
          codec: info.codec,
          hevc: plan.codec,
          output: [plan.outputWidth, plan.outputHeight],
          tile: [plan.tileWidth, plan.tileHeight],
          positions: plan.tiles.map((t) => [t.x, t.y, t.data.length]),
          transforms: plan.transforms,
          sniff: csm.sniff(bytes('$heic')),
        };
      })()
      JS);
    $this->assertSame([
      'width' => 100,
      'height' => 120,
      'codec' => 'grid',
      'hevc' => 'hvc1.1.6.L93.B0',
      'output' => [120, 100],
      'tile' => [64, 64],
      'positions' => [[0, 0, 12], [64, 0, 12], [0, 64, 12], [64, 64, 12]],
      'transforms' => [['type' => 'rotate', 'angle' => 90]],
      'sniff' => 'heif',
    ], $parsed);

    // An extent of length 0 runs to the end of the file, as HEIF allows.
    $open = base64_encode(TestImages::heicGrid(TRUE));
    $openEnded = $this->runInPage(<<<JS
      (() => {
        const info = csm.heif.readInfo(bytes('$open'), 'heif');
        return csm.heif.hevcPlan(info.parsed).tiles.map((t) => t.data.length);
      })()
      JS);
    $this->assertSame([12, 12, 12, 12], $openEnded);

    // The color space handed to the HEVC decoder, from the colr property:
    // nclx as given; with only an ICC profile, MIAF's defaults and the
    // profile's primaries, told apart by the red colorant.
    $colors = $this->runInPage(<<<'JS'
      (() => {
        const icc = (redX) => {
          const b = new Uint8Array(164);
          const view = new DataView(b.buffer);
          view.setUint32(128, 1);
          b.set([0x72, 0x58, 0x59, 0x5a], 132);
          view.setUint32(136, 144);
          view.setUint32(140, 20);
          b.set([0x58, 0x59, 0x5a, 0x20], 144);
          view.setInt32(152, Math.round(redX * 65536));
          return b;
        };
        const name = (c) => [c.primaries, c.transfer, c.matrix, c.fullRange].join('/');
        return [
          name(csm.heif.colorSpace({ nclx: { primaries: 1, transfer: 13, matrix: 1, fullRange: true } })),
          name(csm.heif.colorSpace({ nclx: { primaries: 9, transfer: 16, matrix: 9, fullRange: false } })),
          name(csm.heif.colorSpace({ icc: icc(0.515) })),
          name(csm.heif.colorSpace({ icc: icc(0.436) })),
          name(csm.heif.colorSpace({ icc: icc(0.673) })),
          name(csm.heif.colorSpace({})),
        ];
      })()
      JS);
    $this->assertSame([
      'bt709/iec61966-2-1/bt709/true',
      'bt2020/pq/bt2020-ncl/false',
      'smpte432/iec61966-2-1/smpte170m/true',
      'bt709/iec61966-2-1/smpte170m/true',
      'bt2020/iec61966-2-1/smpte170m/true',
      'bt709/iec61966-2-1/smpte170m/true',
    ], $colors);

    // Codec strings for other HEVC profiles, against ISO/IEC 14496-15 annex E.
    $codecs = $this->runInPage(<<<'JS'
      (() => {
        const record = (b1, compat, constraints, level) => {
          const c = new Uint8Array(23);
          c[0] = 1;
          c[1] = b1;
          c.set([(compat >>> 24) & 255, (compat >>> 16) & 255, (compat >>> 8) & 255, compat & 255], 2);
          c.set(constraints, 6);
          c[12] = level;
          return c;
        };
        return [
          csm.heif.hevcCodecString(record(0x01, 0x60000000, [0x90, 0, 0, 0, 0, 0], 120)),
          csm.heif.hevcCodecString(record(0x22, 0x20000000, [0xB0, 0, 0, 0, 0, 0], 153)),
          csm.heif.hevcCodecString(record(0x01, 0x60000000, [0, 0, 0, 0, 0, 0], 90)),
        ];
      })()
      JS);
    $this->assertSame(['hvc1.1.6.L120.90', 'hvc1.2.4.H153.B0', 'hvc1.1.6.L90'], $codecs);

    // This browser turns JPEGs upright, which the rotation relies on.
    $this->assertTrue($this->runInPage('csm.capabilities().then((caps) => caps.orientation)'));

    // The AVIF writer wraps a real AV1 frame (colored patches, 333x201,
    // encoded once by Chrome) into a file the server's libavif can read.
    $av1 = base64_encode((string) file_get_contents(__DIR__ . '/../../fixtures/patches-333x201.av1'));
    $avif = $this->runInPage(<<<JS
      (() => {
        const file = csm.avif.mux(bytes('$av1'), 333, 201);
        const seq = csm.avif.parseSequenceHeader(csm.avif.splitObus(bytes('$av1')).find((o) => o.type === 1).payload);
        return { file: base64(file), seq: [seq.profile, seq.bitDepth, seq.maxWidth, seq.maxHeight, seq.subsamplingX, seq.subsamplingY, seq.fullRange, seq.primaries, seq.transfer, seq.matrix] };
      })()
      JS);
    $this->assertSame([0, 8, 333, 201, 1, 1, 1, 1, 13, 1], $avif['seq']);
    $file = base64_decode($avif['file']);
    $this->assertSame('avif', MetadataStripper::detectFormat($file));
    if (function_exists('imageavif')) {
      $image = imagecreatefromstring($file);
      $this->assertInstanceOf(\GdImage::class, $image);
      $this->assertSame([333, 201], [imagesx($image), imagesy($image)]);
      // The first patch is pure red.
      [$r, $g, $b] = $this->pixel($file, 40, 50);
      $this->assertGreaterThan(230, $r);
      $this->assertLessThan(20, $g + $b);
    }
  }

  /**
   * Hostile HEIF and AVIF containers are stopped by the reader's own limits.
   *
   * The shapes that stalled or crashed the tab before (32 KB of zero-size
   * item records; 160,000 reference boxes; and the reviews' later ones),
   * then a seeded fuzz of the iPhone-style grid: random truncations and
   * random byte flips. Each input must come back from the reader without
   * throwing. Each shape must be refused by the limit meant for it, named by
   * the reader's error, with the bytes it built inside its byte budget, and
   * nothing may come near HANG_MS.
   */
  public function testHostileContainers(): void {
    $this->drupalGet('node/add/article');
    $iloc = base64_encode(TestImages::hostileHeif('iloc', 4000));
    $iref = base64_encode(TestImages::hostileHeif('iref', 160000));
    // The re-review's shapes: overlapping extents, inside every count limit.
    $exif = base64_encode(TestImages::hostileHeif('exif', 700));
    $tiles = base64_encode(TestImages::hostileHeif('grid', 8));
    $tiles64 = base64_encode(TestImages::hostileHeif('grid', 64));
    // Re-check 2's shapes: property associations that made every reader of
    // an item's properties pay again (46.7 s and 18.3 s before).
    $auxc = base64_encode(TestImages::hostileHeif('auxc', 100));
    $auxl = base64_encode(TestImages::hostileHeif('auxl', 1));
    $fanout = base64_encode(TestImages::hostileHeif('fanout', 700));
    $distinct = base64_encode(TestImages::hostileHeif('distinct', 125));
    $manytiles = base64_encode(TestImages::hostileHeif('manytiles', 0));
    // Re-check 3: two rotations on one item, each a full-size canvas.
    $transforms = base64_encode(TestImages::hostileHeif('transforms', 0));
    $grid = base64_encode(TestImages::heicGrid());
    $result = $this->runInPage(<<<JS
      (() => {
        const read = (b, format) => {
          const started = performance.now();
          let threw = null;
          let info = null;
          try {
            info = csm.readInfo(b);
            if (info.container === 'unparsed') {
              info = csm.heif.readInfo(b, format);
            }
          } catch (e) {
            threw = String(e);
          }
          const ms = performance.now() - started;
          // Planning the HEVC decode, the other path that builds item data.
          // It may refuse; it must do so quickly and without holding memory.
          const heap = () => (performance.memory ? performance.memory.usedJSHeapSize : 0);
          const heapBefore = heap();
          const planStarted = performance.now();
          let planned = null;
          if (info && info.parsed) {
            try {
              planned = csm.heif.hevcPlan(info.parsed).tiles.length + ' tiles';
            } catch (e) {
              planned = 'refused: ' + e.message;
            }
          }
          return {
            ms,
            planMs: performance.now() - planStarted,
            heapMb: Math.round((heap() - heapBefore) / 1048576),
            planned,
            threw,
            wellFormed: info ? info.wellFormed : null,
            // Why the reader gave up on the file, in its own words.
            refused: info && info.error ? String(info.error.message) : null,
            // Item bytes built by reading and planning, for the byte budget.
            copied: info && info.parsed ? info.parsed.copied : null,
            size: b.length,
          };
        };
        const out = { shapes: {}, fuzz: { runs: 0, maxMs: 0, threw: [], parsed: 0 } };
        [
          ['iloc', bytes('$iloc')],
          ['iref', bytes('$iref')],
          ['exif', bytes('$exif')],
          ['grid 8 x 8', bytes('$tiles')],
          ['grid 64 x 64', bytes('$tiles64')],
          ['auxC named 25,500 times', bytes('$auxc')],
          ['auxC read through auxl', bytes('$auxl')],
          ['tile item with 178,500 associations', bytes('$fanout')],
          ['tile item with 125 properties', bytes('$distinct')],
          ['4,032 distinct tiles', bytes('$manytiles')],
          ['two rotations on one item', bytes('$transforms')],
        ].forEach(([name, b]) => {
          ['heif', 'avif'].forEach((format) => {
            out.shapes[name + ' ' + format] = read(b, format);
          });
        });
        // A small seeded generator, so a failure can be replayed.
        let seed = 20261126;
        const random = () => {
          seed = (seed + 0x6d2b79f5) | 0;
          let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
          t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
          return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
        const grid = bytes('$grid');
        for (let run = 0; run < 600; run++) {
          let m;
          if (run % 2 === 0) {
            m = grid.slice(0, Math.floor(random() * grid.length));
          } else {
            m = grid.slice();
            const flips = 1 + Math.floor(random() * 8);
            for (let f = 0; f < flips; f++) {
              m[Math.floor(random() * m.length)] = Math.floor(random() * 256);
            }
          }
          const r = read(m, run % 4 < 2 ? 'heif' : 'avif');
          out.fuzz.runs += 1;
          out.fuzz.maxMs = Math.max(out.fuzz.maxMs, r.ms + r.planMs);
          if (r.threw) {
            out.fuzz.threw.push(run + ': ' + r.threw);
          }
          if (r.wellFormed) {
            out.fuzz.parsed += 1;
          }
        }
        out.limits = csm.heif.LIMITS;
        return out;
      })()
      JS);
    // How each shape is stopped, in the reader's own words: refused while
    // the container is read, read and then refused when the decode is
    // planned, or (one harmless shape) read and planned. Each refusal names
    // the limit built for that shape; "too complex" is the work budget.
    $outcomes = [
      'iloc' => 'unreadable: Item extents are malformed',
      'iref' => 'unreadable: Too many boxes',
      'exif' => 'plan refused: Item has no data',
      'grid 8 x 8' => 'plan refused: Item data is larger than its source',
      'grid 64 x 64' => 'plan refused: Item data is larger than its source',
      'auxC named 25,500 times' => 'unreadable: Duplicate property association',
      'auxC read through auxl' => 'planned: 1 tiles',
      'tile item with 178,500 associations' => 'unreadable: Duplicate property association',
      'tile item with 125 properties' => 'unreadable: Too many properties on one item',
      '4,032 distinct tiles' => 'plan refused: The HEIF structure is too complex to read',
      'two rotations on one item' => 'unreadable: Repeated transform property',
    ];
    foreach ($result['shapes'] as $name => $shape) {
      $figures = "$name: " . json_encode($shape);
      $this->assertNull($shape['threw'], $figures);
      $outcome = match (TRUE) {
        !$shape['wellFormed'] => 'unreadable: ' . $shape['refused'],
        str_starts_with((string) $shape['planned'], 'refused: ') => 'plan refused: ' . substr((string) $shape['planned'], 9),
        default => 'planned: ' . $shape['planned'],
      };
      $this->assertSame($outcomes[preg_replace('/ (heif|avif)$/', '', $name)], $outcome, $figures);
      if ($shape['wellFormed']) {
        // However its items point at the same bytes, a file is never built
        // into more than LIMITS.copies times its own size.
        $this->assertLessThanOrEqual($result['limits']['copies'] * $shape['size'], $shape['copied'], $figures);
      }
      $this->assertLessThan(100, $shape['heapMb'], $figures);
      $this->assertLessThan(self::HANG_MS, $shape['ms'] + $shape['planMs'], $figures);
    }
    $this->assertSame(600, $result['fuzz']['runs']);
    $this->assertSame([], $result['fuzz']['threw']);
    $this->assertLessThan(self::HANG_MS, $result['fuzz']['maxMs'], (string) json_encode($result['fuzz']));
    // Some mutations still parse: the fuzz reaches past the first check.
    $this->assertGreaterThan(0, $result['fuzz']['parsed']);

    // Through the real widget: the editor's tab stays responsive, the field
    // is released, and the original goes on for the server to refuse.
    $this->getSession()->executeScript(<<<'JS'
      window.__csmProcessed = [];
      document.addEventListener('client-side-media:processed', (event) => {
        window.__csmProcessed.push(event.detail.results.map((r) => ({ ms: r.ms, reason: r.reason || '' })));
      });
      JS);
    $this->choose('files[field_image_0]', [$this->fixture(TestImages::hostileHeif('iref', 160000), 'IMG_2041.HEIC')]);
    $this->assertJsCondition('window.__csmProcessed.length === 1', 30000);
    $processed = $this->getSession()->evaluateScript('window.__csmProcessed[0]');
    // Unreadable, not 'timeout': the reader refused it, long before the
    // overall deadline would have let the original go.
    $this->assertSame('unreadable', $processed[0]['reason'], (string) json_encode($processed));
    $this->assertLessThan(self::HANG_MS, $processed[0]['ms'], (string) json_encode($processed));
    $this->assertSession()->elementNotExists('css', '[data-client-side-media-busy]');

    // On a field that accepts HEIC as it is, the crafted grid goes up as a
    // plain upload once the browser has found it cannot convert it.
    $field = FieldConfig::load('node.article.field_attachment');
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field->setSetting('file_extensions', 'heic pdf');
    $field->save();
    $this->setFieldSettings('field_attachment', []);
    $hostile = TestImages::hostileHeif('grid', 8);
    $this->drupalGet('node/add/article');
    $this->choose('files[field_attachment_0]', [$this->fixture($hostile, 'IMG_2042.HEIC')]);
    $this->assertSame(sha1($hostile), $this->waitForReceived()[0]['sha1']);
    $this->assertSession()->elementNotExists('css', '[data-client-side-media-busy]');

    $this->recordFigures('hostile', $result + ['widget' => $processed[0]]);
  }

  /**
   * XMP built to make a backtracking pattern stall is read in linear time.
   *
   * Re-check 3's blocker: 256 KB of word characters in a PNG's XMP took
   * 44 s in csm.readInfo(), and a JPEG with five 64 KB XMP segments 13 s in
   * each of readInfo() and stripLossless(). Every run from
   * TestImages::adversarialRuns(), in a JPEG, a PNG and a WebP, must now be
   * read and cleaned with nothing near HANG_MS (they take about 2 ms), and
   * the browser must agree with the server on whether it holds a location.
   * The pattern work has no counter to assert, so the seconds-long ceiling
   * is what catches a stall here. A packet over the 1 MB scan limit
   * is not read at all: it counts as a location. Then every packet in
   * TestImages::xmpLocationForms(), which the server's unit test checks the
   * same way, must be decided as it expects.
   */
  public function testAdversarialXmp(): void {
    $this->drupalGet('node/add/article');
    $server = new MetadataStripper();
    // Warm the reader on an ordinary file first: what is measured is the
    // pattern work, not the engine compiling the module's code.
    $warm = base64_encode(TestImages::phonePng(64, 64));
    $this->runInPage("(() => { csm.readInfo(bytes('$warm')); return true; })()");
    $inputs = [];
    foreach (TestImages::adversarialRuns() as $name => $run) {
      foreach (TestImages::withXmp($run) as $format => $file) {
        $inputs["$name $format"] = $file;
      }
    }
    $inputs['five 64 KB XMP segments jpeg'] = TestImages::withXmp(substr(str_repeat('aZ_9', 82000), 0, 5 * 65000))['jpeg'];
    $inputs['packet over the scan limit png'] = TestImages::withXmp(str_repeat('a', MetadataStripper::XMP_SCAN_LIMIT + 1))['png'];
    $figures = [];
    foreach ($inputs as $name => $file) {
      $b64 = base64_encode($file);
      $figures[$name] = $this->runInPage(<<<JS
        (() => {
          const b = bytes('$b64');
          let started = performance.now();
          const info = csm.readInfo(b);
          const readMs = performance.now() - started;
          started = performance.now();
          const clean = csm.stripLossless(b, 1);
          const stripMs = performance.now() - started;
          return {
            readMs,
            stripMs,
            located: info.found.includes(csm.Found.location),
            cleaned: !!clean && clean.length < b.length,
          };
        })()
        JS);
      $this->assertLessThan(self::HANG_MS, $figures[$name]['readMs'], "$name: read, " . json_encode($figures[$name]));
      $this->assertLessThan(self::HANG_MS, $figures[$name]['stripMs'], "$name: clean, " . json_encode($figures[$name]));
      $this->assertTrue($figures[$name]['cleaned'], "$name: the XMP is removed");
      $this->assertSame($server->inspect($file)->hasLocation(), $figures[$name]['located'], "$name: the browser and the server agree");
    }
    $this->assertTrue($figures['packet over the scan limit png']['located']);
    $this->assertTrue($figures['keyword run png']['located'], 'A name too long to be real counts as a location.');
    $this->assertFalse($figures['word characters png']['located']);
    $this->recordFigures('adversarial', $figures);

    // The location forms the reviews found, and ordinary values that are not
    // locations: the browser decides each as the server does.
    $forms = [];
    foreach (TestImages::xmpLocationForms() as $label => [$xmp, $located]) {
      foreach (TestImages::withXmp($xmp) as $format => $file) {
        $forms["$label $format"] = [base64_encode($file), $located];
      }
    }
    $encoded = json_encode(array_map(static fn(array $form): string => $form[0], $forms));
    $seen = $this->runInPage(<<<JS
      (() => {
        const out = {};
        Object.entries($encoded).forEach(([name, b64]) => {
          out[name] = csm.readInfo(bytes(b64)).found.includes(csm.Found.location);
        });
        return out;
      })()
      JS);
    foreach ($forms as $name => [, $located]) {
      $this->assertSame($located, $seen[$name], $name);
    }
  }

  /**
   * Damaged files: the browser and the server agree byte for byte.
   *
   * Cut short after the header, a file is cleaned up to the damage and the
   * rest kept; a file whose header cannot be walked is refused by the
   * lossless cleaner in both, so it is re-encoded instead. Coordinates in
   * blocks neither reads (Photoshop resources, Content Credentials, XMP
   * outside its usual place) are found by both.
   */
  public function testDamagedFilesAgree(): void {
    $this->drupalGet('node/add/article');
    $jpeg = substr(TestImages::phoneJpeg(640, 480, 6), 0, -10);
    $png = TestImages::phonePng(16, 16, FALSE, 6);
    $webp = TestImages::phoneWebp(16, 16, 6);
    $idat = (int) strpos($png, 'IDAT') - 4;
    $vp8 = (int) strpos($webp, 'VP8 ');
    $cases = [
      'jpeg without its end' => substr($jpeg, 0, -2),
      'jpeg missing its last kilobyte' => substr($jpeg, 0, -1024),
      'jpeg truncated in a segment' => substr($jpeg, 0, 40),
      'jpeg with padding in the header' => substr($jpeg, 0, 20) . "\x00\x00" . substr($jpeg, 20),
      'png without IEND' => substr($png, 0, -12),
      'png with a bogus IDAT length' => substr($png, 0, $idat) . pack('N', 0x7FFFFFF0) . substr($png, $idat + 4),
      'png hiding text after a bogus length' => substr($png, 0, $idat) . pack('N', 0x7FFFFFF0) . substr($png, $idat + 4, -12) . TestImages::pngChunk('tEXt', "GPS\x00here") . substr($png, -12),
      'webp bitstream overrun hiding EXIF' => substr($webp, 0, $vp8 + 4) . pack('V', 0x7FFFFFF0) . substr($webp, $vp8 + 8),
      'png orientation' => $png,
      'webp orientation' => $webp,
      'png with chunks no one can check' => TestImages::pngWithChunks(TestImages::png(16, 16, TRUE), [
        TestImages::pngChunk('caBX', TestImages::contentCredentials()),
        TestImages::pngChunk('exIf', TestImages::exif(1, TRUE)),
        TestImages::pngChunk('prVt', 'Acme private notes'),
      ]),
      'png raw profile' => TestImages::rawProfilePng(16, 16),
      'webp with content credentials' => TestImages::webpWithChunks($webp, ['C2PA' => TestImages::contentCredentials()]),
      'jpeg with a jfif thumbnail' => TestImages::jfifThumbnailJpeg(16, 16),
      'jpeg with content credentials' => TestImages::withSegments(TestImages::jpeg(16, 16), [TestImages::segment(0xEB, "JP\x00\x00\x00\x00\x00\x01" . TestImages::contentCredentials())]),
    ] + TestImages::locationCarriers();
    $encoded = json_encode(array_map('base64_encode', $cases), JSON_THROW_ON_ERROR);
    $js = $this->runInPage(<<<JS
      (() => {
        const cases = $encoded;
        const out = {};
        Object.keys(cases).forEach((name) => {
          const b = bytes(cases[name]);
          const info = csm.readInfo(b);
          const clean = csm.stripLossless(b, info.orientation);
          out[name] = { complete: info.headerComplete, orientation: info.orientation, found: info.found.slice().sort(), clean: clean ? base64(clean) : null };
        });
        return out;
      })()
      JS);
    $stripper = new MetadataStripper();
    foreach ($cases as $name => $bytes) {
      $report = $stripper->inspect($bytes);
      $this->assertSame($report->headerComplete, $js[$name]['complete'], $name);
      $this->assertSame($report->orientation, $js[$name]['orientation'], $name);
      $found = $report->found;
      sort($found);
      $this->assertSame($found, $js[$name]['found'], $name);
      $php = $stripper->strip($bytes, $report->orientation);
      $this->assertSame($php === NULL ? NULL : base64_encode($php), $js[$name]['clean'], $name);
    }

    // The review's case, through the widget: a photo missing its end marker
    // is cleaned in the browser, exactly as the server would clean it.
    $cut = substr(TestImages::phoneJpeg(640, 480), 0, -12);
    $this->choose('files[field_image_0]', [$this->fixture($cut, 'cut.jpg')]);
    $upload = $this->waitForReceived()[0];
    $this->assertSame(sha1((string) $stripper->strip($cut)), $upload['sha1']);
    $this->assertStringContainsString('cut.jpg: location data removed', $this->statusLines()[0]);
  }

  /**
   * A JPEG whose header cannot be walked is re-encoded in the browser.
   */
  public function testHeaderNotWalkedIsReencoded(): void {
    $padded = TestImages::withSegments(TestImages::jpeg(64, 48), [
      TestImages::exifSegment(TestImages::exif(6, TRUE)),
      "\x00\x00",
      TestImages::xmpSegment(TRUE),
    ]);
    $this->drupalGet('node/add/article');
    $this->choose('files[field_image_0]', [$this->fixture($padded, 'padded.jpg')]);
    $upload = $this->waitForReceived()[0];
    $this->assertSame('jpeg', $upload['format']);
    $this->assertSame([], $upload['found']);
    // Turned upright from the EXIF read before the damage.
    $this->assertSame([48, 64], [$upload['width'], $upload['height']]);
    $this->assertStringContainsString('padded.jpg: location data removed', $this->statusLines()[0]);
  }

  /**
   * A file that takes too long goes up as it is, and the field is released.
   */
  public function testOverallDeadline(): void {
    $original = TestImages::phoneJpeg(800, 600);
    $this->drupalGet('node/add/article');
    // A step that never settles, as a stalled hardware codec would.
    $this->getSession()->executeScript('Drupal.clientSideMedia.processTimeout = 200; Drupal.clientSideMedia.processFile = () => new Promise(() => {});');
    $this->choose('files[field_image_0]', [$this->fixture($original, 'stalled.jpg')]);
    $upload = $this->waitForReceived()[0];
    $this->assertSame(sha1($original), $upload['sha1']);
    $this->assertStringContainsString('stalled.jpg could not be prepared in this browser', $this->statusLines()[0]);
    $this->assertSession()->elementNotExists('css', '[data-client-side-media-busy]');
    $this->assertSession()->elementNotExists('css', '[aria-busy="true"]');
  }

  /**
   * A multiple-value field keeps one status region, however many uploads.
   */
  public function testOneStatusRegionPerField(): void {
    $this->drupalGet('node/add/article');
    $this->choose('files[field_gallery_0][]', [$this->fixture(TestImages::phonePng(40, 30), 'one.png')]);
    $this->waitForReceived();
    $this->assertStringContainsString('one.png', $this->statusLines()[0]);
    $next = (string) $this->getSession()->evaluateScript('document.querySelector(\'input[type="file"][name^="files[field_gallery_"]\').name');
    $this->assertNotSame('files[field_gallery_0][]', $next);
    $this->choose($next, [$this->fixture(TestImages::phonePng(40, 30), 'two.png')]);
    $this->waitForReceived(2);
    $this->assertJsCondition('document.querySelector(".client-side-media-status__results li") && document.querySelector(".client-side-media-status__results li").textContent.includes("two.png")', 30000);
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', '.client-side-media-status'));
  }

  /**
   * Sets a field to custom settings, completed from the defaults.
   *
   * @param string $field_name
   *   The field.
   * @param array<string, mixed> $values
   *   Values to change.
   */
  private function setFieldSettings(string $field_name, array $values): void {
    $field = $this->articleField($field_name);
    $field->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_CUSTOM);
    $field->setThirdPartySetting('client_side_media', 'settings', $values + SettingsResolver::FALLBACK);
    $field->save();
  }

}
