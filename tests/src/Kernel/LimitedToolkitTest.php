<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Kernel;

use Drupal\client_side_media\Hook\ClientSideMediaHooks;
use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests a host whose image toolkit reads only PNG, JPEG and GIF.
 *
 * Shared hosts often run a GD built without WebP or AVIF. Core's test toolkit
 * stands in for one: it reads PNG, JPEG and GIF and its operations change
 * nothing on disk.
 */
#[CoversClass(SettingsResolver::class)]
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class LimitedToolkitTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'image_test',
    'entity_test',
    'client_side_media',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('entity_test');
    $this->installConfig(['system', 'field', 'image', 'client_side_media']);
    $this->config('system.image')->set('toolkit', 'test')->save();
    FieldStorageConfig::create(['field_name' => 'field_photo', 'entity_type' => 'entity_test', 'type' => 'image'])->save();
    FieldConfig::create([
      'field_name' => 'field_photo',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => ['file_extensions' => 'png gif jpg jpeg webp avif'],
    ])->save();
  }

  /**
   * Formats the toolkit cannot read are never offered to the browser.
   */
  public function testFormatsFollowTheToolkit(): void {
    $field = FieldConfig::load('entity_test.entity_test.field_photo');
    $this->assertInstanceOf(FieldConfig::class, $field);
    $settings = $this->container->get(SettingsResolver::class)->forField($field);
    $this->assertNotNull($settings);
    $this->assertSame(['png', 'gif', 'jpeg'], $settings->extensions);
  }

  /**
   * The status report says when the chosen format cannot be stored.
   */
  public function testRequirementWarns(): void {
    $request = Request::create('https://example.test/admin/reports/status');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $hooks = $this->container->get(ClientSideMediaHooks::class);
    $this->assertInstanceOf(ClientSideMediaHooks::class, $hooks);
    $before = $hooks->runtimeRequirements()['client_side_media'];
    $this->assertSame(RequirementSeverity::OK, $before['severity']);

    $this->config('client_side_media.settings')->set('defaults.format', 'avif')->save();
    $requirement = $hooks->runtimeRequirements()['client_side_media'];
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);
    $this->assertStringContainsString('the image toolkit cannot read it', (string) $this->container->get('renderer')->renderInIsolation($requirement['description']));
  }

  /**
   * Without a toolkit that can rotate, location data is still removed.
   */
  public function testGuardWithoutWorkingToolkit(): void {
    $uri = 'temporary://limited.jpg';
    file_put_contents($uri, TestImages::phoneJpeg(64, 48, 6));
    $file = File::create(['uri' => $uri, 'filename' => 'limited.jpg']);
    $violations = $this->container->get('file.validator')->validate($file, ['ClientSideMediaGuard' => []]);
    $this->assertCount(0, $violations);
    $report = (new MetadataStripper())->inspect((string) file_get_contents($uri));
    $this->assertFalse($report->hasLocation());
    $this->assertSame([], $report->found);
  }

}
