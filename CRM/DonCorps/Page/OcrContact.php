<?php
/**
 * civicrm/don-corps/ocr/contact?cid=N&section=S : valeurs actuelles d'un contact existant,
 * pour les comparer aux valeurs lues (réponse JSON, appelée par js/ocr_valider.js).
 */
class CRM_DonCorps_Page_OcrContact extends CRM_Core_Page {

  public function run() {
    $cid = (int) CRM_Utils_Request::retrieve('cid', 'Positive', $this, TRUE);
    $sid = (string) CRM_Utils_Request::retrieve('section', 'String', $this, TRUE);
    $mapping = \Civi\DonCorps\Ocr\Correspondance::charger();
    CRM_Utils_JSON::output(\Civi\DonCorps\Ocr\Import::valeursBase($cid, $sid, $mapping));
  }

}
