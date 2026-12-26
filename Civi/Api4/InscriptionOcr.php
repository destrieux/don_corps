<?php
namespace Civi\Api4;

/**
 * Inscriptions OCR : formulaires scannés en attente de lecture ou de validation.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class InscriptionOcr extends Generic\DAOEntity {

  public static function permissions(): array {
    return [
      'meta' => ['access CiviCRM'],
      'default' => [['access CiviCRM', 'edit all contacts']],
    ];
  }

}
