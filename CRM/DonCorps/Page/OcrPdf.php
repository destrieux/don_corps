<?php
/**
 * civicrm/don-corps/ocr/pdf?fid=N : affiche dans le navigateur (et non en téléchargement) le PDF
 * joint à une activité lors de la validation d'une inscription scannée.
 * Seuls les fichiers rattachés à une activité sont servis.
 */
class CRM_DonCorps_Page_OcrPdf extends CRM_Core_Page {

  public function run() {
    $fid = (int) CRM_Utils_Request::retrieve('fid', 'Positive', $this, TRUE);
    $lien = CRM_Core_DAO::executeQuery(
      "SELECT f.uri, f.mime_type FROM civicrm_file f
         JOIN civicrm_entity_file ef ON ef.file_id = f.id AND ef.entity_table = 'civicrm_activity'
        WHERE f.id = %1 LIMIT 1", [1 => [$fid, 'Positive']]);
    if (!$lien->fetch() || $lien->mime_type !== 'application/pdf') {
      CRM_Utils_System::permissionDenied();
      CRM_Utils_System::civiExit();
    }
    $chemin = CRM_Core_Config::singleton()->customFileUploadDir . $lien->uri;
    if (!is_file($chemin)) {
      CRM_Core_Error::statusBounce('PDF introuvable.');
    }
    CRM_Utils_System::setHttpHeader('Content-Type', 'application/pdf');
    CRM_Utils_System::setHttpHeader('Content-Disposition', 'inline; filename="' . basename($lien->uri) . '"');
    CRM_Utils_System::setHttpHeader('Content-Length', (string) filesize($chemin));
    CRM_Utils_System::setHttpHeader('Cache-Control', 'private, no-store');
    readfile($chemin);
    CRM_Utils_System::civiExit();
  }

}
