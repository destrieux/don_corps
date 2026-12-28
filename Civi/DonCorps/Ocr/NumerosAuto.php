<?php
namespace Civi\DonCorps\Ocr;

use CRM_DonCorps_ExtensionUtil as E;

/**
 * Numéros attribués automatiquement sur la fiche du contact (ex. n° d'annulation, n° de
 * décès) : quand on clique dans le champ vide, le numéro suivant de l'année en cours est
 * proposé, au même format que les numéros de carte (réglage « Format des numéros »).
 * Champs concernés : réglage don_corps_numeros_auto (noms APIv4 séparés par des virgules).
 *
 * Enregistrée automatiquement par le mixin scan-classes (HookInterface).
 */
class NumerosAuto implements \Civi\Core\HookInterface {

  /**
   * Chargé sur toutes les pages CiviCRM (le script n'agit que sur les champs configurés) :
   * ainsi il est déjà présent quand un profil ou un formulaire s'ouvre dans une fenêtre
   * (chargement en Ajax, où les scripts ajoutés par buildForm ne sont pas toujours inclus).
   */
  public static function hook_civicrm_coreResourceList(&$list, $region): void {
    if ($region === 'html-header' && \CRM_Core_Permission::check('edit all contacts')) {
      self::ajouterScript();
    }
  }

  /** Champs numérotés : ["custom_12" => "Groupe.Champ", ...]. */
  public static function champs(): array {
    static $champs = NULL;
    if ($champs !== NULL) {
      return $champs;
    }
    $champs = [];
    $liste = array_filter(array_map('trim', explode(',', (string) \Civi::settings()->get('don_corps_numeros_auto'))));
    foreach ($liste as $nom) {
      if (!str_contains($nom, '.')) {
        continue;
      }
      [$groupe, $champ] = explode('.', $nom, 2);
      $id = \Civi\Api4\CustomField::get(FALSE)->addSelect('id')
        ->addWhere('custom_group_id:name', '=', $groupe)->addWhere('name', '=', $champ)
        ->execute()->first()['id'] ?? NULL;
      if ($id) {
        $champs["custom_$id"] = $nom;
      }
    }
    return $champs;
  }

  private static function ajouterScript(): void {
    static $fait = FALSE;
    $champs = self::champs();
    if ($fait || !$champs || !\Civi::settings()->get('don_corps_ocr_masque_carte')) {
      return;
    }
    $fait = TRUE;
    \Civi::resources()
      ->addVars('donCorpsNumeros', [
        'champs' => $champs,
        'url' => \CRM_Utils_System::url('civicrm/don-corps/numero', NULL, FALSE, NULL, FALSE),
        'note' => E::ts('numéro suivant de l\'année proposé'),
      ])
      ->addScriptFile(E::LONG_NAME, 'js/numeros_auto.js', 0, 'html-header');
  }

}
