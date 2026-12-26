<?php
use CRM_DonCorps_ExtensionUtil as E;

class CRM_DonCorps_BAO_InscriptionOcr extends CRM_DonCorps_DAO_InscriptionOcr {

  /**
   * Liste des statuts (pseudoconstant du champ « statut »).
   */
  public static function statuts(): array {
    return [
      'a_envoyer' => E::ts('En attente d\'envoi'),
      'envoye' => E::ts('En cours de lecture'),
      'a_valider' => E::ts('À valider'),
      'valide' => E::ts('Validé'),
      'rejete' => E::ts('Rejeté'),
      'erreur' => E::ts('Erreur'),
    ];
  }

  /**
   * Répertoire privé où sont gardés les PDF et les pages lues (hors de la racine web).
   */
  public static function repertoire(int $id = NULL): string {
    $base = Civi::paths()->getPath('[civicrm.private]/don_corps_ocr');
    $dir = $id ? "$base/$id" : $base;
    if (!is_dir($dir)) {
      CRM_Utils_File::createDir($dir);
      CRM_Utils_File::restrictAccess($base . DIRECTORY_SEPARATOR);
    }
    return $dir;
  }

  /**
   * Efface les fichiers d'une inscription (pages lues ; le PDF si $tout).
   */
  public static function nettoyer(int $id, bool $tout = FALSE): void {
    $dir = self::repertoire($id);
    foreach (glob("$dir/page-*.jpg") ?: [] as $f) {
      unlink($f);
    }
    if ($tout) {
      foreach (glob("$dir/*") ?: [] as $f) {
        unlink($f);
      }
      @rmdir($dir);
    }
  }

}
