<?php
namespace Civi\DonCorps\Ocr;

/**
 * Levée à l'enregistrement quand « créer un nouveau contact » a été choisi alors que la
 * règle de dédoublonnage trouve des contacts existants : l'écran de validation les propose.
 */
class DoublonsException extends \CRM_Core_Exception {

  public array $doublons;

  public function __construct(array $doublons, array $mapping) {
    $this->doublons = $doublons;
    $noms = [];
    foreach (array_keys($doublons) as $sid) {
      $noms[] = $mapping['sections'][$sid]['libelle'] ?? $sid;
    }
    parent::__construct('Des contacts existants correspondent (règle de dédoublonnage) pour : '
      . implode(', ', $noms) . '. Choisissez de les mettre à jour, ou confirmez la création d\'un nouveau contact.');
  }

}
