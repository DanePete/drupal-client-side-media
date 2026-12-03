<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Plugin\Validation\Constraint;

use Drupal\client_side_media\Metadata\MetadataReport;
use Drupal\client_side_media\Metadata\MetadataStripper;
use Drupal\client_side_media\SettingsResolver;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Bytes;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Image\ImageInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\Plugin\Validation\Constraint\BaseFileConstraintValidator;
use Drupal\system\Plugin\ImageToolkit\GDToolkit;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validator for the ClientSideMediaGuard constraint.
 *
 * It runs on the uploaded file before core moves it into place, the same
 * moment core's FileImageDimensions validator resizes images, and it runs
 * before that validator so that rotation happens before any resize.
 *
 * It never costs more than core alone would for an image it cannot afford:
 * before any decode it reads the pixel count from the header and compares it
 * with the server budget (the configured megapixel cap, and what is left of
 * PHP's memory_limit). An image over budget is not rotated or resized; its
 * metadata is still removed without decoding, and the editor is told.
 */
final class ClientSideMediaGuardConstraintValidator extends BaseFileConstraintValidator implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * Files above this size are left alone rather than read into memory.
   *
   * Cleaning holds the file and about two copies, so this stays well under
   * common memory limits; what is left of memory_limit can lower it further.
   */
  public const MAX_BYTES = 64 * 1024 * 1024;

  /**
   * State key counting uploads stored with metadata that could not be removed.
   */
  public const UNREMOVED_STATE = 'client_side_media.unremoved';

  /**
   * How each EXIF orientation is undone: clockwise degrees, then a flip.
   *
   * Flips are 'h' (left to right) or 'v' (top to bottom). GD's own constants
   * are not used here, so the class loads on hosts without GD.
   */
  private const TRANSFORMS = [
    2 => [0, 'h'],
    3 => [180, ''],
    4 => [0, 'v'],
    5 => [90, 'h'],
    6 => [90, ''],
    7 => [90, 'v'],
    8 => [270, ''],
  ];

  public function __construct(
    protected MetadataStripper $stripper,
    protected ImageFactory $imageFactory,
    protected LoggerInterface $logger,
    protected SettingsResolver $settingsResolver,
    protected MessengerInterface $messenger,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(MetadataStripper::class),
      $container->get('image.factory'),
      $container->get('logger.channel.client_side_media'),
      $container->get(SettingsResolver::class),
      $container->get('messenger'),
      $container->get('state'),
      $container->get('datetime.time'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    $file = $this->assertValueIsFile($value);
    if (!$constraint instanceof ClientSideMediaGuardConstraint) {
      throw new UnexpectedTypeException($constraint, ClientSideMediaGuardConstraint::class);
    }
    // An upload already refused (too large, wrong type) gets core's message,
    // not a decode.
    if (count($this->context->getViolations()) > 0) {
      return;
    }
    if (!$constraint->stripMetadata && !$constraint->fixOrientation && !$constraint->maxWidth && !$constraint->maxHeight) {
      return;
    }

    $uri = $file->getFileUri();
    if ($uri === NULL || !is_file($uri) || !is_readable($uri)) {
      return;
    }
    // The format first, from the first bytes: a PDF or any other file this
    // does not handle is never read in full.
    $format = MetadataStripper::detectFormat((string) file_get_contents($uri, FALSE, NULL, 0, 64));
    if ($format === NULL) {
      return;
    }
    if (filesize($uri) > $this->byteBudget()) {
      // Too large to read safely. Never silently: a photo that would have
      // been cleaned is reported like one that could not be.
      if ($constraint->stripMetadata && in_array($format, ['jpeg', 'png', 'webp'], TRUE)) {
        $this->reportUnremoved((string) $this->t('The image file is too large for the server to remove its location and camera data, so it was stored as uploaded.'));
      }
      return;
    }
    $original = file_get_contents($uri);
    if ($original === FALSE || $original === '') {
      return;
    }
    $bytes = $original;
    $report = $this->stripper->inspect($bytes);
    $rewritten = FALSE;
    $geometry_done = FALSE;
    $keep_orientation = $report->orientation;

    // Rotation and resizing, in one toolkit pass, within the budget. An
    // animated image is never decoded: the toolkit would keep one frame.
    $size = $report->format !== NULL && !$report->animated ? @getimagesize($uri) : FALSE;
    if (is_array($size) && $size[0] > 0 && $size[1] > 0) {
      [$width, $height] = [(int) $size[0], (int) $size[1]];
      $upright = $report->orientation >= 5 ? [$height, $width] : [$width, $height];
      $target = self::fit($upright[0], $upright[1], $constraint->maxWidth, $constraint->maxHeight, $constraint->minWidth, $constraint->minHeight);
      // Core's toolkit ignores EXIF orientation, so a sideways JPEG makes
      // sideways derivatives. Other formats keep their tag unless they are
      // re-encoded anyway, which writes no tag and so must turn the pixels.
      $rotate = $constraint->fixOrientation && $report->format === 'jpeg' && $report->orientation > 1;
      if ($rotate || $target !== NULL) {
        if (!$this->withinBudget($width, $height)) {
          $this->logger->warning('An uploaded image of @width × @height pixels is over the server budget, so it was not turned upright or resized.', [
            '@width' => $width,
            '@height' => $height,
          ]);
          $this->messenger->addWarning($this->t('The image is too large for the server to turn upright or resize (@width × @height pixels), so it was kept at its original size.', [
            '@width' => $width,
            '@height' => $height,
          ]));
        }
        else {
          $left = $this->transform($uri, $report->orientation, $target);
          if ($left !== NULL) {
            // The toolkit wrote over the upload: it is written again below,
            // whichever result is kept.
            $rewritten = TRUE;
            clearstatcache(TRUE, $uri);
            $transformed = (string) file_get_contents($uri);
            $result = MetadataStripper::copyIccProfile($original, $transformed);
            if ($constraint->stripMetadata || $report->format !== 'jpeg') {
              // Removes the toolkit's own comment; keeps an orientation the
              // toolkit could not apply as a tag.
              $result = $this->stripper->strip($result, $left) ?? $result;
            }
            else {
              $result = MetadataStripper::copyJpegMetadata($original, $result, $left);
            }
            $max_bytes = $this->maxBytes($constraint);
            if ($max_bytes !== NULL && strlen($result) > $max_bytes) {
              // Core passed the upload at its own size; a larger result
              // would be stored past the field's limit or the user's
              // quota. The original is kept, cleaned below like an image
              // over the budget.
              $this->logger->warning('An uploaded image would have grown past the file size limit or the disk quota when turned upright or resized, so it was kept as it was.');
              $this->messenger->addWarning($this->t('The image could not be turned upright or resized without going over the maximum file size or your disk quota, so it was kept at its original size.'));
            }
            else {
              $bytes = $result;
              $geometry_done = TRUE;
            }
            if ($geometry_done && $target !== NULL) {
              $this->messenger->addStatus($this->t('The image was resized to fit within the maximum allowed dimensions. Its new size is @width × @height pixels.', [
                '@width' => $target[0],
                '@height' => $target[1],
              ]));
            }
          }
        }
      }
    }

    if ($constraint->stripMetadata && !$geometry_done) {
      if ($report->canStripLosslessly()) {
        $bytes = $this->stripper->strip($bytes, $keep_orientation) ?? $bytes;
      }
      elseif ($report->needsReencode()) {
        [$bytes, $rewritten] = $this->reencode($uri, $bytes, $report);
      }
      elseif (in_array($report->format, ['heif', 'avif'], TRUE) && $report->hasMetadata()) {
        // Never silently: a file field that accepts HEIC, an AVIF the
        // browser could not re-encode, or a HEIC photo renamed .jpg (which
        // passes an extension check) keeps its EXIF and XMP.
        $this->logger->warning('A @format image was stored with its location and camera data, which the server cannot remove from this format.', [
          '@format' => $report->format === 'avif' ? 'AVIF' : 'HEIC',
        ]);
        $name = ['@name' => (string) $file->getFilename()];
        $this->messenger->addWarning($report->format === 'avif'
          ? $this->t('@name is an AVIF image. The server cannot remove location and camera data from HEIC or AVIF images, so it was stored with them.', $name)
          : $this->t('@name is a HEIC image. The server cannot remove location and camera data from HEIC or AVIF images, so it was stored with them.', $name));
      }
    }

    if ($bytes !== $original || $rewritten) {
      if (file_put_contents($uri, $bytes) === FALSE) {
        $this->logger->error('Could not write the processed upload back to its temporary location.');
        return;
      }
      clearstatcache(TRUE, $uri);
    }
    $file->setSize(strlen($bytes));
  }

  /**
   * Re-encodes a file whose metadata section could not be walked.
   *
   * The toolkit writes a fresh file with no camera metadata at all. When that
   * is impossible (animated, over budget, undecodable), the upload is kept but
   * the editor is warned, the log says so, and the status report counts it.
   * The fresh file is kept even when it is larger than the field's size
   * limit, unlike a turn or resize: there is no other way to remove the
   * location, and keeping the original would store it.
   *
   * @param string $uri
   *   The upload.
   * @param string $bytes
   *   Its current contents.
   * @param \Drupal\client_side_media\Metadata\MetadataReport $report
   *   What the walk found.
   *
   * @return array{0: string, 1: bool}
   *   The contents to store, and whether the file on disk was rewritten.
   */
  private function reencode(string $uri, string $bytes, MetadataReport $report): array {
    $size = $report->animated ? FALSE : @getimagesize($uri);
    if (is_array($size) && $size[0] > 0 && $size[1] > 0 && $this->withinBudget((int) $size[0], (int) $size[1])) {
      $left = $this->transform($uri, $report->orientation, NULL, TRUE);
      if ($left !== NULL) {
        clearstatcache(TRUE, $uri);
        $saved = (string) file_get_contents($uri);
        $clean = $this->stripper->strip($saved, $left);
        if ($clean !== NULL) {
          return [$clean, TRUE];
        }
        // The toolkit wrote something this cannot walk either: put the
        // upload back as it was and report it below.
        file_put_contents($uri, $bytes);
      }
    }
    $this->reportUnremoved((string) $this->t('The image file is damaged in a way that stopped its location and camera data from being removed. It was stored as uploaded; consider uploading it again from the original.'));
    return [$bytes, FALSE];
  }

  /**
   * Reports an upload stored with metadata that should have been removed.
   *
   * The editor is warned, the log says why, and the status report counts it.
   *
   * @param string $message
   *   What the editor and the log are told.
   */
  private function reportUnremoved(string $message): void {
    $record = $this->state->get(self::UNREMOVED_STATE, ['count' => 0, 'last' => 0]);
    $this->state->set(self::UNREMOVED_STATE, [
      'count' => (int) ($record['count'] ?? 0) + 1,
      'last' => $this->time->getRequestTime(),
    ]);
    $this->logger->warning('An upload was stored with its metadata: @message', ['@message' => $message]);
    $this->messenger->addWarning($message);
  }

  /**
   * The largest a turned or resized result may be, or NULL for no limit.
   *
   * The field's file size limit, and what is left of the user's disk quota,
   * counted as core's FileSizeLimit counts it: the user's permanent files
   * plus this one.
   */
  private function maxBytes(ClientSideMediaGuardConstraint $constraint): ?int {
    $limits = [];
    if ($constraint->maxBytes > 0) {
      $limits[] = $constraint->maxBytes;
    }
    if ($constraint->userLimit > 0) {
      /** @var \Drupal\file\FileStorageInterface $storage */
      $storage = $this->entityTypeManager->getStorage('file');
      $limits[] = $constraint->userLimit - (int) $storage->spaceUsed((int) $this->currentUser->id());
    }
    return $limits === [] ? NULL : min($limits);
  }

  /**
   * The largest file the guard reads into memory.
   *
   * Cleaning holds the file and about two copies of it at once.
   */
  private function byteBudget(): int {
    $limit = trim((string) ini_get('memory_limit'));
    if ($limit === '' || $limit === '-1') {
      return self::MAX_BYTES;
    }
    $available = (int) Bytes::toNumber($limit) - memory_get_usage(TRUE);
    return max(0, min(self::MAX_BYTES, intdiv($available, 3)));
  }

  /**
   * Turns and scales an image in place with the image toolkit.
   *
   * @param string $uri
   *   The image.
   * @param int $orientation
   *   The EXIF orientation to undo, 1 to 8.
   * @param array{0: int, 1: int}|null $target
   *   The size to scale to, or NULL to keep the size.
   * @param bool $always
   *   Save even when there is nothing to turn or scale.
   *
   * @return int|null
   *   NULL when the file was not rewritten. Otherwise the orientation still
   *   to declare: 1 when the pixels were turned upright, or the original
   *   value when it needs a mirror this toolkit cannot do, so the caller keeps
   *   it as a tag.
   */
  private function transform(string $uri, int $orientation, ?array $target, bool $always = FALSE): ?int {
    $image = $this->imageFactory->get($uri);
    if (!$image->isValid()) {
      return NULL;
    }
    [$degrees, $flip] = self::TRANSFORMS[$orientation] ?? [0, ''];
    $left = 1;
    if ($flip !== '' && !$this->canFlip($image)) {
      [$degrees, $flip, $left] = [0, '', $orientation];
    }
    if (!$degrees && $flip === '' && $target === NULL && !$always) {
      return NULL;
    }
    if ($degrees && !$image->rotate($degrees)) {
      return NULL;
    }
    if ($flip !== '' && !$this->flip($image, $flip)) {
      return NULL;
    }
    if ($target !== NULL) {
      // A size computed on the upright picture; when the turn was not done,
      // the stored picture is still on its side.
      // Resized to exactly the computed size, the browser's own rounding;
      // scale() would let the rounder side win and come out a pixel short.
      $size = $left >= 5 ? [$target[1], $target[0]] : $target;
      if (!$image->resize($size[0], $size[1])) {
        return NULL;
      }
    }
    return $image->save() ? $left : NULL;
  }

  /**
   * Whether the image's toolkit can mirror it.
   */
  private function canFlip(ImageInterface $image): bool {
    return $image->getToolkit() instanceof GDToolkit && function_exists('imageflip');
  }

  /**
   * Mirrors an image; only the GD toolkit can.
   *
   * @param \Drupal\Core\Image\ImageInterface $image
   *   The image.
   * @param string $direction
   *   The direction: 'h' to mirror left to right, 'v' top to bottom.
   */
  private function flip(ImageInterface $image, string $direction): bool {
    $toolkit = $image->getToolkit();
    if (!$toolkit instanceof GDToolkit || !function_exists('imageflip')) {
      return FALSE;
    }
    $gd = $toolkit->getImage();
    return $gd instanceof \GdImage && imageflip($gd, $direction === 'h' ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
  }

  /**
   * Whether decoding an image of this size fits the server budget.
   *
   * Four bytes a pixel, twice: the decoded image and the turned or scaled
   * copy. Compared with the configured megapixel cap and with what is left of
   * memory_limit. GD may allocate outside PHP's own accounting, so the cap is
   * what protects a server with no memory_limit.
   */
  private function withinBudget(int $width, int $height): bool {
    $pixels = $width * $height;
    $cap = $this->settingsResolver->serverMaxPixels();
    if ($cap === 0 || $pixels > $cap) {
      return FALSE;
    }
    $limit = trim((string) ini_get('memory_limit'));
    if ($limit === '' || $limit === '-1') {
      return TRUE;
    }
    $available = Bytes::toNumber($limit) - memory_get_usage(TRUE);
    return $pixels * 4 * 2 <= $available;
  }

  /**
   * The size an image must be scaled to, or NULL when it fits.
   *
   * The same rule as the browser's targetSize(): within the maximum, never
   * below the field's minimum, never enlarged.
   *
   * @return array{0: int, 1: int}|null
   *   Width and height.
   */
  public static function fit(int $width, int $height, int $max_width, int $max_height, int $min_width = 0, int $min_height = 0): ?array {
    if ($width < 1 || $height < 1) {
      return NULL;
    }
    $scale = 1.0;
    if ($max_width > 0) {
      $scale = min($scale, $max_width / $width);
    }
    if ($max_height > 0) {
      $scale = min($scale, $max_height / $height);
    }
    if ($min_width > 0) {
      $scale = max($scale, $min_width / $width);
    }
    if ($min_height > 0) {
      $scale = max($scale, $min_height / $height);
    }
    if ($scale >= 1.0) {
      return NULL;
    }
    return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
  }

}
