<?php
namespace Civi\DonCorps\Ocr;

use CRM_DonCorps_ExtensionUtil as E;

/**
 * Case « Utiliser l'OCR » des réglages (don_corps_ocr_actif) : active ou désactive
 * la tâche planifiée « Lecture OCR des inscriptions » et l'entrée de menu
 * « Inscriptions scannées OCR » du menu ContactsDDC.
 */
class Activation {

  /** Entrée de menu du site (Contacts DDC). */
  const MENU_NOM = 'Inscriptions scannées OCR';
  const MENU_PARENT = 'ContactsDDC';

  public static function actif(): bool {
    return (bool) \Civi::settings()->get('don_corps_ocr_actif');
  }

  /**
   * Appelé par CiviCRM quand le réglage change (clé on_change du réglage).
   */
  public static function appliquer($ancien, $nouveau, $meta = NULL, $domaine = NULL): void {
    $actif = (bool) $nouveau;
    \Civi\Api4\Job::update(FALSE)
      ->addWhere('api_entity', '=', 'Job')
      ->addWhere('api_action', '=', 'don_corps_ocr')
      ->addValue('is_active', $actif)
      ->execute();

    // seule l'entrée « Inscriptions scannées OCR » du menu ContactsDDC est concernée ;
    // celle déclarée par l'extension (don_corps_ocr) n'est pas modifiée
    \Civi\Api4\Navigation::update(FALSE)
      ->addWhere('name', '=', self::MENU_NOM)
      ->addWhere('parent_id.name', '=', self::MENU_PARENT)
      ->addValue('is_active', $actif)
      ->execute();
    \CRM_Core_BAO_Navigation::resetNavigation();
  }

  /** Arrête une page de l'OCR quand il est désactivé. */
  public static function exiger(): void {
    if (!self::actif()) {
      \CRM_Core_Error::statusBounce(E::ts('La lecture OCR des inscriptions est désactivée (Administrer > Réglages de la lecture OCR, case « Utiliser l\'OCR »).'),
        \CRM_Utils_System::url('civicrm/dashboard', 'reset=1'));
    }
  }

}
