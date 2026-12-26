<?php
use Civi\Api4\InscriptionOcr;
use CRM_DonCorps_ExtensionUtil as E;

/**
 * civicrm/don-corps/ocr : dépôt des PDF scannés et suivi de leur traitement.
 */
class CRM_DonCorps_Page_OcrDepot extends CRM_Core_Page {

  public function run() {
    CRM_Utils_System::setTitle(E::ts('Inscriptions scannées (OCR)'));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      $this->traiterEnvoi();
      CRM_Utils_System::redirect(CRM_Utils_System::url('civicrm/don-corps/ocr', 'reset=1'));
    }
    $this->assign('qfKey', CRM_Core_Key::get(self::class));
    $this->assign('urlDepot', CRM_Utils_System::url('civicrm/don-corps/ocr'));
    $this->assign('statuts', CRM_DonCorps_BAO_InscriptionOcr::statuts());

    $lignes = InscriptionOcr::get(FALSE)
      ->addSelect('id', 'statut', 'nom_fichier', 'modele', 'nb_incertains', 'erreur',
        'created_date', 'contact_id', 'contact_id.display_name', 'created_id.display_name')
      ->addClause('OR', ['statut', '!=', 'valide'], ['modified_date', '>', date('Y-m-d H:i:s', strtotime('-30 days'))])
      ->addOrderBy('id', 'DESC')
      ->setLimit(200)
      ->execute();
    $liste = [];
    foreach ($lignes as $l) {
      $l['url_valider'] = CRM_Utils_System::url('civicrm/don-corps/ocr/valider', "reset=1&id={$l['id']}");
      $l['url_contact'] = $l['contact_id']
        ? CRM_Utils_System::url('civicrm/contact/view', "reset=1&cid={$l['contact_id']}") : NULL;
      $liste[] = $l;
    }
    $this->assign('liste', $liste);
    $this->assign('nbAValider', count(array_filter($liste, fn($l) => $l['statut'] === 'a_valider')));
    $this->assign('configure', (bool) Civi::settings()->get('don_corps_ocr_url'));
    $this->assign('urlReglages', CRM_Utils_System::url('civicrm/admin/setting/don_corps_ocr', 'reset=1'));
    parent::run();
  }

  private function traiterEnvoi(): void {
    if (!CRM_Core_Key::validate(CRM_Utils_Request::retrieve('qfKey', 'String'), self::class)) {
      CRM_Core_Session::setStatus(E::ts('Formulaire expiré, recommencez.'), '', 'error');
      return;
    }
    $f = $_FILES['fichiers'] ?? NULL;
    if (!$f || !is_array($f['name'])) {
      CRM_Core_Session::setStatus(E::ts('Aucun fichier reçu.'), '', 'error');
      return;
    }
    $ok = 0;
    $refuses = [];
    foreach ($f['name'] as $i => $nom) {
      if ($f['error'][$i] !== UPLOAD_ERR_OK) {
        $refuses[] = $nom;
        continue;
      }
      $debut = (string) file_get_contents($f['tmp_name'][$i], FALSE, NULL, 0, 4);
      if ($debut !== '%PDF') {
        $refuses[] = $nom;
        continue;
      }
      $ins = InscriptionOcr::create(FALSE)->setValues([
        'statut' => 'a_envoyer',
        'nom_fichier' => CRM_Utils_File::makeFilenameWithUnicode(basename($nom)),
      ])->execute()->first();
      $dest = CRM_DonCorps_BAO_InscriptionOcr::repertoire($ins['id']) . '/document.pdf';
      if (!move_uploaded_file($f['tmp_name'][$i], $dest)) {
        InscriptionOcr::delete(FALSE)->addWhere('id', '=', $ins['id'])->execute();
        $refuses[] = $nom;
        continue;
      }
      InscriptionOcr::update(FALSE)->addWhere('id', '=', $ins['id'])->setValues(['chemin' => $dest])->execute();
      $ok++;
    }
    if ($ok) {
      CRM_Core_Session::setStatus(E::ts('%1 formulaire(s) mis en file d\'attente. La lecture se fait au prochain passage de la tâche planifiée.', [1 => $ok]), '', 'success');
    }
    if ($refuses) {
      CRM_Core_Session::setStatus(E::ts('Fichiers refusés (pas un PDF ou envoi échoué) : %1', [1 => implode(', ', $refuses)]), '', 'error');
    }
  }

}
