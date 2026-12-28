<?php
/**
 * civicrm/don-corps/ocr/adresse?rue=..&cp=..&ville=.. : vérifie une adresse corrigée
 * pendant la validation (réponse JSON, appelée par js/ocr_valider.js).
 */
class CRM_DonCorps_Page_OcrAdresse extends CRM_Core_Page {

  public function run() {
    $rue = (string) CRM_Utils_Request::retrieve('rue', 'String');
    $cp = (string) CRM_Utils_Request::retrieve('cp', 'String');
    $ville = (string) CRM_Utils_Request::retrieve('ville', 'String');
    CRM_Utils_JSON::output(\Civi\DonCorps\Ocr\Adresse::verifier($rue, $cp, $ville));
  }

}
