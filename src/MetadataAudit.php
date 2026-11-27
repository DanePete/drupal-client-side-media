<?php

declare(strict_types=1);

namespace Drupal\client_side_media;

use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\Plugin\Validation\Constraint\ClientSideMediaGuardConstraintValidator;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Finds, and optionally removes, metadata in images already stored.
 *
 * Sites that existed before this module hold years of uploads with GPS
 * coordinates in them. This reads managed JPEG, PNG and WebP files in batches
 * of entity IDs, so memory stays flat however many files there are.
 *
 * It respects each file's fields: a file is only cleaned when every field
 * that uses it removes metadata (or, for images inside text, when CKEditor
 * uploads are processed). Files used by a field set to keep metadata or not
 * to process, used somewhere it cannot attribute, or not used at all, are
 * left alone unless the caller says to ignore field settings. Nothing is
 * written in a dry run, which is the default; otherwise each original is
 * copied to a backup directory first, with a manifest, and image style
 * derivatives of each changed file are flushed.
 */
final class MetadataAudit {

  /**
   * MIME types the audit reads.
   */
  public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

  /**
   * Image styles, loaded once per run for flushing derivatives.
   *
   * @var list<\Drupal\image\ImageStyleInterface>|null
   */
  private ?array $styles = NULL;

  /**
   * Entity types loaded in the current batch, to clear from memory.
   *
   * @var array<string, true>
   */
  private array $touched = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MetadataStripper $stripper,
    private readonly FileSystemInterface $fileSystem,
    #[Autowire(service: 'file.usage')]
    private readonly FileUsageInterface $fileUsage,
    private readonly SettingsResolver $settingsResolver,
    #[Autowire(service: 'logger.channel.client_side_media')]
    private readonly LoggerInterface $logger,
    private readonly StreamWrapperManagerInterface $streamWrapperManager,
    #[Autowire(param: 'app.root')]
    private readonly string $appRoot,
  ) {}

  /**
   * Refuses a backup directory that visitors could reach.
   *
   * Backups hold the originals with every bit of metadata being removed, GPS
   * included, so they may only go to private files or to a directory on this
   * server outside the web root: never public files, the temporary
   * directory, or a remote scheme.
   *
   * @param string $directory
   *   The directory.
   *
   * @throws \InvalidArgumentException
   *   When it is not safe.
   */
  public function assertSafeBackupDirectory(string $directory): void {
    $scheme = StreamWrapperManager::getScheme($directory);
    if ($scheme !== FALSE) {
      if ($scheme !== 'private') {
        throw new \InvalidArgumentException(sprintf('Backups keep the original metadata, GPS included, so they cannot go in %s://. Use private:// or a directory outside the web root.', $scheme));
      }
      if (!$this->streamWrapperManager->isValidScheme('private')) {
        throw new \InvalidArgumentException('Private files are not set up, so private:// cannot hold the backups.');
      }
      return;
    }
    if (!preg_match('#^([a-zA-Z]:)?[/\\\\]#', $directory)) {
      throw new \InvalidArgumentException('A backup directory without a scheme must be an absolute path.');
    }
    // The nearest part of the path that exists says where it really is.
    $existing = $directory;
    while (!file_exists($existing) && dirname($existing) !== $existing) {
      $existing = dirname($existing);
    }
    $real = realpath($existing);
    $root = realpath($this->appRoot);
    if ($real === FALSE || ($root !== FALSE && ($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR)))) {
      throw new \InvalidArgumentException('Backups keep the original metadata, GPS included, so they cannot go inside the web root.');
    }
  }

  /**
   * Runs the audit.
   *
   * @param array{write?: bool, location_only?: bool, ignore_field_settings?: bool, backup_dir?: string|null, limit?: int, batch_size?: int} $options
   *   Options:
   *   - write: clean files; otherwise a dry run that changes nothing.
   *   - location_only: only consider files with a location, and remove only
   *     the location (GPS in EXIF, XMP that records a location), keeping
   *     creator and rights data.
   *   - ignore_field_settings: clean files whatever their fields say.
   *   - backup_dir: where originals are copied before they are changed; NULL
   *     for no backup. It must be private files or a directory outside the
   *     web root (see assertSafeBackupDirectory()), and its copies still hold
   *     the original metadata, so they should be deleted once checked.
   *   - limit: stop after this many files; 0 for all.
   *   - batch_size: how many file entities to load at a time.
   *
   * @return array{counts: array{scanned: int, location: int, metadata: int, kept_by_field: int, unused: int, cleaned: int, skipped: int, failed: int}, files: list<array{fid: int, uri: string, action: string, backup: string}>}
   *   Counts, and one row per file that has metadata. 'cleaned' counts files
   *   changed, or that would be changed in a dry run.
   */
  public function run(array $options = []): array {
    $options += [
      'write' => FALSE,
      'location_only' => FALSE,
      'ignore_field_settings' => FALSE,
      'backup_dir' => NULL,
      'limit' => 0,
      'batch_size' => 100,
    ];
    $counts = [
      'scanned' => 0,
      'location' => 0,
      'metadata' => 0,
      'kept_by_field' => 0,
      'unused' => 0,
      'cleaned' => 0,
      'skipped' => 0,
      'failed' => 0,
    ];
    $files = [];
    $manifest = [];
    $batch_size = max(1, min(1000, (int) $options['batch_size']));
    $limit = max(0, (int) $options['limit']);
    $backup_dir = $options['write'] && is_string($options['backup_dir']) && $options['backup_dir'] !== '' ? rtrim($options['backup_dir'], '/') : NULL;
    if ($backup_dir !== NULL) {
      $this->assertSafeBackupDirectory($backup_dir);
    }
    if ($backup_dir !== NULL && !$this->fileSystem->prepareDirectory($backup_dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new \RuntimeException(sprintf('The backup directory %s cannot be written to.', $backup_dir));
    }

    $storage = $this->entityTypeManager->getStorage('file');
    $last = 0;
    do {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('fid', $last, '>')
        ->condition('filemime', self::TYPES, 'IN')
        ->sort('fid')
        ->range(0, $batch_size)
        ->execute();
      /** @var \Drupal\file\FileInterface $file */
      foreach ($storage->loadMultiple($ids) as $file) {
        if ($limit > 0 && $counts['scanned'] >= $limit) {
          break 2;
        }
        $counts['scanned']++;
        $row = $this->auditFile($file, $options, $backup_dir, $counts);
        if ($row !== NULL) {
          $files[] = $row;
          if ($row['action'] === 'cleaned') {
            $manifest[] = $row;
          }
        }
      }
      $last = $ids ? (int) max($ids) : $last;
      // Keep memory flat on large sites.
      $storage->resetCache(array_values($ids));
      foreach (array_keys($this->touched) as $entity_type_id) {
        $this->entityTypeManager->getStorage($entity_type_id)->resetCache();
      }
      $this->touched = [];
    } while ($ids);

    if ($options['write']) {
      if ($backup_dir !== NULL && $manifest !== []) {
        $lines = ["fid,uri,backup"];
        foreach ($manifest as $row) {
          $lines[] = sprintf('%d,"%s","%s"', $row['fid'], str_replace('"', '""', $row['uri']), str_replace('"', '""', $row['backup']));
        }
        $this->fileSystem->saveData(implode("\n", $lines) . "\n", $backup_dir . '/manifest.csv', FileExists::Rename);
      }
      $this->logger->notice('Metadata audit cleaned @cleaned of @scanned stored images; @failed could not be cleaned.', [
        '@cleaned' => $counts['cleaned'],
        '@scanned' => $counts['scanned'],
        '@failed' => $counts['failed'],
      ]);
    }
    return ['counts' => $counts, 'files' => $files];
  }

  /**
   * Inspects, and optionally cleans, one stored file.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param array{write: bool, location_only: bool, ignore_field_settings: bool, backup_dir: string|null, limit: int, batch_size: int} $options
   *   The run's options.
   * @param string|null $backup_dir
   *   Where to copy originals, or NULL.
   * @param array{scanned: int, location: int, metadata: int, kept_by_field: int, unused: int, cleaned: int, skipped: int, failed: int} $counts
   *   Running totals.
   *
   * @return array{fid: int, uri: string, action: string, backup: string}|null
   *   A row for the report, or NULL when the file has nothing to remove.
   */
  private function auditFile(FileInterface $file, array $options, ?string $backup_dir, array &$counts): ?array {
    $uri = (string) $file->getFileUri();
    $real = $this->fileSystem->realpath($uri);
    if (!$real || !is_file($real) || !is_readable($real) || filesize($real) > ClientSideMediaGuardConstraintValidator::MAX_BYTES) {
      $counts['skipped']++;
      return NULL;
    }
    $bytes = file_get_contents($real);
    if ($bytes === FALSE) {
      $counts['skipped']++;
      return NULL;
    }
    $report = $this->stripper->inspect($bytes);
    if (!$report->hasMetadata()) {
      return NULL;
    }
    $report->hasLocation() ? $counts['location']++ : $counts['metadata']++;
    if ($options['location_only'] && !$report->hasLocation()) {
      return NULL;
    }
    $row = ['fid' => (int) $file->id(), 'uri' => $uri, 'action' => '', 'backup' => ''];

    if (!$options['ignore_field_settings']) {
      $policy = $this->policy($file);
      if ($policy !== 'strip') {
        $counts[$policy === 'unused' ? 'unused' : 'kept_by_field']++;
        $row['action'] = $policy === 'unused' ? 'not used' : 'kept by field setting';
        return $row;
      }
    }

    $clean = $this->stripper->strip($bytes, $report->orientation, $options['location_only']);
    if ($clean === NULL || $clean === $bytes || @getimagesizefromstring($clean) === FALSE) {
      $counts['failed']++;
      $row['action'] = 'could not be cleaned';
      return $row;
    }
    if (!$options['write']) {
      $counts['cleaned']++;
      $row['action'] = 'would be cleaned';
      return $row;
    }

    try {
      if ($backup_dir !== NULL) {
        $row['backup'] = $this->fileSystem->copy($uri, $backup_dir . '/' . $file->id() . '-' . basename($uri), FileExists::Rename);
      }
      // Written through the file system service: a temporary file moved into
      // place, with the site's file permissions.
      $this->fileSystem->saveData($clean, $uri, FileExists::Replace);
    }
    catch (\Throwable $e) {
      $this->logger->error('Metadata audit could not write file @fid: @message', [
        '@fid' => $file->id(),
        '@message' => $e->getMessage(),
      ]);
      $counts['failed']++;
      $row['action'] = 'could not be cleaned';
      return $row;
    }
    foreach ($this->imageStyles() as $style) {
      $style->flush($uri);
    }
    $file->setSize(strlen($clean));
    $file->save();
    $counts['cleaned']++;
    $row['action'] = 'cleaned';
    return $row;
  }

  /**
   * Decides from a file's usages whether it may be cleaned.
   *
   * @return string
   *   'strip' when every usage allows it, 'keep' when any does not or cannot
   *   be attributed to a field, 'unused' when nothing uses the file.
   */
  private function policy(FileInterface $file): string {
    $usages = $this->fileUsage->listUsage($file);
    if ($usages === []) {
      return 'unused';
    }
    $decision = 'keep';
    foreach ($usages as $module => $types) {
      foreach ($types as $entity_type_id => $ids) {
        foreach (array_keys($ids) as $id) {
          if ($module === 'editor') {
            // An image inside text: CKEditor's policy.
            if (!$this->settingsResolver->editorImagesEnabled() || !$this->settingsResolver->defaults()['strip_metadata']) {
              return 'keep';
            }
            $decision = 'strip';
            continue;
          }
          if (!$this->entityTypeManager->hasDefinition((string) $entity_type_id)) {
            return 'keep';
          }
          $this->touched[(string) $entity_type_id] = TRUE;
          $entity = $this->entityTypeManager->getStorage((string) $entity_type_id)->load($id);
          if (!$entity instanceof FieldableEntityInterface) {
            return 'keep';
          }
          $attributed = FALSE;
          foreach ($entity->getFieldDefinitions() as $field) {
            if (!$this->settingsResolver->isSupported($field)) {
              continue;
            }
            foreach ($entity->get($field->getName()) as $item) {
              if ((int) $item->get('target_id')->getValue() !== (int) $file->id()) {
                continue;
              }
              $settings = $this->settingsResolver->forField($field);
              if ($settings === NULL || !$settings->stripMetadata) {
                return 'keep';
              }
              $attributed = TRUE;
            }
          }
          if (!$attributed) {
            // Used in a way this cannot read (an old revision, another
            // module): leave it alone.
            return 'keep';
          }
          $decision = 'strip';
        }
      }
    }
    return $decision;
  }

  /**
   * The site's image styles.
   *
   * @return list<\Drupal\image\ImageStyleInterface>
   *   The styles.
   */
  private function imageStyles(): array {
    if ($this->styles === NULL) {
      $this->styles = [];
      if ($this->entityTypeManager->hasDefinition('image_style')) {
        /** @var list<\Drupal\image\ImageStyleInterface> $styles */
        $styles = array_values($this->entityTypeManager->getStorage('image_style')->loadMultiple());
        $this->styles = $styles;
      }
    }
    return $this->styles;
  }

}
