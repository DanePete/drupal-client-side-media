<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Form;

use Drupal\client_side_media\OutputFormat;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\field\FieldConfigInterface;

/**
 * The site-wide defaults, an overview of every field, and a browser check.
 */
final class SettingsForm extends ConfigFormBase {

  // FormBase uses this trait from 11.4 on; 11.3's ConfigFormBase::create()
  // passes only two services, so 11.3 needs the trait here.
  use AutowireTrait;

  /**
   * Creates the form.
   *
   * Services are protected and not readonly: the form can be cached, and
   * DependencySerializationTrait must be able to restore them.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SettingsResolver $settingsResolver,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'client_side_media_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   The configuration this form edits.
   */
  protected function getEditableConfigNames(): array {
    return ['client_side_media.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'client_side_media/settings';

    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Images are resized, converted and cleaned in the editor’s browser before they are uploaded, so large phone photos upload quickly and never reach the server with their location. Browsers that cannot do this upload the original, and the server applies the same limits and removes the same metadata.'),
    ];

    $form['image_fields'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Process uploads to image fields'),
      '#description' => $this->t('Applies to every image field and to Media Library uploads into image media, unless the field has settings of its own. File fields are only processed when a field is set up for it.'),
      '#config_target' => 'client_side_media.settings:image_fields',
    ];

    $form['editor_images'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Process images uploaded through CKEditor 5'),
      '#description' => $this->t('Images dragged or pasted into a CKEditor 5 text editor get the default settings below, within the editor’s own maximum dimensions.'),
      '#config_target' => 'client_side_media.settings:editor_images',
    ];

    $form['server'] = [
      '#type' => 'details',
      '#title' => $this->t('Server'),
      '#open' => FALSE,
    ];
    $form['server']['server_max_megapixels'] = [
      '#type' => 'number',
      '#title' => $this->t('Largest image the server turns upright or resizes'),
      '#min' => 0,
      '#max' => 1000,
      '#field_suffix' => $this->t('megapixels'),
      '#description' => $this->t('For uploads the browser did not process. Larger images, and any that would not fit in what is left of PHP’s memory limit (@limit), are kept at their original size and orientation; their metadata is still removed. 0 never decodes on the server.', ['@limit' => (string) ini_get('memory_limit')]),
      '#config_target' => 'client_side_media.settings:server_max_megapixels',
    ];

    $form['defaults'] = [
      '#type' => 'details',
      '#title' => $this->t('Default settings'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ] + FieldSettingsElement::settingsElements($this->settingsResolver->defaults());
    $targets = [
      'max_width' => ['dimensions', 'max_width'],
      'max_height' => ['dimensions', 'max_height'],
      'format' => ['format'],
      'quality' => ['quality'],
      'strip_metadata' => ['strip_metadata'],
      'convert_heic' => ['convert_heic'],
    ];
    foreach ($targets as $key => $path) {
      // ConfigFormBase fills in the value from the target.
      $parents = array_merge(['defaults'], $path);
      NestedArray::setValue($form, array_merge($parents, ['#config_target']), 'client_side_media.settings:defaults.' . $key);
      NestedArray::unsetValue($form, array_merge($parents, ['#default_value']));
    }
    $toolkit = $this->settingsResolver->toolkitExtensions();
    if (!in_array('avif', $toolkit, TRUE)) {
      $form['defaults']['format']['avif']['#description'] = $this->t('The image toolkit on this server cannot read AVIF, so image fields will fall back to another format.');
    }

    $form['browser'] = [
      '#type' => 'details',
      '#title' => $this->t('This browser'),
      '#open' => TRUE,
      '#description' => $this->t('What the browser you are using now can do. Results differ between browsers and operating systems.'),
    ];
    $form['browser']['report'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => $this->t('Checking needs JavaScript.'),
      '#attributes' => [
        'class' => ['client-side-media-capabilities'],
        'data-client-side-media-capabilities' => '',
        'role' => 'status',
      ],
    ];

    $form['fields'] = [
      '#type' => 'details',
      '#title' => $this->t('Fields'),
      '#open' => TRUE,
    ];
    $form['fields']['table'] = $this->fieldsTable();

    return parent::buildForm($form, $form_state);
  }

  /**
   * A table of every file and image field and what applies to it.
   *
   * @return array<string, mixed>
   *   A table render array.
   */
  protected function fieldsTable(): array {
    $storage = $this->entityTypeManager->getStorage('field_config');
    $ids = $storage->getQuery()
      ->condition('field_type', ['image', 'file'], 'IN')
      ->sort('id')
      ->execute();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $field) {
      if (!$this->settingsResolver->isSupported($field)) {
        continue;
      }
      $settings = $this->settingsResolver->forField($field);
      $mode = $this->settingsResolver->mode($field);
      $summary = $settings === NULL
        ? $this->t('Not processed')
        : $this->t('@dimensions, @format, quality @quality@strip', [
          '@dimensions' => $settings->maximumLabel(),
          '@format' => $settings->format === OutputFormat::Original ? $this->t('original format') : $settings->format->label(),
          '@quality' => $settings->quality,
          '@strip' => $settings->stripMetadata ? $this->t(', metadata removed') : '',
        ]);
      $route = 'entity.field_config.' . $field->getTargetEntityTypeId() . '_field_edit_form';
      $label = $field->getLabel() . ' (' . $field->getTargetEntityTypeId() . ': ' . $field->getTargetBundle() . ')';
      $edit = NULL;
      try {
        $url = Url::fromRoute($route, ['field_config' => $field->id()] + $this->bundleParameter($field));
        $edit = $url->access() ? ['data' => ['#type' => 'link', '#title' => $this->t('Edit'), '#url' => $url]] : NULL;
      }
      catch (\Throwable) {
        // Field UI is not installed or the entity type has no field UI.
      }
      $rows[] = [
        $label,
        $field->getType() === 'image' ? $this->t('Image') : $this->t('File'),
        match ($mode) {
          SettingsResolver::MODE_CUSTOM => $this->t('Own settings'),
          SettingsResolver::MODE_DISABLED => $this->t('Off'),
          default => $this->t('Site default'),
        },
        $summary,
        $edit ?? '',
      ];
    }
    return [
      '#type' => 'table',
      '#caption' => $this->t('File and image fields'),
      '#header' => [
        $this->t('Field'),
        $this->t('Type'),
        $this->t('Settings from'),
        $this->t('What happens to uploads'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('There are no file or image fields.'),
      '#cache' => ['tags' => ['config:field_config_list']],
    ];
  }

  /**
   * The bundle route parameter for a field's edit route.
   *
   * @return array<string, string>
   *   The parameter, or nothing when the entity type has no bundle entity.
   */
  protected function bundleParameter(FieldConfigInterface $field): array {
    $entity_type = $this->entityTypeManager->getDefinition($field->getTargetEntityTypeId(), FALSE);
    $bundle_key = $entity_type?->getBundleEntityType();
    $bundle = (string) $field->getTargetBundle();
    return $bundle_key ? [$bundle_key => $bundle] : ['bundle' => $bundle];
  }

}
