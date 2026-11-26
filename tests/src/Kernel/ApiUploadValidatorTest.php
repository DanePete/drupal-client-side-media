<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Kernel;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\SettingsResolver;
use Drupal\client_side_media\Validation\ApiUploadValidator;
use Drupal\Core\Routing\RouteMatch;
use Drupal\editor\Entity\Editor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\file\Validation\FileValidator;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\client_side_media\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests that REST and JSON:API uploads get the widget's server-side treatment.
 */
#[CoversClass(ApiUploadValidator::class)]
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class ApiUploadValidatorTest extends KernelTestBase {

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
    'filter',
    'editor',
    'ckeditor5',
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
    foreach (['field_photo' => 'image', 'field_document' => 'file'] as $name => $type) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'entity_test', 'type' => $type])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'entity_test', 'bundle' => 'entity_test'])->save();
    }
  }

  /**
   * The validator for a route, wrapping core's own.
   *
   * @param string $route_name
   *   The route name.
   * @param array<string, mixed> $parameters
   *   Upcast parameters.
   * @param array<string, string> $raw
   *   Raw parameters.
   */
  private function validator(string $route_name, array $parameters, array $raw): ApiUploadValidator {
    $inner = new FileValidator(
      $this->container->get('file.recursive_validator'),
      $this->container->get('validation.constraint'),
      $this->container->get('event_dispatcher'),
      $this->container->get('module_handler'),
    );
    return new ApiUploadValidator(
      $inner,
      // RouteMatch keeps only parameters the route declares, as core's upload
      // routes do.
      new RouteMatch($route_name, new Route('/upload/{entity_type_id}/{bundle}/{field_name}/{file_field_name}/{editor}', ['resource_type' => NULL]), $parameters, $raw),
      $this->container->get('entity_field.manager'),
      $this->container->get(SettingsResolver::class),
    );
  }

  /**
   * A sideways phone photo as a temporary upload.
   */
  private function upload(?string $bytes = NULL): FileInterface {
    $uri = 'temporary://api-' . $this->randomMachineName() . '.jpg';
    file_put_contents($uri, $bytes ?? TestImages::phoneJpeg(400, 300, 6));
    return File::create(['uri' => $uri, 'filename' => 'api.jpg']);
  }

  /**
   * Reads back what validation left in the file.
   *
   * @return array{0: int, 1: int, 2: bool}
   *   Width, height and whether a location is still present.
   */
  private function outcome(FileInterface $file): array {
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $size = getimagesizefromstring($bytes);
    $this->assertIsArray($size);
    return [$size[0], $size[1], (new MetadataStripper())->inspect($bytes)->hasLocation()];
  }

  /**
   * Core's file.validator service is decorated.
   */
  public function testDecorates(): void {
    $this->assertInstanceOf(ApiUploadValidator::class, $this->container->get('file.validator'));
  }

  /**
   * A REST upload to an image field is turned upright and cleaned.
   */
  public function testRestUpload(): void {
    $raw = ['entity_type_id' => 'entity_test', 'bundle' => 'entity_test', 'field_name' => 'field_photo'];
    $file = $this->upload();
    $violations = $this->validator('rest.file.upload.POST', [], $raw)->validate($file, ['FileIsImage' => []]);
    $this->assertCount(0, $violations);
    $this->assertSame([300, 400, FALSE], $this->outcome($file));
  }

  /**
   * A JSON:API upload is resolved through the resource type.
   */
  public function testJsonApiUpload(): void {
    $resource_type = new class() {

      /**
       * The entity type ID.
       */
      public function getEntityTypeId(): string {
        return 'entity_test';
      }

      /**
       * The bundle.
       */
      public function getBundle(): string {
        return 'entity_test';
      }

      /**
       * Maps a public field name to the internal one.
       */
      public function getInternalName(string $public): string {
        return $public === 'photo' ? 'field_photo' : $public;
      }

    };
    $file = $this->upload();
    $this->validator('jsonapi.entity_test--entity_test.file_upload.new_resource', ['resource_type' => $resource_type], ['file_field_name' => 'photo'])
      ->validate($file, ['FileIsImage' => []]);
    $this->assertSame([300, 400, FALSE], $this->outcome($file));
  }

  /**
   * An image dropped into CKEditor 5 gets the guard and the editor's limit.
   *
   * The validators are the ones core's upload controller builds. An editor
   * that sets only a width gives core a one-sided '100x', which on its own
   * makes core re-encode every image; with the guard in front an image that
   * fits is stored byte for byte.
   */
  public function testCkeditorUpload(): void {
    $editor = Editor::create([
      'format' => 'basic_html',
      'editor' => 'ckeditor5',
      'image_upload' => [
        'status' => TRUE,
        'scheme' => 'public',
        'directory' => 'inline-images',
        'max_size' => '',
        'max_dimensions' => ['width' => 100, 'height' => NULL],
      ],
    ]);
    $core = [
      'FileExtension' => ['extensions' => 'gif png jpg jpeg'],
      'FileSizeLimit' => ['fileLimit' => 0],
      'FileImageDimensions' => ['maxDimensions' => '100x'],
    ];
    $validator = $this->validator('ckeditor5.upload_image', ['editor' => $editor], ['editor' => 'basic_html']);

    $file = $this->upload();
    $this->assertCount(0, $validator->validate($file, $core));
    // Turned upright to 300 x 400, then fitted to the editor's 100 wide.
    $this->assertSame([100, 133, FALSE], $this->outcome($file));

    $fits = (string) (new MetadataStripper())->strip(TestImages::jpeg(80, 60));
    $file = $this->upload($fits);
    $this->assertCount(0, $validator->validate($file, $core));
    $this->assertSame(sha1($fits), sha1((string) file_get_contents((string) $file->getFileUri())));

    // Turned off, CKEditor uploads are core's alone.
    $this->config('client_side_media.settings')->set('editor_images', FALSE)->save();
    $file = $this->upload();
    $this->validator('ckeditor5.upload_image', ['editor' => $editor], ['editor' => 'basic_html'])->validate($file, ['FileIsImage' => []]);
    $this->assertSame([400, 300, TRUE], $this->outcome($file));
  }

  /**
   * Other routes, unprocessed fields and widget uploads pass through.
   */
  public function testPassThrough(): void {
    $raw = ['entity_type_id' => 'entity_test', 'bundle' => 'entity_test', 'field_name' => 'field_photo'];
    $off = ['stripMetadata' => FALSE, 'fixOrientation' => FALSE];
    $cases = [
      'another route' => ['system.admin', $raw, []],
      'file field off by default' => ['rest.file.upload.POST', ['field_name' => 'field_document'] + $raw, []],
      'unknown field' => ['rest.file.upload.POST', ['field_name' => 'field_missing'] + $raw, []],
      'unknown entity type' => ['rest.file.upload.POST', ['entity_type_id' => 'no_such_type'] + $raw, []],
      'already guarded' => ['rest.file.upload.POST', $raw, ['ClientSideMediaGuard' => $off]],
    ];
    foreach ($cases as $label => [$route, $raw_parameters, $validators]) {
      $file = $this->upload();
      $this->validator($route, [], $raw_parameters)->validate($file, $validators);
      $this->assertSame([400, 300, TRUE], $this->outcome($file), $label);
    }
  }

}
