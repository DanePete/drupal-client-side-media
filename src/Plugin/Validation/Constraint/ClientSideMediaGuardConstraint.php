<?php

declare(strict_types=1);

namespace Drupal\client_side_media\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Applies the field's image policy on the server to uploads it guards.
 *
 * The browser does this work when it can, but nothing the browser sends is
 * trusted: a request from a browser without support, with scripts turned off,
 * from an API client, or crafted by hand gets the same treatment here. Like
 * core's FileImageDimensions constraint, it changes the uploaded file in
 * place. It never adds a violation, and it only decodes an image when the
 * pixel count, read from the header, fits the server's memory budget.
 */
#[Constraint(
  id: 'ClientSideMediaGuard',
  label: new TranslatableMarkup('Image metadata guard', [], ['context' => 'Validation']),
  type: 'file'
)]
class ClientSideMediaGuardConstraint extends SymfonyConstraint {

  /**
   * Whether to remove EXIF, GPS, XMP, IPTC and comments.
   */
  public bool $stripMetadata = TRUE;

  /**
   * Whether to rotate JPEGs to match their EXIF orientation.
   *
   * Core's image toolkit ignores EXIF orientation, so image style derivatives
   * of a sideways-tagged phone photo come out sideways. Rotating the pixels
   * fixes that, at the cost of one re-encode by the toolkit. An image that is
   * resized is always turned upright, since the toolkit writes no tag.
   */
  public bool $fixOrientation = TRUE;

  /**
   * The largest width the image may have, in pixels; 0 for no limit.
   */
  public int $maxWidth = 0;

  /**
   * The largest height the image may have, in pixels; 0 for no limit.
   */
  public int $maxHeight = 0;

  /**
   * The field's minimum width, which resizing never goes below.
   */
  public int $minWidth = 0;

  /**
   * The field's minimum height, which resizing never goes below.
   */
  public int $minHeight = 0;

  /**
   * The field's largest file size in bytes; 0 for no limit.
   *
   * A turn or resize never makes the file larger than this.
   * Core checks the size of the upload before this runs, and the toolkit
   * can write a larger file than it was given.
   */
  public int $maxBytes = 0;

  /**
   * The user's disk quota in bytes, as core's FileSizeLimit has it; 0 for none.
   *
   * A turn or resize never takes the user's files past it.
   */
  public int $userLimit = 0;

  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    ?bool $stripMetadata = NULL,
    ?bool $fixOrientation = NULL,
    ?int $maxWidth = NULL,
    ?int $maxHeight = NULL,
    ?int $minWidth = NULL,
    ?int $minHeight = NULL,
    ?int $maxBytes = NULL,
    ?int $userLimit = NULL,
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
    $this->stripMetadata = $stripMetadata ?? $this->stripMetadata;
    $this->fixOrientation = $fixOrientation ?? $this->fixOrientation;
    $this->maxWidth = max(0, $maxWidth ?? $this->maxWidth);
    $this->maxHeight = max(0, $maxHeight ?? $this->maxHeight);
    $this->minWidth = max(0, $minWidth ?? $this->minWidth);
    $this->minHeight = max(0, $minHeight ?? $this->minHeight);
    $this->maxBytes = max(0, $maxBytes ?? $this->maxBytes);
    $this->userLimit = max(0, $userLimit ?? $this->userLimit);
  }

}
