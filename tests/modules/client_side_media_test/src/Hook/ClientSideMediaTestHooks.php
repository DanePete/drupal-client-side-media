<?php

declare(strict_types=1);

namespace Drupal\client_side_media_test\Hook;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Test hooks.
 */
final class ClientSideMediaTestHooks {

  public function __construct(
    private readonly StateInterface $state,
  ) {}

  /**
   * The browsers a test can simulate, each a library of this module.
   */
  private const BROWSERS = ['plain_http', 'mac_without_hevc'];

  /**
   * Implements hook_page_attachments().
   *
   * @param array<string, mixed> $attachments
   *   The attachments.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    if ($this->state->get('client_side_media_test.no_support')) {
      $attachments['#attached']['library'][] = 'client_side_media_test/no_support';
    }
    $browser = $this->state->get('client_side_media_test.browser');
    if (in_array($browser, self::BROWSERS, TRUE)) {
      $attachments['#attached']['library'][] = 'client_side_media_test/' . $browser;
    }
    $attachments['#cache']['max-age'] = 0;
  }

  /**
   * Implements hook_field_widget_single_element_form_alter().
   *
   * Puts the recorder first, so it sees each upload before any validator
   * changes it.
   *
   * @param array<string, mixed> $element
   *   The element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $context
   *   The context.
   */
  #[Hook('field_widget_single_element_form_alter')]
  public function widgetAlter(array &$element, FormStateInterface $form_state, array $context): void {
    if (($element['#type'] ?? NULL) === 'managed_file') {
      $element['#upload_validators'] = ['ClientSideMediaTestRecorder' => []] + ($element['#upload_validators'] ?? []);
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for media_library_add_form_upload.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_media_library_add_form_upload_alter')]
  public function mediaLibraryAlter(array &$form, FormStateInterface $form_state): void {
    if (isset($form['container']['upload'])) {
      $form['container']['upload']['#upload_validators'] = ['ClientSideMediaTestRecorder' => []] + $form['container']['upload']['#upload_validators'];
    }
  }

  /**
   * Implements hook_client_side_media_settings_alter().
   *
   * @param array<string, mixed> $settings
   *   The settings.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field
   *   The field.
   */
  #[Hook('client_side_media_settings_alter')]
  public function settingsAlter(array &$settings, FieldDefinitionInterface $field): void {
    $quality = $this->state->get('client_side_media_test.quality');
    if ($quality) {
      $settings['quality'] = $quality;
    }
  }

}
