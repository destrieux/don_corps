<?php

use Civi\DonCorps\Prevision\Modele;
use CRM_DonCorps_ExtensionUtil as E;

/**
 * Page civicrm/don-corps/prevision : prévision des corps reçus et calendrier d'inscriptions.
 * Paramètres d'URL facultatifs : cible (230), debut_cible, lissage (0.2), annees_calage (8), annee_ref.
 */
class CRM_DonCorps_Page_Prevision extends CRM_Core_Page {

  public function run() {
    CRM_Utils_System::setTitle(E::ts('Prévision des dons du corps'));

    $options = ['cible' => CRM_Utils_Request::retrieveValue('cible', 'Positive', 230)];
    foreach (['debut_cible' => 'Positive', 'annee_ref' => 'Positive', 'annees_calage' => 'Positive', 'lissage' => 'Float'] as $p => $type) {
      $v = CRM_Utils_Request::retrieveValue($p, $type);
      if ($v !== NULL && $v !== '') {
        $options[$p] = $v;
      }
    }

    $this->assign('options', $options);
    $this->assign('erreur', NULL);
    $this->assign('defautDebutCible', (int) date('Y') + 2);
    // Sous WordPress l'URL porte ?page=CiviCRM&q=... : un formulaire GET les perdrait.
    $url = CRM_Utils_System::url('civicrm/don-corps/prevision', NULL, TRUE, NULL, FALSE);
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $caches);
    $this->assign('actionFormulaire', strtok($url, '?'));
    $this->assign('champsCaches', $caches);

    // La prévision porte sur le centre du labo de cette base (une base par labo).
    try {
      $centres = self::centres();
    }
    catch (Throwable $e) {
      $centres = [];
    }
    try {
      $labo = self::centreLabo();
    }
    catch (Throwable $e) {
      $labo = '';
    }
    // Réglage du centre du labo depuis la page (POST, administrateurs seulement).
    $peutRegler = CRM_Core_Permission::check('administer CiviCRM');
    $this->assign('peutRegler', $peutRegler);
    $this->assign('urlPage', $url);
    $this->assign('cleFormulaire', CRM_Core_Key::get(self::class));
    if ($peutRegler && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['centre_labo'])) {
      $nouveau = (string) $_POST['centre_labo'];
      if (!CRM_Core_Key::validate($_POST['cle'] ?? '', self::class)) {
        CRM_Core_Session::setStatus(E::ts('Formulaire expiré, recommencez.'), '', 'error');
      }
      elseif ($nouveau === '' || isset($centres[$nouveau])) {
        Civi::settings()->set('don_corps_centre_labo', $nouveau);
        CRM_Core_Session::setStatus($nouveau === ''
          ? E::ts('Centre du labo : détermination automatique.')
          : E::ts('Centre du labo enregistré : %1.', [1 => $centres[$nouveau]]), '', 'success');
      }
      CRM_Utils_System::redirect($url);
    }
    $this->assign('centreLaboRegle', (string) Civi::settings()->get('don_corps_centre_labo'));

    $this->assign('centres', $centres);
    if ($labo === '') {
      $this->assign('erreur', E::ts("Centre du labo inconnu : choisissez-le ci-dessus (groupe d'options « %1 »).", [1 => self::GROUPE_CENTRES]));
      return parent::run();
    }
    $centre = $labo;
    CRM_Utils_System::setTitle(E::ts('Prévision des dons du corps — %1', [1 => $centres[$centre] ?? $centre]));

    try {
      $lignes = self::donnees($centre);
      self::verifierLignes($lignes);
      $r = Modele::depuisLignes($lignes, $centre)->calculer($options + ['compter_autres' => TRUE]);
    }
    catch (Throwable $e) {
      Civi::log()->error('Prévision don du corps : ' . $e->getMessage(), ['exception' => $e]);
      $this->assign('erreur', sprintf('%s : %s (%s, ligne %d)', get_class($e), $e->getMessage(),
        basename($e->getFile()), $e->getLine()));
      return parent::run();
    }

    // Courbes (SVG généré côté serveur).
    $c = $r['courbes'];
    $this->assign('graphCorps', \Civi\DonCorps\Prevision\Graphique::lignes(
      E::ts('Corps reçus prévus par an'), $c['annees'], [
        ['nom' => E::ts('Avec le calendrier'), 'valeurs' => $c['avec_calendrier']],
        ['nom' => E::ts('%1 inscr./an fixes', [1 => $c['n_fixe']]), 'valeurs' => $c['rythme_fixe'], 'tirets' => TRUE],
        ['nom' => E::ts('Sans nouvelle inscription'), 'valeurs' => $c['sans_nouveaux']],
      ],
      ['nom' => E::ts('Objectif %1', [1 => round($r['cible'])]), 'valeur' => $r['cible'], 'position' => 'droite'],
      E::ts('Corps reçus par an')));
    $annees = array_slice($c['annees'], 1);
    $this->assign('graphInscriptions', \Civi\DonCorps\Prevision\Graphique::lignes(
      E::ts('Inscriptions à réaliser'), $annees, [
        ['nom' => E::ts('Calendrier'), 'valeurs' => array_slice($c['inscriptions_calendrier'], 1)],
      ],
      ['nom' => E::ts('Rythme durable %1', [1 => round($r['rythme_durable'])]), 'valeur' => $r['rythme_durable']],
      E::ts('Inscriptions par an')));

    // Calendrier : chaque année sur 25 ans, puis tous les 5 ans.
    $debut = $r['annee_en_cours']['annee'];
    $r['calendrier'] = array_values(array_filter($r['calendrier'],
      fn($c) => $c['annee'] <= $debut + 24 || ($c['annee'] <= $debut + 44 && $c['annee'] % 5 == 0)));

    $this->assign('r', $r);
    $n = $r['nouveaux_inscrits'];
    $this->assign('defautDebutCible', $debut + 2);
    $this->assign('pct', [
      'vie' => round(100 * $n['recus_vie']), 'a10' => round(100 * $n['recus_10_ans']),
      'a20' => round(100 * $n['recus_20_ans']), 'femmes' => round(100 * $n['part_femmes']),
    ]);
    $this->assign('ecartPct', $r['test']['ecart'] === NULL ? NULL : round(100 * $r['test']['ecart'], 1));
    return parent::run();
  }

  /** Paramètres passés à Stats::lignes($begin_inscriptions, $end, $centre, $age_limit). */
  const DEBUT_INSCRIPTIONS = 1950;
  const AGE_LIMITE = 110;
  const GROUPE_CENTRES = 'centre_de_don_20210419175120';

  /**
   * Centre du labo de cette base (une base par labo) : paramètre don_corps_centre_labo,
   * sinon le centre qui compte le plus de donateurs. La prévision porte sur ses inscrits,
   * plus les corps reçus d'inscrits d'autres centres.
   */
  public static function centreLabo(): string {
    $c = (string) Civi::settings()->get('don_corps_centre_labo');
    if ($c !== '') {
      return $c;
    }
    $plus = \Civi\Api4\Contact::get(FALSE)
      ->addSelect('Promesse_de_don.Centre_de_don:name', 'COUNT(id) AS n')
      ->addWhere('contact_sub_type', 'CONTAINS', 'Donateur')
      ->addWhere('Promesse_de_don.Centre_de_don', 'IS NOT EMPTY')
      ->addGroupBy('Promesse_de_don.Centre_de_don')
      ->addOrderBy('n', 'DESC')
      ->setLimit(1)
      ->execute()
      ->first();
    return (string) ($plus['Promesse_de_don.Centre_de_don:name'] ?? '');
  }

  /** Centres de don actifs : nom de l'option => libellé. */
  public static function centres(): array {
    return \Civi\Api4\OptionValue::get(FALSE)
      ->addSelect('name', 'label')
      ->addWhere('option_group_id:name', '=', self::GROUPE_CENTRES)
      ->addWhere('is_active', '=', TRUE)
      ->addOrderBy('weight')
      ->execute()
      ->column('label', 'name');
  }

  /**
   * Données des inscrits, une ligne par inscrit (voir Modele).
   * Les inscrits d'autres centres ont annee_inscription = 'NA' : le modèle compte à part leurs corps reçus.
   */
  public static function donnees(string $centre, ?int $fin = NULL): array {
    return \Civi\DonCorps\Contacts\Stats::lignes(self::DEBUT_INSCRIPTIONS, $fin ?? (int) date('Y'), $centre, self::AGE_LIMITE);
  }

  /** Arrête le calcul avec un message clair si Stats ne renvoie pas le format attendu. */
  private static function verifierLignes(array $lignes): void {
    if (!$lignes) {
      throw new RuntimeException('Stats n\'a renvoyé aucune ligne.');
    }
    $premiere = reset($lignes);
    if (!is_array($premiere)) {
      throw new RuntimeException('Stats renvoie des lignes de type ' . gettype($premiere) . ' au lieu de tableaux associatifs.');
    }
    $attendues = ['annee_inscription', 'age_a_inscription', 'genre', 'annee_deces', 'ann_annulation', 'devenir'];
    $manquantes = array_diff($attendues, array_keys($premiere));
    if ($manquantes) {
      throw new RuntimeException('Colonnes manquantes : ' . implode(', ', $manquantes)
        . '. Colonnes reçues : ' . implode(', ', array_keys($premiere)) . '.');
    }
  }

}
