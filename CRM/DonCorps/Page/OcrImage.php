<?php
/**
 * civicrm/don-corps/ocr/image?id=N&num=P : page scannée (recalée) pour la validation.
 * Les images sont dans le répertoire privé ; elles ne sont servies qu'aux utilisateurs
 * autorisés (permissions du menu).
 */
class CRM_DonCorps_Page_OcrImage extends CRM_Core_Page {

  public function run() {
    $id = CRM_Utils_Request::retrieve('id', 'Positive', $this, TRUE);
    // « num » et non « page » : sous WordPress, « page » est réservé (admin.php?page=CiviCRM)
    $page = CRM_Utils_Request::retrieve('num', 'Positive', $this, TRUE);
    $f = CRM_DonCorps_BAO_InscriptionOcr::repertoire($id) . "/page-$page.jpg";
    if (!is_file($f)) {
      CRM_Utils_System::sendResponse(new \GuzzleHttp\Psr7\Response(404, [], 'Page introuvable'));
    }
    CRM_Utils_System::sendResponse(new \GuzzleHttp\Psr7\Response(200, [
      'Content-Type' => 'image/jpeg',
      'Cache-Control' => 'private, max-age=600',
    ], file_get_contents($f)));
  }

}
