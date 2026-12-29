<?php
namespace Civi\DonCorps\Ocr;

use CRM_DonCorps_ExtensionUtil as E;

/**
 * Case « Utiliser l'OCR » des réglages (don_corps_ocr_actif) : active ou désactive
 * la tâche planifiée « Lecture OCR des inscriptions » et l'entrée de menu
 * « Inscriptions scannées OCR » du menu ContactsDDC, et ouvre ou ferme le tunnel SSH.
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
    if (!self::ecrireEtatTunnel($actif)) {
      \CRM_Core_Session::setStatus(E::ts('Le fichier %1 n\'a pas pu être écrit : le tunnel SSH ne suivra pas la case « Utiliser l\'OCR ».',
        [1 => htmlspecialchars(self::fichierEtatTunnel())]), E::ts('Tunnel SSH'), 'error');
    }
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

  /**
   * Fichier lu par serveur-ocr/tunnel/ocr-tunnel.sh. PHP n'a pas le droit d'arrêter un service
   * du système : il écrit l'état voulu, et le script du tunnel l'applique en quelques secondes.
   */
  public static function fichierEtatTunnel(): string {
    return \Civi::paths()->getPath('[civicrm.private]/don_corps_ocr') . DIRECTORY_SEPARATOR . 'tunnel.etat';
  }

  public static function ecrireEtatTunnel(bool $actif): bool {
    \CRM_DonCorps_BAO_InscriptionOcr::repertoire();   // crée le dossier privé s'il manque
    $fichier = self::fichierEtatTunnel();
    $etat = $actif ? "actif\n" : "arret\n";
    if (is_file($fichier) && @file_get_contents($fichier) === $etat) {
      return TRUE;
    }
    return @file_put_contents($fichier, $etat, LOCK_EX) !== FALSE;
  }

  /** Arrête une page de l'OCR quand il est désactivé. */
  public static function exiger(): void {
    if (!self::actif()) {
      \CRM_Core_Error::statusBounce(E::ts('La lecture OCR des inscriptions est désactivée (Administrer > Réglages extension don du corps, case « Utiliser l\'OCR »).'),
        \CRM_Utils_System::url('civicrm/dashboard', 'reset=1'));
    }
  }

}
