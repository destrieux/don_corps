<?php
/**
 * civicrm/don-corps/numero?champ=Groupe.Champ : prochain numéro pour ce champ (réponse JSON).
 * - N° de pièce ou de corps : réglage « Format / premier numéro » (js/numero_corps.js) ;
 * - autres champs : numéro suivant de l'année, au format des numéros de carte (js/numeros_auto.js).
 */
class CRM_DonCorps_Page_Numero extends CRM_Core_Page {

  public function run() {
    $champ = (string) CRM_Utils_Request::retrieve('champ', 'String', $this, TRUE);
    if ($champ === \Civi\DonCorps\Numerotation::NOM_COMPLET) {
      $this->numeroCorps();
      return;
    }
    if (!in_array($champ, \Civi\DonCorps\Ocr\NumerosAuto::champs(), TRUE)) {
      CRM_Utils_JSON::output(['erreur' => 'champ non autorisé']);
    }
    $masque = (string) Civi::settings()->get('don_corps_ocr_masque_carte');
    CRM_Utils_JSON::output(['numero' => \Civi\DonCorps\Ocr\Numerotation::prochain($masque, $champ)]);
  }

  /** « pris » : numéros déjà affichés dans le formulaire mais pas encore enregistrés. */
  private function numeroCorps(): void {
    if (!\Civi\DonCorps\Numerotation::active()) {
      CRM_Utils_JSON::output(['erreur' => 'numérotation automatique désactivée']);
    }
    $pris = array_filter((array) ($_GET['pris'] ?? []), 'is_string');
    try {
      CRM_Utils_JSON::output(['numero' => \Civi\DonCorps\Numerotation::prochain($pris)]);
    }
    catch (CRM_Core_Exception $e) {
      CRM_Utils_JSON::output(['erreur' => $e->getMessage()]);
    }
  }

}
