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
  public static function repertoire(?int $id = NULL): string {
    $base = Civi::paths()->getPath('[civicrm.private]/don_corps_ocr');
    $dir = $id ? "$base/$id" : $base;
    if (!is_dir($dir)) {
      CRM_Utils_File::createDir($dir);
      CRM_Utils_File::restrictAccess($base . DIRECTORY_SEPARATOR);
    }
    return $dir;
  }

  /** Durée de conservation des inscriptions scannées après leur dépôt, en jours. */
  const JOURS_CONSERVATION = 30;

  /**
   * Marque une inscription comme rejetée : seule la ligne reste comme trace, sans les valeurs
   * lues, le PDF ni les pages.
   */
  public static function rejeter(int $id): void {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_inscription_ocr
      SET statut = 'rejete', resultat = NULL, nb_incertains = NULL, erreur = NULL, travail_id = NULL
      WHERE id = %1", [1 => [$id, 'Integer']]);
    self::nettoyer($id, TRUE);
  }

  /**
   * Efface les inscriptions déposées depuis plus de JOURS_CONSERVATION jours, quel que soit leur
   * statut : ligne, valeurs lues, PDF déposé et pages. Les contacts, et le PDF joint à leur fiche
   * à la validation (une copie), ne sont pas touchés. Efface aussi les valeurs lues des formulaires
   * rejetés avec une ancienne version. Appelée par la liste et par la tâche planifiée.
   * (Le serveur OCR, lui, purge ses travaux au bout de 7 jours.)
   */
  public static function purger(): void {
    $anciennes = CRM_Core_DAO::executeQuery("SELECT id FROM civicrm_inscription_ocr
      WHERE created_date < DATE_SUB(NOW(), INTERVAL %1 DAY)", [1 => [self::JOURS_CONSERVATION, 'Integer']]);
    $ids = [];
    while ($anciennes->fetch()) {
      $ids[] = (int) $anciennes->id;
    }
    foreach ($ids as $id) {
      CRM_Core_DAO::executeQuery("DELETE FROM civicrm_inscription_ocr WHERE id = %1", [1 => [$id, 'Integer']]);
      self::nettoyer($id, TRUE);
    }
    CRM_Core_DAO::executeQuery("UPDATE civicrm_inscription_ocr
      SET resultat = NULL, nb_incertains = NULL WHERE statut = 'rejete' AND resultat IS NOT NULL");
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
