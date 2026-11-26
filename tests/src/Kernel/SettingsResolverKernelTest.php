<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Kernel;

use Drupal\client_side_media\Hook\ClientSideMediaHooks;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\FieldConfigInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests settings resolution against real fields, config and uninstall.
 */
#[CoversClass(SettingsResolver::class)]
#[CoversClass(ClientSideMediaHooks::class)]
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class SettingsResolverKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'entity_test',
    'client_side_media',
    'client_side_media_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('entity_test');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'field', 'image', 'client_side_media']);
  }

  /**
   * Creates a field on entity_test.
   *
   * @param string $type
   *   The field type: 'image' or 'file'.
   * @param string $name
   *   The field name.
   * @param array<string, mixed> $settings
   *   Field settings.
   */
  private function field(string $type, string $name, array $settings = []): FieldConfigInterface {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'entity_test',
      'type' => $type,
    ])->save();
    $field = FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => $settings,
    ]);
    $field->save();
    return $field;
  }

  /**
   * The resolver.
   */
  private function resolver(): SettingsResolver {
    return $this->container->get(SettingsResolver::class);
  }

  /**
   * Image fields follow the site defaults; file fields are off.
   */
  public function testDefaults(): void {
    $image = $this->field('image', 'field_photo', ['file_extensions' => 'png jpg jpeg heic']);
    $file = $this->field('file', 'field_document', ['file_extensions' => 'pdf jpg']);

    $settings = $this->resolver()->forField($image);
    $this->assertNotNull($settings);
    $this->assertSame('2560x2560', $settings->maxDimensions());
    $this->assertSame(82, $settings->quality);
    $this->assertTrue($settings->stripMetadata);
    // The toolkit cannot read HEIC, so the image field cannot accept it.
    $this->assertSame(['png', 'jpg', 'jpeg'], $settings->extensions);

    $this->assertNull($this->resolver()->forField($file));
    $this->assertSame(SettingsResolver::MODE_DEFAULT, $this->resolver()->mode($file));
  }

  /**
   * Custom and disabled modes, the site switch and field limits.
   */
  public function testModes(): void {
    $image = $this->field('image', 'field_photo', ['max_resolution' => '1200x900', 'min_resolution' => '300x200']);
    $file = $this->field('file', 'field_document', ['file_extensions' => 'pdf jpg webp']);

    $settings = $this->resolver()->forField($image);
    $this->assertNotNull($settings);
    $this->assertSame('1200x900', $settings->maxDimensions());
    $this->assertSame(300, $settings->minWidth);

    $file->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_CUSTOM);
    $file->setThirdPartySetting('client_side_media', 'settings', [
      'max_width' => 1000,
      'max_height' => 0,
      'format' => 'webp',
      'quality' => 60,
      'strip_metadata' => FALSE,
      'convert_heic' => FALSE,
    ]);
    $file->save();
    $settings = $this->resolver()->forField($file);
    $this->assertNotNull($settings);
    $this->assertSame('1000x', $settings->maxDimensions());
    $this->assertSame('webp', $settings->format->value);
    $this->assertFalse($settings->stripMetadata);
    $this->assertSame(['pdf', 'jpg', 'webp'], $settings->extensions);

    $image->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_DISABLED)->save();
    $this->assertNull($this->resolver()->forField($image));

    $image->unsetThirdPartySetting('client_side_media', 'mode')->save();
    $this->config('client_side_media.settings')->set('image_fields', FALSE)->save();
    $this->assertNull($this->resolver()->forField($image));
    $this->assertNotNull($this->resolver()->forField($file), 'Own settings apply whatever the site switch says.');
  }

  /**
   * The alter hook can change settings, which are then re-normalized.
   */
  public function testAlterHook(): void {
    $image = $this->field('image', 'field_photo');
    $this->container->get('state')->set('client_side_media_test.quality', 500);
    $this->assertSame(100, $this->resolver()->forField($image)?->quality);
  }

  /**
   * Saved settings are valid against the schema, and the defaults too.
   */
  public function testConfigIsValid(): void {
    $violations = $this->container->get('config.typed')->createFromNameAndData('client_side_media.settings', $this->config('client_side_media.settings')->get())->validate();
    $this->assertCount(0, $violations);
    $this->config('client_side_media.settings')->set('defaults.quality', 0)->save();
    $violations = $this->container->get('config.typed')->createFromNameAndData('client_side_media.settings', $this->config('client_side_media.settings')->get())->validate();
    $this->assertCount(1, $violations);
  }

  /**
   * The status report warns when HEIC and AVIF cannot work, and only then.
   */
  public function testRequirements(): void {
    $hooks = $this->container->get(ClientSideMediaHooks::class);
    $this->assertInstanceOf(ClientSideMediaHooks::class, $hooks);
    $stack = $this->container->get('request_stack');

    $request = Request::create('https://example.test/admin/reports/status');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $stack->push($request);
    $requirement = $hooks->runtimeRequirements()['client_side_media'];
    $this->assertSame(RequirementSeverity::OK, $requirement['severity']);
    $this->assertStringContainsString('up to 2560 × 2560 pixels', (string) $requirement['value']);

    $request = Request::create('http://example.test/admin/reports/status');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $stack->push($request);
    $requirement = $hooks->runtimeRequirements()['client_side_media'];
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);

    $this->config('client_side_media.settings')->set('defaults.convert_heic', FALSE)->save();
    $this->assertSame(RequirementSeverity::OK, $hooks->runtimeRequirements()['client_side_media']['severity']);
  }

  /**
   * Uninstalling removes the configuration and every field's settings.
   */
  public function testUninstall(): void {
    $image = $this->field('image', 'field_photo');
    $image->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_DISABLED);
    $image->setThirdPartySetting('client_side_media_test', 'marker', 'kept');
    $image->save();
    $this->assertContains('client_side_media', $image->getDependencies()['module']);

    $this->container->get('module_installer')->uninstall(['client_side_media_test', 'client_side_media']);

    $this->assertTrue($this->config('client_side_media.settings')->isNew());
    $reloaded = FieldConfig::load('entity_test.entity_test.field_photo');
    $this->assertInstanceOf(FieldConfigInterface::class, $reloaded, 'The field survives.');
    $this->assertSame([], $reloaded->getThirdPartySettings('client_side_media'));
  }

}
