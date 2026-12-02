<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\client_side_media\MetadataAudit;
use Drupal\client_side_media\OutputFormat;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for operators and deploy scripts.
 */
final class ClientSideMediaCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    private readonly SettingsResolver $settingsResolver,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MetadataAudit $audit,
    private readonly StreamWrapperManagerInterface $streamWrapperManager,
  ) {
    parent::__construct();
  }

  /**
   * Lists every file and image field and what happens to its uploads.
   *
   * @param array<string, mixed> $options
   *   Command options.
   */
  #[CLI\Command(name: 'client-side-media:fields', aliases: ['csm-fields'])]
  #[CLI\Help(description: 'Lists every file and image field and what happens to its uploads.')]
  #[CLI\FieldLabels(labels: [
    'field' => 'Field',
    'type' => 'Type',
    'mode' => 'Mode',
    'processed' => 'Processed',
    'max' => 'Maximum',
    'format' => 'Format',
    'quality' => 'Quality',
    'strip' => 'Strip metadata',
  ])]
  #[CLI\DefaultTableFields(fields: ['field', 'type', 'mode', 'processed', 'max', 'format', 'quality', 'strip'])]
  #[CLI\Usage(name: 'drush client-side-media:fields', description: 'Show a table of fields.')]
  #[CLI\Usage(name: 'drush csm-fields --format=json', description: 'The same, for a script.')]
  public function fields(array $options = ['format' => 'table']): RowsOfFields {
    $storage = $this->entityTypeManager->getStorage('field_config');
    $ids = $storage->getQuery()->condition('field_type', ['image', 'file'], 'IN')->sort('id')->execute();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $id => $field) {
      if (!$this->settingsResolver->isSupported($field)) {
        continue;
      }
      $settings = $this->settingsResolver->forField($field);
      $rows[$id] = [
        'field' => $id,
        'type' => $field->getType(),
        'mode' => $this->settingsResolver->mode($field),
        'processed' => $settings ? 'yes' : 'no',
        'max' => $settings ? (string) $settings->maximumLabel() : '',
        'format' => $settings ? ($settings->format === OutputFormat::Original ? 'original' : $settings->format->value) : '',
        'quality' => $settings ? (string) $settings->quality : '',
        'strip' => $settings ? ($settings->stripMetadata ? 'yes' : 'no') : '',
      ];
    }
    return new RowsOfFields($rows);
  }

  /**
   * Finds stored images that still carry location or other metadata.
   *
   * @param array<string, mixed> $options
   *   Command options.
   */
  #[CLI\Command(name: 'client-side-media:audit', aliases: ['csm-audit'])]
  #[CLI\Help(description: 'Finds stored JPEG, PNG and WebP files that still carry GPS or other metadata. With --strip it shows what would be cleaned; add --no-dry-run to clean them, without re-encoding. Files are only cleaned when every field using them removes metadata, unless --ignore-field-settings. Originals are copied to a backup directory first, and image style derivatives are flushed. Remote stream wrappers are skipped.')]
  #[CLI\Option(name: 'strip', description: 'Clean the files found: a dry run unless --no-dry-run is given.')]
  #[CLI\Option(name: 'dry-run', description: 'Show what would change without writing. On by default; --no-dry-run writes.')]
  #[CLI\Option(name: 'location-only', description: 'Only touch files with coordinates, and remove only those: EXIF GPS, and XMP GPS, latitude, longitude and altitude properties in any namespace (DJI drones included). Creator, rights and textual places such as photoshop:City and Iptc4xmpCore:Location are kept. This removes structured location data only: location names, and values that are exactly one coordinate in a listed notation (see the README); Camera Raw (crs) values are exempt, and coordinates written as free text in a caption stay. A full --strip is the guarantee.')]
  #[CLI\Option(name: 'ignore-field-settings', description: 'Clean files even when a field using them keeps metadata or is not processed, or nothing uses them.')]
  #[CLI\Option(name: 'backup-dir', description: 'Where to copy originals before cleaning: private:// or a directory outside the web root. Defaults to private://client_side_media/backups/<date>, so a site without private files must give one (or --no-backup). The copies keep their metadata; delete them once checked.')]
  #[CLI\Option(name: 'no-backup', description: 'Do not keep originals.')]
  #[CLI\Option(name: 'list', description: 'List each file with metadata and what happens to it, instead of totals.')]
  #[CLI\Option(name: 'limit', description: 'Stop after this many files; 0 for all.')]
  #[CLI\Option(name: 'batch-size', description: 'How many files to load at a time, from 1 to 1000.')]
  #[CLI\FieldLabels(labels: [
    'measure' => 'Measure',
    'count' => 'Files',
    'fid' => 'File ID',
    'uri' => 'URI',
    'action' => 'Action',
    'backup' => 'Backup',
  ])]
  #[CLI\DefaultTableFields(fields: ['measure', 'count', 'fid', 'uri', 'action'])]
  #[CLI\Usage(name: 'drush client-side-media:audit', description: 'Count stored images that carry metadata.')]
  #[CLI\Usage(name: 'drush csm-audit --strip --location-only --list', description: 'Show which images with a location would be cleaned, and how each is decided.')]
  #[CLI\Usage(name: 'drush csm-audit --strip --location-only --no-dry-run', description: 'Remove the location from those images, keeping originals in the backup directory.')]
  public function audit(
    array $options = [
      'strip' => FALSE,
      'dry-run' => TRUE,
      'location-only' => FALSE,
      'ignore-field-settings' => FALSE,
      'backup-dir' => self::REQ,
      'no-backup' => FALSE,
      'list' => FALSE,
      'limit' => 0,
      'batch-size' => 100,
      'format' => 'table',
    ],
  ): RowsOfFields {
    $write = (bool) $options['strip'] && !$options['dry-run'];
    $run = [
      'write' => FALSE,
      'location_only' => (bool) $options['location-only'],
      'ignore_field_settings' => (bool) $options['ignore-field-settings'],
      'backup_dir' => NULL,
      'limit' => (int) $options['limit'],
      'batch_size' => (int) $options['batch-size'],
    ];

    if ($write) {
      $backup_dir = NULL;
      if (!$options['no-backup']) {
        $backup_dir = is_string($options['backup-dir']) && $options['backup-dir'] !== ''
          ? $options['backup-dir']
          : ($this->streamWrapperManager->isValidScheme('private') ? 'private://client_side_media/backups/' . date('Ymd-His') : NULL);
        if ($backup_dir === NULL) {
          throw new \RuntimeException(dt('Private files are not set up, so there is no safe default place for the originals. Give --backup-dir with a directory outside the web root, set file_private_path in settings.php, or give --no-backup to discard the originals.'));
        }
        try {
          $this->audit->assertSafeBackupDirectory($backup_dir);
        }
        catch (\InvalidArgumentException $e) {
          throw new \RuntimeException($e->getMessage(), 0, $e);
        }
      }
      // A dry run first, so the confirmation can say how many files change.
      $preview = $this->audit->run($run);
      $count = $preview['counts']['cleaned'];
      if ($count === 0) {
        $this->logger()?->notice(dt('Nothing to clean.'));
        return $this->rows($preview, (bool) $options['list']);
      }
      $question = $backup_dir === NULL
        ? dt('Remove metadata from @count stored images in place, with no backup of the originals?', ['@count' => $count])
        : dt('Remove metadata from @count stored images in place? The originals are copied to @dir first.', [
          '@count' => $count,
          '@dir' => $backup_dir,
        ]);
      if (!$this->io()->confirm($question, FALSE)) {
        return new RowsOfFields([]);
      }
      $run['write'] = TRUE;
      $run['backup_dir'] = $backup_dir;
    }

    $result = $this->audit->run($run);
    if ($write && is_string($run['backup_dir']) && $result['counts']['cleaned'] > 0) {
      $this->logger()?->warning(dt('The originals are in @dir, with their metadata, GPS included. Delete them once you have checked the cleaned files.', ['@dir' => $run['backup_dir']]));
    }
    if (!$write && $options['strip']) {
      $this->logger()?->notice(dt('Dry run: nothing was changed. Add --no-dry-run to clean these files.'));
    }
    return $this->rows($result, (bool) $options['list']);
  }

  /**
   * Turns an audit result into output rows.
   *
   * @param array{counts: array<string, int>, files: list<array{fid: int, uri: string, action: string, backup: string}>} $result
   *   The audit result.
   * @param bool $list
   *   Whether to list files rather than totals.
   */
  private function rows(array $result, bool $list): RowsOfFields {
    if ($list) {
      return new RowsOfFields($result['files']);
    }
    $labels = [
      'scanned' => dt('Images scanned'),
      'location' => dt('Carrying a location'),
      'metadata' => dt('Carrying other metadata only'),
      'kept_by_field' => dt('Kept: a field using them keeps metadata or is not processed, or the use is unknown'),
      'unused' => dt('Kept: not used by any field'),
      'cleaned' => dt('Cleaned, or to be cleaned in a dry run'),
      'skipped' => dt('Skipped (remote, missing or too large)'),
      'failed' => dt('Could not be cleaned'),
    ];
    $rows = [];
    foreach ($result['counts'] as $key => $count) {
      $rows[$key] = ['measure' => $labels[$key] ?? $key, 'count' => $count];
    }
    return new RowsOfFields($rows);
  }

}
