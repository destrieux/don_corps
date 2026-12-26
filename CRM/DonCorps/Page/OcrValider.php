<?php
use Civi\Api4\InscriptionOcr;
use Civi\DonCorps\Ocr\Correspondance;
use Civi\DonCorps\Ocr\Import;
use CRM_DonCorps_ExtensionUtil as E;

/**
 * civicrm/don-corps/ocr/valider?id=N : vérification des valeurs lues, à côté de la page
 * scannée, choix des contacts existants, puis création des contacts et des relations.
 */
class CRM_DonCorps_Page_OcrValider extends CRM_Core_Page {

  public function run() {
    $id = CRM_Utils_Request::retrieve('id', 'Positive', $this, TRUE);
    $ins = InscriptionOcr::get(FALSE)->addWhere('id', '=', $id)->execute()->first();
    if (!$ins) {
      CRM_Core_Error::statusBounce(E::ts('Inscription introuvable.'));
    }
    $retour = CRM_Utils_System::url('civicrm/don-corps/ocr', 'reset=1');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      if (!CRM_Core_Key::validate(CRM_Utils_Request::retrieve('qfKey', 'String'), self::class . $id)) {
        CRM_Core_Session::setStatus(E::ts('Formulaire expiré, recommencez.'), '', 'error');
        CRM_Utils_System::redirect(CRM_Utils_System::url('civicrm/don-corps/ocr/valider', "reset=1&id=$id"));
      }
      $action = CRM_Utils_Request::retrieve('action_ocr', 'String');
      if ($action === 'rejeter') {
        InscriptionOcr::update(FALSE)->addWhere('id', '=', $id)->setValues(['statut' => 'rejete'])->execute();
        CRM_DonCorps_BAO_InscriptionOcr::nettoyer($id, TRUE);
        CRM_Core_Session::setStatus(E::ts('Formulaire rejeté et supprimé.'), '', 'success');
        CRM_Utils_System::redirect($retour);
      }
      if ($action === 'relancer') {
        InscriptionOcr::update(FALSE)->addWhere('id', '=', $id)
          ->setValues(['statut' => 'a_envoyer', 'travail_id' => NULL, 'erreur' => NULL])->execute();
        CRM_Core_Session::setStatus(E::ts('Formulaire remis en file d\'attente.'), '', 'success');
        CRM_Utils_System::redirect($retour);
      }
      if ($action === 'valider') {
        $donnees = json_decode((string) ($_POST['donnees'] ?? ''), TRUE) ?: [];
        try {
          $cid = Import::importer($id, $donnees['valeurs'] ?? [], $donnees['personnes'] ?? []);
          CRM_Core_Session::setStatus(E::ts('Donneur et personnes de confiance enregistrés.'), '', 'success');
          CRM_Utils_System::redirect(CRM_Utils_System::url('civicrm/contact/view', "reset=1&cid=$cid"));
        }
        catch (Throwable $e) {
          CRM_Core_Session::setStatus($e->getMessage(), E::ts('Enregistrement impossible'), 'error');
          // on réaffiche la page, avec les valeurs saisies
          $saisies = $donnees;
        }
      }
    }

    CRM_Utils_System::setTitle(E::ts('Valider le formulaire n°%1', [1 => $id]) . ' – ' . $ins['nom_fichier']);
    $this->assign('ins', $ins);
    $this->assign('statut', CRM_DonCorps_BAO_InscriptionOcr::statuts()[$ins['statut']] ?? $ins['statut']);
    $this->assign('qfKey', CRM_Core_Key::get(self::class . $id));
    $this->assign('urlAction', CRM_Utils_System::url('civicrm/don-corps/ocr/valider', "id=$id"));
    $this->assign('urlRetour', $retour);

    if ($ins['statut'] === 'a_valider') {
      $resultat = json_decode((string) $ins['resultat'], TRUE) ?: [];
      $mapping = Correspondance::charger();
      $sections = Correspondance::preparer($resultat, $mapping);
      $pages = [];
      foreach (glob(CRM_DonCorps_BAO_InscriptionOcr::repertoire($id) . '/page-*.jpg') ?: [] as $f) {
        $n = (int) preg_replace('/\D/', '', basename($f));
        $pages[$n] = CRM_Utils_System::url('civicrm/don-corps/ocr/image', "id=$id&num=$n", FALSE, NULL, FALSE);
      }
      ksort($pages);
      $doublons = Import::doublons($sections, $mapping);
      foreach ($doublons as &$liste) {
        foreach ($liste as &$c) {
          $c['url'] = CRM_Utils_System::url('civicrm/contact/view', "reset=1&cid={$c['id']}");
        }
      }
      Civi::resources()
        ->addVars('donCorpsOcr', [
          'sections' => array_values($sections),
          'pages' => $pages,
          'repere' => $resultat['_repere'] ?? ['largeur' => 1654, 'hauteur' => 2339],
          'doublons' => $doublons,
          'saisies' => $saisies ?? NULL,
          'formulaire' => $resultat['formulaire'] ?? NULL,
          'incertains' => $resultat['incertains'] ?? [],
        ])
        ->addScriptFile(E::LONG_NAME, 'js/ocr_valider.js')
        ->addStyleFile(E::LONG_NAME, 'css/ocr_valider.css');
    }
    parent::run();
  }

}
