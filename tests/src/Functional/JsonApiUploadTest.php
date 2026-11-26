<?php

declare(strict_types=1);

namespace Drupal\Tests\client_side_media\Functional;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\client_side_media\TestImages;
use Drupal\Tests\client_side_media\Traits\ClientSideMediaTestTrait;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests uploads from a decoupled front end, through JSON:API.
 */
#[Group('client_side_media')]
#[RunTestsInSeparateProcesses]
final class JsonApiUploadTest extends BrowserTestBase {

  use ClientSideMediaTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'image', 'file', 'serialization', 'jsonapi', 'client_side_media'];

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
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save(TRUE);
    $this->container->get('router.builder')->rebuild();
    $this->drupalLogin($this->drupalCreateUser(['create article content', 'edit own article content', 'access content']));
  }

  /**
   * Posts a file to a JSON:API upload route and returns the stored file.
   */
  private function post(string $field, string $bytes, string $name): FileInterface {
    $token = $this->drupalGet('session/token');
    $response = $this->getHttpClient()->request('POST', $this->buildUrl(Url::fromUri('base:/jsonapi/node/article/' . $field)), [
      RequestOptions::BODY => $bytes,
      RequestOptions::HEADERS => [
        'Accept' => 'application/vnd.api+json',
        'Content-Type' => 'application/octet-stream',
        'Content-Disposition' => 'file; filename="' . $name . '"',
        'X-CSRF-Token' => $token,
      ],
      RequestOptions::COOKIES => $this->getSessionCookies(),
      RequestOptions::HTTP_ERRORS => FALSE,
    ]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $document = json_decode((string) $response->getBody(), TRUE);
    $file = File::load($document['data']['attributes']['drupal_internal__fid']);
    $this->assertInstanceOf(FileInterface::class, $file);
    return $file;
  }

  /**
   * A phone photo sent by a script is cleaned and turned upright too.
   */
  public function testApiUploadIsProcessed(): void {
    $stored = $this->describeFile($this->post('field_image', TestImages::phoneJpeg(3000, 2000, 6), 'api.jpg'));
    $this->assertSame([1707, 2560], [$stored['width'], $stored['height']]);
    $this->assertNotContains('location', $stored['found']);
    $this->assertSame(1, $stored['orientation']);
    [$r, , $b] = $this->pixel($stored['bytes'], 40, 40);
    $this->assertGreaterThan($r + 80, $b);
  }

  /**
   * Fields that are not processed keep the bytes they were sent.
   */
  public function testUnprocessedFieldsKeepBytes(): void {
    $original = TestImages::phoneJpeg(400, 300, 6);
    $this->assertSame(sha1($original), sha1($this->describeFile($this->post('field_attachment', $original, 'kept.jpg'))['bytes']));

    $this->articleField('field_image')->setThirdPartySetting('client_side_media', 'mode', SettingsResolver::MODE_DISABLED)->save();
    $this->assertSame(sha1($original), sha1($this->describeFile($this->post('field_image', $original, 'kept2.jpg'))['bytes']));
    $this->assertTrue((new MetadataStripper())->inspect($original)->hasLocation());
  }

}
