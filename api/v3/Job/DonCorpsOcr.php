<?php
/**
 * Job.don_corps_ocr : tâche planifiée d'envoi des PDF au service OCR et de récupération
 * des résultats. Déclarée dans managed/Job_DonCorpsOcr.mgd.php.
 */
function _civicrm_api3_job_don_corps_ocr_spec(&$spec) {
}

function civicrm_api3_job_don_corps_ocr($params) {
  if (!\Civi\DonCorps\Ocr\Activation::actif()) {
    return civicrm_api3_create_success(['message' => 'OCR désactivé dans les réglages'], $params, 'Job', 'don_corps_ocr');
  }
  CRM_DonCorps_BAO_InscriptionOcr::purger();
  try {
    $bilan = \Civi\DonCorps\Ocr\Traitement::executer();
  }
  catch (\Throwable $e) {
    throw new CRM_Core_Exception('OCR : ' . $e->getMessage());
  }
  return civicrm_api3_create_success($bilan, $params, 'Job', 'don_corps_ocr');
}
