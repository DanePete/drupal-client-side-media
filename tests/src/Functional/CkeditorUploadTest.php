<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Functional;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\Core\Url;
use Drupal\editor\Entity\Editor;
use Drupal\file\Entity\File;
use Drupal\filter\Entity\FilterFormat;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ckeditor5\Traits\SynchronizeCsrfTokenSeedTrait;
use Drupal\Tests\client_side_media\TestImages;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use Drupal\Tests\jsonapi\Functional\JsonApiRequestTestTrait;
use Drupal\user\RoleInterface;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests images uploaded through CKEditor 5's own upload route, over HTTP.
 *
 * This is the request CKEditor's upload adapter sends when an image is
 * dropped or pasted into a text field, made here without a browser, as a
 * browser without support or a script would make it.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class CkeditorUploadTest extends BrowserTestBase {

  use ClientSideMediaTestTrait;
  use JsonApiRequestTestTrait;
  use SynchronizeCsrfTokenSeedTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['editor', 'filter', 'ckeditor5', 'image', 'file', 'client_side_media'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    FilterFormat::create([
      'format' => 'basic_html',
      'name' => 'Basic HTML',
      'filters' => ['filter_html_escape' => ['status' => 1]],
      'roles' => [RoleInterface::AUTHENTICATED_ID],
    ])->save();
    Editor::create([
      'editor' => 'ckeditor5',
      'format' => 'basic_html',
      'settings' => [
        'toolbar' => ['items' => ['drupalInsertImage']],
        'plugins' => ['ckeditor5_imageResize' => ['allow_resize' => FALSE]],
      ],
      // Only a width, as many sites set it.
      'image_upload' => [
        'status' => TRUE,
        'scheme' => 'public',
        'directory' => 'inline-images',
        'max_size' => '',
        'max_dimensions' => ['width' => 1000, 'height' => NULL],
      ],
    ])->save();
    $this->drupalLogin($this->drupalCreateUser());
  }

  /**
   * Uploads bytes through CKEditor's route; returns the stored file's bytes.
   */
  private function upload(string $bytes, string $name): string {
    $token = $this->container->get('csrf_token')->get('ckeditor5/upload-image/basic_html');
    $url = Url::fromRoute('ckeditor5.upload_image', ['editor' => 'basic_html'], ['query' => ['token' => $token]]);
    $response = $this->request('POST', $url, [
      RequestOptions::HEADERS => ['Accept' => 'application/json'],
      RequestOptions::MULTIPART => [['name' => 'upload', 'filename' => $name, 'contents' => $bytes]],
    ]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $uuid = json_decode((string) $response->getBody(), TRUE)['uuid'];
    $files = $this->container->get('entity_type.manager')->getStorage('file')->loadByProperties(['uuid' => $uuid]);
    $file = reset($files);
    $this->assertInstanceOf(File::class, $file);
    $this->assertStringStartsWith('public://inline-images/', (string) $file->getFileUri());
    return (string) file_get_contents((string) $file->getFileUri());
  }

  /**
   * A phone photo is turned upright, fitted and cleaned on the server.
   */
  public function testUploadIsProcessed(): void {
    $stored = $this->upload(TestImages::phoneJpeg(3000, 2000, 6), 'pasted.jpg');
    $size = getimagesizefromstring($stored);
    $this->assertIsArray($size);
    $report = (new MetadataStripper())->inspect($stored);
    // Upright 2000 x 3000, fitted to the editor's 1000 wide.
    $this->assertSame([1000, 1500], [$size[0], $size[1]]);
    $this->assertFalse($report->hasLocation());
    $this->assertSame(1, $report->orientation);
    [$r, , $b] = $this->pixel($stored, 20, 20);
    $this->assertGreaterThan($r + 80, $b, 'The stored bottom-left quadrant, blue, is at the top left.');
  }

  /**
   * An image within the editor's one-sided limit is stored byte for byte.
   *
   * Core alone hands its validator '1000x', which re-encodes every image.
   */
  public function testFittingImageIsUntouched(): void {
    // GD's own comment removed first, so there is nothing to clean.
    $fits = (string) (new MetadataStripper())->strip(TestImages::jpeg(400, 300));
    $this->assertSame(sha1($fits), sha1($this->upload($fits, 'fits.jpg')));
  }

}
