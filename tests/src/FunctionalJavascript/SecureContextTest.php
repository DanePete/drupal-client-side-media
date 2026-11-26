<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\FunctionalJavascript;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the WebCodecs paths: AVIF output and HEIC decoding.
 *
 * Browsers only expose WebCodecs on secure origins. Test sites are served
 * over plain HTTP, so this class asks Chromium to treat the test site as
 * secure, which is what an HTTPS production site gets anyway.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class SecureContextTest extends ClientSideMediaTestBase {

  /**
   * {@inheritdoc}
   */
  protected function getMinkDriverArgs() {
    $args = json_decode((string) parent::getMinkDriverArgs(), TRUE);
    $parts = parse_url($this->baseUrl);
    $origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (is_array($args)) {
      foreach ($args as &$arg) {
        if (is_array($arg) && isset($arg['goog:chromeOptions'])) {
          $arg['goog:chromeOptions']['args'][] = '--unsafely-treat-insecure-origin-as-secure=' . $origin;
        }
      }
      return json_encode($args);
    }
    return parent::getMinkDriverArgs();
  }

  /**
   * A field set to AVIF gets an AVIF the server can read, in the right colors.
   *
   * Where the browser or the server cannot do AVIF, it gets WebP instead.
   */
  public function testAvifOutput(): void {
    $field = $this->articleField('field_image');
    $field->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_CUSTOM);
    $field->setThirdPartySetting('client_side_media', 'settings', [
      'format' => 'avif',
      'max_width' => 1200,
      'max_height' => 1200,
    ] + SettingsResolver::FALLBACK);
    $field->save();

    $this->drupalGet('node/add/article');
    $this->assertTrue($this->getSession()->evaluateScript('window.isSecureContext'), 'The test site is a secure context.');
    $browser_avif = $this->runInPage('csm.capabilities().then((caps) => caps.formats.avif)');
    $server_avif = in_array('avif', $this->container->get('image.factory')->getSupportedExtensions(), TRUE);

    $original = TestImages::phoneJpeg(2400, 1600);
    $this->choose('files[field_image_0]', [$this->fixture($original, 'photo.jpg')]);
    $upload = $this->waitForReceived()[0];

    if (!$browser_avif || !$server_avif) {
      $this->assertSame('webp', $upload['format'], 'Without AVIF support, the next format is used.');
      return;
    }
    $this->assertSame(['avif', 'photo.avif', 1200, 800], $this->facts($upload, ['format', 'name', 'width', 'height']));
    $this->assertSame([], $upload['found']);
    $this->assertStringContainsString('converted from JPEG to AVIF', $this->statusLines()[0]);

    // The server decodes it, and the quadrants are where they should be.
    $stored = $this->describeFile($this->newestFile());
    $this->assertSame('avif', $stored['format']);
    $quadrants = [
      [100, 100, [220, 30, 30]],
      [1100, 100, [30, 160, 40]],
      [100, 700, [30, 60, 200]],
      [1100, 700, [240, 200, 30]],
    ];
    foreach ($quadrants as [$x, $y, $expected]) {
      $actual = array_slice($this->pixel($stored['bytes'], $x, $y), 0, 3);
      foreach ($expected as $i => $value) {
        $this->assertEqualsWithDelta($value, $actual[$i], 12, sprintf('Pixel (%d, %d) is %s.', $x, $y, implode(',', $actual)));
      }
    }
  }

  /**
   * Regenerates the byte and fidelity figures the reports give.
   *
   * Three synthetic 4032 x 3024 samples (TestImages::sample()) with the suite's
   * phone metadata are processed with the defaults into JPEG, WebP and, where
   * this browser can write it, AVIF. Fidelity is PSNR over RGB against the
   * same resize before encoding, so it measures what encoding costs. The
   * figures are written to client_side_media-measurements.json in the
   * system temporary directory; times depend on the machine's load, bytes and
   * PSNR do not.
   */
  public function testMeasurements(): void {
    $this->drupalGet('node/add/article');
    $samples = [];
    foreach (['detailed', 'smooth', 'noise'] as $kind) {
      $samples[$kind] = base64_encode(TestImages::withSegments(TestImages::sample($kind), [
        TestImages::exifSegment(TestImages::exif(1, TRUE, TRUE)),
        TestImages::xmpSegment(TRUE),
      ]));
    }
    $within = TestImages::phoneJpeg(2000, 1500);
    $samples['within'] = base64_encode($within);
    $encoded = json_encode($samples, JSON_THROW_ON_ERROR);
    $result = $this->runInPage(<<<JS
      (async () => {
        const samples = $encoded;
        const caps = await csm.capabilities();
        const base = { maxWidth: 2560, maxHeight: 2560, minWidth: 0, minHeight: 0, quality: 82, stripMetadata: true, convertHeic: true, extensions: [] };
        // The reference is made as the module makes its canvas: decoded at
        // the output width, then drawn at the output size (Chrome can round
        // the decoded height up by a pixel).
        const pixels = async (blob, width, height) => {
          const bitmap = await createImageBitmap(blob, width ? { resizeWidth: width, resizeQuality: 'high', imageOrientation: 'from-image' } : { imageOrientation: 'from-image' });
          const canvas = csm.makeCanvas(width || bitmap.width, height || bitmap.height);
          const ctx = canvas.getContext('2d');
          ctx.imageSmoothingQuality = 'high';
          ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
          bitmap.close();
          return ctx.getImageData(0, 0, canvas.width, canvas.height).data;
        };
        const psnr = (a, b) => {
          if (a.length !== b.length || !a.length) {
            return 'sizes differ: ' + a.length + ' and ' + b.length;
          }
          let sum = 0;
          let n = 0;
          for (let i = 0; i < a.length; i += 4) {
            for (let c = 0; c < 3; c++) {
              const d = a[i + c] - b[i + c];
              sum += d * d;
              n += 1;
            }
          }
          // Identical pixels have no finite PSNR; 99 dB stands for that.
          return sum === 0 ? 99 : Math.round(100 * 10 * Math.log10((255 * 255) / (sum / n))) / 100;
        };
        const out = { avif: caps.formats.avif, rows: [] };
        for (const kind of ['detailed', 'smooth', 'noise']) {
          const input = new File([bytes(samples[kind])], kind + '.jpg', { type: 'image/jpeg' });
          const formats = ['original', 'webp'].concat(caps.formats.avif ? ['avif'] : []);
          for (const format of formats) {
            const started = performance.now();
            const r = await csm.processFile(input, Object.assign({}, base, { format }));
            const ms = Math.round(performance.now() - started);
            const reference = await pixels(input, r.after.width, r.after.height);
            const output = await pixels(r.file, 0);
            out.rows.push({ sample: kind, format: r.after.format, width: r.after.width, height: r.after.height, before: input.size, after: r.after.size, psnr: psnr(reference, output), ms });
          }
        }
        const within = new File([bytes(samples.within)], 'within.jpg', { type: 'image/jpeg' });
        const started = performance.now();
        const r = await csm.processFile(within, Object.assign({}, base, { format: 'original' }));
        out.lossless = { before: within.size, after: r.after.size, ms: Math.round(performance.now() - started), sha1: Array.from(new Uint8Array(await crypto.subtle.digest('SHA-1', await r.file.arrayBuffer()))).map((x) => x.toString(16).padStart(2, '0')).join('') };
        return out;
      })()
      JS, 180000);

    $this->recordFigures('measurements', $result);
    foreach ($result['rows'] as $row) {
      $label = $row['sample'] . ' ' . $row['format'];
      $this->assertSame([2560, 1920], [$row['width'], $row['height']], $label);
      $this->assertLessThan($row['before'], $row['after'], $label);
      $this->assertIsNumeric($row['psnr'], $label . ': ' . json_encode($row));
      $this->assertGreaterThan(30, $row['psnr'], $label);
    }
    $this->assertCount($result['avif'] ? 9 : 6, $result['rows']);
    $this->assertSame(sha1((string) (new MetadataStripper())->strip($within)), $result['lossless']['sha1']);
    $this->assertLessThan($result['lossless']['before'], $result['lossless']['after']);
  }

  /**
   * With WebCodecs but no HEVC decoder (Linux), the editor is told plainly.
   */
  public function testHeicWithoutDecoder(): void {
    $this->drupalGet('node/add/article');
    $hevc = $this->runInPage("window.VideoDecoder.isConfigSupported({ codec: 'hvc1.1.6.L93.B0' }).then((r) => r.supported)");
    if ($hevc) {
      $this->markTestSkipped('This browser has an HEVC decoder, so the synthetic HEIC (whose tiles are placeholders) would reach the decoder.');
    }
    $this->choose('files[field_image_0]', [$this->fixture(TestImages::heicGrid(), 'IMG_0002.HEIC')]);
    $this->assertJsCondition('document.querySelector(".client-side-media-status__alert p") !== null', 30000);
    $text = $this->assertSession()->elementExists('css', '.client-side-media-status__alert')->getText();
    $this->assertStringContainsString('IMG_0002.HEIC could not be converted.', $text);
    $this->assertStringNotContainsString('HTTPS', $text);
    $this->assertSame([], $this->received());
  }

  /**
   * The settings page reports what this browser can do.
   */
  public function testCapabilityReport(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer client side media']));
    $this->drupalGet('admin/config/media/client-side-media');
    $this->assertSession()->waitForElement('css', '.client-side-media-capabilities__list');
    $report = $this->assertSession()->elementExists('css', '[data-client-side-media-capabilities]');
    $this->assertSame('status', $report->getAttribute('role'));
    $text = $report->getText();
    $this->assertStringContainsString('Resize, turn upright and remove metadata Yes', $text);
    $this->assertStringContainsString('Write WebP Yes', $text);
    $this->assertMatchesRegularExpression('/Write AVIF (Yes|No: needs HTTPS)/', $text);
  }

}
