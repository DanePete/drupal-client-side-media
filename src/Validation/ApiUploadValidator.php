<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Validation;

use Drupal\client_side_media\Element\ManagedFileIntegration;
use Drupal\client_side_media\ProcessingSettings;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\editor\EditorInterface;
use Drupal\file\FileInterface;
use Drupal\file\Validation\FileValidatorInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Gives JSON:API, REST and CKEditor 5 uploads the same server-side treatment.
 *
 * Decorates core's file.validator service. Core's JSON:API, REST and
 * CKEditor 5 image upload controllers build their validators themselves, with
 * no hook to add to them, so uploads from decoupled front ends, scripts and
 * the editor would otherwise keep their GPS coordinates. On those upload
 * routes, and only there, this adds the guard the upload widget gets
 * (ManagedFileIntegration::validators()), in the same order, so it rotates
 * before core resizes. Every other validation passes through untouched.
 */
final class ApiUploadValidator implements FileValidatorInterface {

  public function __construct(
    private readonly FileValidatorInterface $inner,
    private readonly RouteMatchInterface $routeMatch,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly SettingsResolver $settingsResolver,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\file\FileInterface $file
   *   The file to validate.
   * @param array<string, array<string, mixed>> $validators
   *   Constraint options keyed by constraint plugin ID.
   */
  public function validate(FileInterface $file, array $validators): ConstraintViolationListInterface {
    if (!isset($validators['ClientSideMediaGuard'])) {
      $settings = $this->uploadSettings();
      if ($settings !== NULL) {
        $validators = ManagedFileIntegration::validators($validators, $settings);
      }
    }
    return $this->inner->validate($file, $validators);
  }

  /**
   * The settings for an upload on the current route, if it is one.
   */
  private function uploadSettings(): ?ProcessingSettings {
    if ($this->routeMatch->getRouteName() === 'ckeditor5.upload_image') {
      $editor = $this->routeMatch->getParameter('editor');
      return $editor instanceof EditorInterface ? $this->settingsResolver->forEditor($editor) : NULL;
    }
    $field = $this->uploadField();
    return $field ? $this->settingsResolver->forField($field) : NULL;
  }

  /**
   * The field an API upload on the current route is for, if any.
   */
  private function uploadField(): ?FieldDefinitionInterface {
    $route = (string) $this->routeMatch->getRouteName();
    $entity_type_id = $bundle = $field_name = NULL;

    if (str_starts_with($route, 'rest.file.upload.')) {
      // REST: /file/upload/{entity_type_id}/{bundle}/{field_name}.
      $entity_type_id = $this->routeMatch->getRawParameter('entity_type_id');
      $bundle = $this->routeMatch->getRawParameter('bundle');
      $field_name = $this->routeMatch->getRawParameter('field_name');
    }
    elseif (str_starts_with($route, 'jsonapi.') && str_contains($route, '.file_upload.')) {
      // JSON:API upcasts resource_type to a ResourceType; checked by method
      // so the module does not depend on JSON:API being installed.
      $resource_type = $this->routeMatch->getParameter('resource_type');
      $public_name = $this->routeMatch->getRawParameter('file_field_name');
      if (is_object($resource_type) && method_exists($resource_type, 'getEntityTypeId') && method_exists($resource_type, 'getBundle') && method_exists($resource_type, 'getInternalName') && is_string($public_name)) {
        $entity_type_id = $resource_type->getEntityTypeId();
        $bundle = $resource_type->getBundle();
        $field_name = $resource_type->getInternalName($public_name);
      }
    }

    if (!is_string($entity_type_id) || !is_string($bundle) || !is_string($field_name)) {
      return NULL;
    }
    try {
      $definitions = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle);
    }
    catch (\Throwable) {
      // An unknown entity type: the controller reports it.
      return NULL;
    }
    return $definitions[$field_name] ?? NULL;
  }

}
