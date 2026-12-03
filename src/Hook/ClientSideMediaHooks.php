<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Hook;

use Drupal\client_side_media\Element\ManagedFileIntegration;
use Drupal\client_side_media\Form\FieldSettingsElement;
use Drupal\client_side_media\OutputFormat;
use Drupal\client_side_media\Plugin\Validation\Constraint\ClientSideMediaGuardConstraintValidator;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Component\Utility\Bytes;
use Drupal\Component\Utility\Environment;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\editor\EditorInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\media\MediaTypeInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Hook implementations for Client-Side Media.
 */
final class ClientSideMediaHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly SettingsResolver $settingsResolver,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RequestStack $requestStack,
    private readonly RendererInterface $renderer,
    private readonly StateInterface $state,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Implements hook_element_info_alter().
   *
   * Every managed_file element gets the #process callback; it does nothing
   * unless the element was prepared by ManagedFileIntegration::apply().
   *
   * @param array<string, array<string, mixed>> $info
   *   Element info, keyed by element type.
   */
  #[Hook('element_info_alter')]
  public function elementInfoAlter(array &$info): void {
    if (isset($info['managed_file'])) {
      $info['managed_file']['#process'][] = [ManagedFileIntegration::class, 'processElement'];
    }
  }

  /**
   * Implements hook_field_widget_single_element_form_alter().
   *
   * Covers core's file and image widgets and every contrib widget built on
   * them (crop, focal point and the like), since all produce managed_file.
   *
   * @param array<string, mixed> $element
   *   The widget element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $context
   *   The widget context.
   */
  #[Hook('field_widget_single_element_form_alter')]
  public function fieldWidgetSingleElementFormAlter(array &$element, FormStateInterface $form_state, array $context): void {
    if (($element['#type'] ?? NULL) !== 'managed_file' || !($context['items'] ?? NULL) instanceof FieldItemListInterface) {
      return;
    }
    $field = $context['items']->getFieldDefinition();
    $settings = $this->settingsResolver->forField($field);
    if ($settings !== NULL) {
      ManagedFileIntegration::apply($element, $settings, $field->getCacheTags());
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for media_library_add_form_upload.
   *
   * Media Library builds its own managed_file element from the media type's
   * source field, outside the field widget, so it needs its own hook. It also
   * renders the upload help before form alters run, so the help is rendered
   * again here to include this module's lines.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_media_library_add_form_upload_alter')]
  public function mediaLibraryUploadFormAlter(array &$form, FormStateInterface $form_state): void {
    if (!isset($form['container']['upload'])) {
      return;
    }
    $state = $form_state->get('media_library_state');
    if (!is_object($state) || !method_exists($state, 'getSelectedTypeId')) {
      return;
    }
    $media_type = $this->entityTypeManager->getStorage('media_type')->load($state->getSelectedTypeId());
    if (!$media_type instanceof MediaTypeInterface) {
      return;
    }
    $field = $media_type->getSource()->getSourceFieldDefinition($media_type);
    $settings = $field ? $this->settingsResolver->forField($field) : NULL;
    if ($settings === NULL) {
      return;
    }
    $upload = &$form['container']['upload'];
    ManagedFileIntegration::apply($upload, $settings, $field->getCacheTags());
    $help = [
      '#theme' => 'file_upload_help',
      '#upload_validators' => $upload['#upload_validators'],
      '#cardinality' => $upload['#remaining_slots'] ?? 1,
    ];
    $upload['#description'] = $this->renderer->renderInIsolation($help);
  }

  /**
   * Implements hook_form_FORM_ID_alter() for field_config_edit_form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_field_config_edit_form_alter')]
  public function fieldConfigEditFormAlter(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof EntityFormInterface || !isset($form['third_party_settings'])) {
      return;
    }
    $field = $form_object->getEntity();
    if (!$field instanceof FieldConfigInterface || !$this->settingsResolver->isSupported($field)) {
      return;
    }
    $is_image = $this->settingsResolver->isImageField($field);
    $summary = $is_image
      ? ($this->settingsResolver->imageFieldsEnabled() ? $this->defaultsSummary() : $this->t('off, because image field processing is turned off for the site'))
      : $this->t('off, because file fields are only processed when set up here');

    $form['third_party_settings']['client_side_media'] = FieldSettingsElement::build(
      $field,
      $this->settingsResolver->mode($field),
      $this->settingsResolver->fieldValues($field),
      (string) $summary,
      $this->settingsResolver->toolkitExtensions(),
    );
    $form['#entity_builders'][] = [FieldSettingsElement::class, 'entityBuilder'];
  }

  /**
   * Implements hook_preprocess_HOOK() for file_upload_help.
   *
   * Tells editors under the upload field what will happen to their photos,
   * in the same place core lists the allowed types and sizes.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_file_upload_help')]
  public function preprocessFileUploadHelp(array &$variables): void {
    $guard = $variables['upload_validators']['ClientSideMediaGuard'] ?? NULL;
    if (!is_array($guard)) {
      return;
    }
    $width = (int) ($guard['maxWidth'] ?? 0);
    $height = (int) ($guard['maxHeight'] ?? 0);
    if ($width && $height) {
      $variables['descriptions'][] = $this->t('Images larger than @width × @height pixels are scaled down.', [
        '@width' => $width,
        '@height' => $height,
      ]);
    }
    elseif ($width) {
      $variables['descriptions'][] = $this->t('Images wider than @width pixels are scaled down.', ['@width' => $width]);
    }
    elseif ($height) {
      $variables['descriptions'][] = $this->t('Images taller than @height pixels are scaled down.', ['@height' => $height]);
    }
    if (!empty($guard['stripMetadata'])) {
      $variables['descriptions'][] = $this->t('Location and camera data are removed from JPEG, PNG and WebP photos.');
    }
  }

  /**
   * Implements hook_editor_js_settings_alter().
   *
   * Hands each CKEditor 5 text format's settings to the browser, so images
   * dropped or pasted into the editor are prepared like field uploads.
   *
   * @param array<string, mixed> $settings
   *   The editor JavaScript settings.
   */
  #[Hook('editor_js_settings_alter')]
  public function editorJsSettingsAlter(array &$settings): void {
    foreach ($settings['editor']['formats'] ?? [] as $format_id => $format) {
      if (($format['editor'] ?? '') !== 'ckeditor5') {
        continue;
      }
      $editor = $this->entityTypeManager->getStorage('editor')->load($format_id);
      $processing = $editor instanceof EditorInterface ? $this->settingsResolver->forEditor($editor) : NULL;
      if ($processing !== NULL) {
        $client = $processing->toClientSettings();
        // Only formats the editor's upload accepts may be written: the same
        // image subtypes core's upload controller turns into extensions.
        $types = $format['editorSettings']['config']['image']['upload']['types'] ?? ['jpeg', 'png', 'gif'];
        $client['extensions'] = [];
        foreach (is_array($types) ? $types : [] as $type) {
          $client['extensions'] = array_merge($client['extensions'], match ((string) $type) {
            'jpeg' => ['jpg', 'jpeg'],
            default => [strtolower((string) $type)],
          });
        }
        // The size limit core's upload controller applies.
        $upload = $editor->getImageUploadSettings();
        $client['maxBytes'] = (int) (!empty($upload['max_size']) ? Bytes::toNumber((string) $upload['max_size']) : Environment::getUploadMaxSize());
        $settings['editor']['formats'][$format_id]['clientSideMedia'] = $client;
      }
    }
  }

  /**
   * Implements hook_library_info_alter().
   *
   * Loads the CKEditor 5 integration with CKEditor 5 itself, and only then.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The extension's libraries.
   * @param string $extension
   *   The extension.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension === 'ckeditor5' && isset($libraries['internal.drupal.ckeditor5'])) {
      $libraries['internal.drupal.ckeditor5']['dependencies'][] = 'client_side_media/editor';
    }
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): string {
    if ($route_name !== 'help.page.client_side_media') {
      return '';
    }
    $settings_url = Url::fromRoute('client_side_media.settings')->toString();
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Client-Side Media prepares images in the browser before they are uploaded: it scales them down to a maximum size, turns iPhone HEIC photos into JPEG, WebP or AVIF where the browser can decode them, rotates sideways photos upright and removes location and camera data. Uploads are smaller and faster, and the server rarely has to decode a large photo itself.') . '</p>';
    $output .= '<p>' . $this->t('When a browser cannot do the work, with scripts turned off, or for uploads through JSON:API, REST or CKEditor 5 sent without a browser, the original is uploaded and the server removes the same metadata from JPEG, PNG and WebP files. It also turns and resizes images, but only those small enough for its memory budget. The server cannot read HEIC, so there is no server fallback for it: a browser that cannot convert a HEIC photo refuses it with a message. Every upload is still checked by the server exactly as before.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Setting the defaults') . '</dt><dd>' . $this->t('The <a href=":url">Client-Side Media settings</a> apply to every image field, to Media Library uploads into image media types and to images uploaded through CKEditor 5. The page also shows what your current browser can do.', [':url' => $settings_url]) . '</dd>';
    $output .= '<dt>' . $this->t('Changing one field') . '</dt><dd>' . $this->t('Each image and file field’s settings form has a <em>Client-side image processing</em> section, where the field can use its own settings or opt out. File fields are only processed when set up there.') . '</dd>';
    $output .= '<dt>' . $this->t('Browser support') . '</dt><dd>' . $this->t('Resizing, rotation and metadata removal work in all current browsers. WebP output depends on the browser (Safari writes JPEG instead). AVIF output uses the browser’s video codecs, so it needs HTTPS and an AV1 encoder; where it cannot be written, the next format the field accepts is used. HEIC is converted by Safari with its own decoder, and by other browsers only over HTTPS where the operating system provides an HEVC decoder, such as macOS, or Windows with HEVC support. The settings page shows what the current browser can do.') . '</dd>';
    $output .= '</dl>';
    return $output;
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   Status report entries.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $defaults = $this->settingsResolver->defaults();
    $format = OutputFormat::tryFrom($defaults['format']) ?? OutputFormat::Original;
    $toolkit = $this->settingsResolver->toolkitExtensions();
    $issues = [];

    if ($format !== OutputFormat::Original && !array_intersect($format->extensions(), $toolkit)) {
      $issues[] = $this->t('The default output format is @format, but the image toolkit cannot read it, so image fields fall back to their original format.', ['@format' => $format->label()]);
    }
    $request = $this->requestStack->getCurrentRequest();
    if ($request !== NULL && !$request->isSecure() && ($format === OutputFormat::Avif || $defaults['convert_heic'])) {
      $issues[] = $this->t('This site was reached over HTTP. Browsers offer their video codecs only on HTTPS, so on HTTP images set to AVIF are saved as WebP or JPEG instead, and HEIC photos are converted only by Safari, which reads HEIC itself; other browsers refuse them with a message. Resizing and metadata removal still work.');
    }
    $unremoved = $this->state->get(ClientSideMediaGuardConstraintValidator::UNREMOVED_STATE);
    if (is_array($unremoved) && !empty($unremoved['count'])) {
      $issues[] = $this->formatPlural((int) $unremoved['count'],
        'One uploaded image was damaged in a way that stopped its location and camera data from being removed; it was stored as uploaded. The last was on @date.',
        '@count uploaded images were damaged in a way that stopped their location and camera data from being removed; they were stored as uploaded. The last was on @date.',
        ['@date' => $this->dateFormatter->format((int) ($unremoved['last'] ?? 0), 'short')],
      );
    }

    $requirement = [
      'title' => $this->t('Client-Side Media'),
      'value' => $this->settingsResolver->imageFieldsEnabled() ? $this->defaultsSummary() : $this->t('Image fields are not processed unless set up per field'),
      'severity' => RequirementSeverity::OK,
    ];
    if ($issues) {
      $requirement['severity'] = RequirementSeverity::Warning;
      $requirement['description'] = [
        '#theme' => 'item_list',
        '#items' => $issues,
      ];
    }
    return ['client_side_media' => $requirement];
  }

  /**
   * One sentence describing the site defaults.
   */
  private function defaultsSummary(): string {
    $defaults = $this->settingsResolver->defaults();
    $format = OutputFormat::tryFrom($defaults['format']) ?? OutputFormat::Original;
    return (string) $this->t('@dimensions, @format, quality @quality, @strip', [
      '@dimensions' => $this->settingsResolver->build($defaults)->maximumLabel(),
      '@format' => $format === OutputFormat::Original ? $this->t('original format') : $format->label(),
      '@quality' => $defaults['quality'],
      '@strip' => $defaults['strip_metadata'] ? $this->t('metadata removed') : $this->t('metadata kept'),
    ]);
  }

}
