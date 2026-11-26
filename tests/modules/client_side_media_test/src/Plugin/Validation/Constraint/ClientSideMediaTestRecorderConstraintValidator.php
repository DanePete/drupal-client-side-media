<?php

declare(strict_types=1);

namespace Drupal\client_side_media_test\Plugin\Validation\Constraint;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\Plugin\Validation\Constraint\BaseFileConstraintValidator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;

/**
 * Stores what the server received in state, for tests to read.
 */
final class ClientSideMediaTestRecorderConstraintValidator extends BaseFileConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    private readonly StateInterface $state,
    private readonly MetadataStripper $stripper,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('state'), $container->get(MetadataStripper::class));
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    $file = $this->assertValueIsFile($value);
    $bytes = (string) file_get_contents((string) $file->getFileUri());
    $size = @getimagesizefromstring($bytes);
    $received = $this->state->get('client_side_media_test.received', []);
    $received[] = [
      'name' => $file->getFilename(),
      'size' => strlen($bytes),
      'sha1' => sha1($bytes),
      'format' => MetadataStripper::detectFormat($bytes),
      'width' => $size ? $size[0] : 0,
      'height' => $size ? $size[1] : 0,
      'found' => $this->stripper->inspect($bytes)->found,
    ];
    $this->state->set('client_side_media_test.received', $received);
  }

}
