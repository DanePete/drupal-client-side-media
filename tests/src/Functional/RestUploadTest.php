<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Functional;

use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\rest\RestResourceConfigInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\client_side_media\TestImages;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests uploads through core REST's file upload resource, over HTTP.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class RestUploadTest extends BrowserTestBase {

  use ClientSideMediaTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'image', 'file', 'serialization', 'rest', 'client_side_media'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createArticleWithFields();
    RestResourceConfig::create([
      'id' => 'file.upload',
      'plugin_id' => 'file:upload',
      'granularity' => RestResourceConfigInterface::RESOURCE_GRANULARITY,
      'configuration' => [
        'methods' => ['POST'],
        'formats' => ['json'],
        'authentication' => ['cookie'],
      ],
    ])->save();
    // The resource's routes and permission exist once the container knows it.
    $this->resetAll();
    $this->container->get('router.builder')->rebuild();
    // Core's file upload resource defines no permission of its own: access
    // follows the field, through creating the entity.
    $this->drupalLogin($this->drupalCreateUser(['create article content', 'access content']));
  }

  /**
   * A phone photo posted to the REST resource is turned upright and cleaned.
   */
  public function testRestUploadIsProcessed(): void {
    $token = $this->drupalGet('session/token');
    $url = Url::fromUri('base:/file/upload/node/article/field_image', ['query' => ['_format' => 'json']]);
    $response = $this->getHttpClient()->request('POST', $this->buildUrl($url), [
      RequestOptions::BODY => TestImages::phoneJpeg(3000, 2000, 6),
      RequestOptions::HEADERS => [
        'Content-Type' => 'application/octet-stream',
        'Content-Disposition' => 'file; filename="rest.jpg"',
        'X-CSRF-Token' => $token,
      ],
      RequestOptions::COOKIES => $this->getSessionCookies(),
      RequestOptions::HTTP_ERRORS => FALSE,
    ]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $file = File::load(json_decode((string) $response->getBody(), TRUE)['fid'][0]['value']);
    $this->assertInstanceOf(FileInterface::class, $file);
    $stored = $this->describeFile($file);
    $this->assertSame([1707, 2560], [$stored['width'], $stored['height']]);
    $this->assertNotContains('location', $stored['found']);
    $this->assertSame(1, $stored['orientation']);
    [$r, , $b] = $this->pixel($stored['bytes'], 40, 40);
    $this->assertGreaterThan($r + 80, $b);
  }

}
