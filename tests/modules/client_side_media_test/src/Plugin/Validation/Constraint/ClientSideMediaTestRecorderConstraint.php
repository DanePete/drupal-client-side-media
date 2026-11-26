<?php

declare(strict_types=1);

namespace Drupal\client_side_media_test\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Records each upload as received, before other validators change it.
 */
#[Constraint(
  id: 'ClientSideMediaTestRecorder',
  label: new TranslatableMarkup('Upload recorder', [], ['context' => 'Validation']),
  type: 'file'
)]
class ClientSideMediaTestRecorderConstraint extends SymfonyConstraint {}
