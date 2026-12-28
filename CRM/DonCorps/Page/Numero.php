<?php
/**
 * civicrm/don-corps/numero?champ=Groupe.Champ : prochain numéro de l'année en cours pour ce
 * champ, au format des numéros de carte (réponse JSON, appelée par js/numeros_auto.js).
 */
class CRM_DonCorps_Page_Numero extends CRM_Core_Page {

  public function run() {
    $champ = (string) CRM_Utils_Request::retrieve('champ', 'String', $this, TRUE);
    if (!in_array($champ, \Civi\DonCorps\Ocr\NumerosAuto::champs(), TRUE)) {
      CRM_Utils_JSON::output(['erreur' => 'champ non autorisé']);
    }
    $masque = (string) Civi::settings()->get('don_corps_ocr_masque_carte');
    CRM_Utils_JSON::output(['numero' => \Civi\DonCorps\Ocr\Numerotation::prochain($masque, $champ)]);
  }

}
