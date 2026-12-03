<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Unit;

use Drupal\client_side_media\Element\ManagedFileIntegration;
use Drupal\client_side_media\OutputFormat;
use Drupal\client_side_media\ProcessingSettings;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how an element is prepared for processing.
 */
#[CoversClass(ManagedFileIntegration::class)]
#[Group('client_side_media')]
final class ManagedFileIntegrationTest extends UnitTestCase {

  /**
   * Settings with a cap.
   */
  private function settings(bool $strip = TRUE, int $max = 2560): ProcessingSettings {
    return new ProcessingSettings($max, $max, OutputFormat::Original, 82, $strip, TRUE);
  }

  /**
   * The guard runs before core's resizing validator, which is left as is.
   *
   * The guard does the module's resizing itself, within a memory budget, so
   * a field's own maximum stays exactly what core set.
   */
  public function testValidatorOrder(): void {
    $element = [
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png jpg'],
        'FileSizeLimit' => ['fileLimit' => 1000, 'userLimit' => 5000],
        'FileIsImage' => [],
        'FileImageDimensions' => ['maxDimensions' => '4000x4000', 'minDimensions' => '10x10'],
      ],
    ];
    $settings = new ProcessingSettings(2560, 2560, OutputFormat::Original, 82, TRUE, TRUE, [], 10, 10);
    ManagedFileIntegration::apply($element, $settings, ['config:field.field.node.article.field_image']);
    $this->assertSame(['FileExtension', 'FileSizeLimit', 'FileIsImage', 'ClientSideMediaGuard', 'FileImageDimensions'], array_keys($element['#upload_validators']));
    $this->assertSame(['maxDimensions' => '4000x4000', 'minDimensions' => '10x10'], $element['#upload_validators']['FileImageDimensions']);
    $this->assertSame([
      'stripMetadata' => TRUE,
      'fixOrientation' => TRUE,
      'maxWidth' => 2560,
      'maxHeight' => 2560,
      'minWidth' => 10,
      'minHeight' => 10,
      'maxBytes' => 1000,
      'userLimit' => 5000,
    ], $element['#upload_validators']['ClientSideMediaGuard']);
    // Extensions come from the element when the settings have none.
    $this->assertSame(['png', 'jpg'], $element[ManagedFileIntegration::PROPERTY]['extensions']);
    // What reaches the browser changes with the settings and the field.
    $this->assertSame(['config:client_side_media.settings', 'config:field.field.node.article.field_image'], $element['#cache']['tags']);
  }

  /**
   * Core's resizing validator is never added; applying twice is stable.
   *
   * Core adds FileImageDimensions only to fields that set a resolution, and
   * it decodes every image it sees; adding it to every field made the server
   * decode uploads core alone would have stored untouched.
   */
  public function testNoCoreResizeAddedAndIdempotent(): void {
    $element = ['#upload_validators' => ['FileExtension' => ['extensions' => 'pdf jpg']]];
    ManagedFileIntegration::apply($element, $this->settings());
    ManagedFileIntegration::apply($element, $this->settings());
    $this->assertSame(['FileExtension', 'ClientSideMediaGuard'], array_keys($element['#upload_validators']));
    $this->assertSame(2560, $element['#upload_validators']['ClientSideMediaGuard']['maxWidth']);

    $element = ['#upload_validators' => []];
    ManagedFileIntegration::apply($element, $this->settings(FALSE, 0));
    $this->assertSame(['ClientSideMediaGuard'], array_keys($element['#upload_validators']));
    $this->assertFalse($element['#upload_validators']['ClientSideMediaGuard']['stripMetadata']);
    $this->assertSame(0, $element['#upload_validators']['ClientSideMediaGuard']['maxWidth']);
  }

  /**
   * A one-sided maximum is given a large other side.
   *
   * Core compares each side with the string it was given, and any number is
   * greater than '' or '0', so '1000x' re-encodes every upload and flattens
   * animated GIFs. CKEditor 5 produces that form when an editor sets only a
   * width.
   */
  public function testOneSidedMaximumIsNormalized(): void {
    $this->assertSame('1000x100000', ManagedFileIntegration::normalizeDimensions('1000x'));
    $this->assertSame('100000x800', ManagedFileIntegration::normalizeDimensions('x800'));
    $this->assertSame('1000x100000', ManagedFileIntegration::normalizeDimensions('1000x0'));
    $this->assertSame('1200x900', ManagedFileIntegration::normalizeDimensions('1200x900'));
    $this->assertSame('', ManagedFileIntegration::normalizeDimensions(''));
    $this->assertSame('0', ManagedFileIntegration::normalizeDimensions('0'));

    $validators = ManagedFileIntegration::validators([
      'FileImageDimensions' => ['maxDimensions' => '1000x', 'minDimensions' => 0],
    ], $this->settings());
    $this->assertSame('1000x100000', $validators['FileImageDimensions']['maxDimensions']);
    $this->assertSame(0, $validators['FileImageDimensions']['minDimensions']);
  }

  /**
   * The #process callback hands settings to the browser only when prepared.
   */
  public function testProcessElement(): void {
    $form = [];
    $form_state = new FormState();
    $plain = ['upload' => ['#type' => 'file']];
    $this->assertSame($plain, ManagedFileIntegration::processElement($plain, $form_state, $form));

    $element = ['upload' => ['#type' => 'file'], '#upload_validators' => []];
    ManagedFileIntegration::apply($element, $this->settings());
    $processed = ManagedFileIntegration::processElement($element, $form_state, $form);
    $this->assertSame(['client_side_media/widget'], $processed['#attached']['library']);
    $client = Json::decode($processed['upload']['#attributes']['data-client-side-media']);
    $this->assertSame(2560, $client['maxWidth']);
    $this->assertTrue($client['stripMetadata']);
  }

}
