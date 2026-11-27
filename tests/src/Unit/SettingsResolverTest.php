<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Unit;

use Drupal\client_side_media\OutputFormat;
use Drupal\client_side_media\ProcessingSettings;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how limits combine and values are normalized.
 */
#[CoversClass(SettingsResolver::class)]
#[CoversClass(ProcessingSettings::class)]
#[CoversClass(OutputFormat::class)]
#[Group('client_side_media')]
final class SettingsResolverTest extends UnitTestCase {

  /**
   * Builds a resolver with stub services.
   */
  private function resolver(): SettingsResolver {
    $config = $this->getConfigFactoryStub([
      'client_side_media.settings' => [
        'image_fields' => TRUE,
        'defaults' => SettingsResolver::FALLBACK,
      ],
    ]);
    return new SettingsResolver($config, $this->createStub(ImageFactory::class), $this->createStub(ModuleHandlerInterface::class));
  }

  /**
   * The field's own limits always win, and its minimum is a floor.
   *
   * @param array<string, mixed> $values
   *   Module values.
   * @param string $field_max
   *   The field's max_resolution.
   * @param string $field_min
   *   The field's min_resolution.
   * @param string $expected
   *   The expected maximum dimensions.
   */
  #[DataProvider('providerLimits')]
  public function testLimits(array $values, string $field_max, string $field_min, string $expected): void {
    $settings = $this->resolver()->build($values, [], $field_max, $field_min);
    $this->assertSame($expected, $settings->maxDimensions());
  }

  /**
   * Limit cases.
   *
   * @return array<string, array{array<string, mixed>, string, string, string}>
   *   Cases.
   */
  public static function providerLimits(): array {
    return [
      'module only' => [['max_width' => 2560, 'max_height' => 2560], '', '', '2560x2560'],
      'field smaller' => [['max_width' => 2560, 'max_height' => 2560], '1200x800', '', '1200x800'],
      'field larger' => [['max_width' => 2560, 'max_height' => 2560], '4000x4000', '', '2560x2560'],
      'field width only' => [['max_width' => 2560, 'max_height' => 2560], '1000x', '', '1000x2560'],
      'module unlimited' => [['max_width' => 0, 'max_height' => 0], '', '', ''],
      'module unlimited, field limited' => [['max_width' => 0, 'max_height' => 0], 'x900', '', 'x900'],
      'module height only' => [['max_width' => 0, 'max_height' => 1080], '', '', 'x1080'],
      'minimum above the cap' => [['max_width' => 2560, 'max_height' => 2560], '', '3000x2000', '3000x2560'],
      'malformed field value' => [['max_width' => 2560, 'max_height' => 2560], 'big', 'small', '2560x2560'],
    ];
  }

  /**
   * The maximum is described for people without a dangling 'x'.
   */
  public function testMaximumLabel(): void {
    $resolver = $this->resolver();
    $label = static fn(int $w, int $h): string => $resolver->build(['max_width' => $w, 'max_height' => $h])->maximumLabel()->getUntranslatedString();
    $this->assertSame('up to @width × @height pixels', $label(2560, 2560));
    $this->assertSame('up to @width pixels wide', $label(1000, 0));
    $this->assertSame('up to @height pixels tall', $label(0, 1080));
    $this->assertSame('any size', $label(0, 0));
  }

  /**
   * Values are coerced into range and unknown formats fall back.
   */
  public function testNormalize(): void {
    $values = $this->resolver()->normalize([
      'max_width' => -5,
      'max_height' => 999999,
      'format' => 'bmp',
      'quality' => 0,
      'strip_metadata' => 0,
      'convert_heic' => '1',
    ]);
    $this->assertSame([
      'max_width' => 0,
      'max_height' => 65535,
      'format' => 'original',
      'quality' => 1,
      'strip_metadata' => FALSE,
      'convert_heic' => TRUE,
    ], $values);
    $this->assertSame(100, $this->resolver()->normalize(['quality' => 250])['quality']);
    $this->assertSame(SettingsResolver::FALLBACK, $this->resolver()->normalize([]));
  }

  /**
   * The browser receives typed settings and lowercase, unique extensions.
   */
  public function testClientSettings(): void {
    $settings = $this->resolver()->build(['format' => 'webp', 'quality' => 70], ['JPG', 'jpeg', 'jpg', 'WEBP'], '2000x1500', '200x100');
    $this->assertSame([
      'maxWidth' => 2000,
      'maxHeight' => 1500,
      'minWidth' => 200,
      'minHeight' => 100,
      'format' => 'webp',
      'quality' => 70,
      'stripMetadata' => TRUE,
      'convertHeic' => TRUE,
      'extensions' => ['jpg', 'jpeg', 'webp'],
    ], $settings->toClientSettings());
    $this->assertSame(OutputFormat::Webp, $settings->format);
  }

  /**
   * Dimension strings parse like core's image field settings.
   */
  public function testParseDimensions(): void {
    $this->assertSame([1920, 1080], SettingsResolver::parseDimensions('1920x1080'));
    $this->assertSame([1920, 0], SettingsResolver::parseDimensions('1920x'));
    $this->assertSame([0, 1080], SettingsResolver::parseDimensions('x1080'));
    $this->assertSame([0, 0], SettingsResolver::parseDimensions(''));
    $this->assertSame([0, 0], SettingsResolver::parseDimensions('1920'));
    $this->assertSame([10, 20], SettingsResolver::parseDimensions(' 10 X 20 '));
  }

  /**
   * Every format has extensions and a label.
   */
  public function testOutputFormat(): void {
    $this->assertSame([], OutputFormat::Original->extensions());
    $this->assertSame(['jpg', 'jpeg'], OutputFormat::Jpeg->extensions());
    $this->assertCount(4, OutputFormat::options());
  }

}
