<?php
namespace Civi\DonCorps;

use CRM_DonCorps_ExtensionUtil as E;

/**
 * Champ « N° de pièce ou de corps » (Utilisation_du_corps.N_de_pi_ce_ou_de_corps).
 *
 * - Unique, quel que soit le mode de saisie (formulaire, Form Builder, import, API) et que la
 *   numérotation automatique soit active ou non.
 * - Compteur : un numéro déjà enregistré n'est jamais proposé de nouveau, même si sa fiche a été
 *   supprimée ou son numéro modifié.
 * - Le « format » est un numéro complet, ex. « 0000001 » ou « T-2026-001 » : le dernier groupe de
 *   chiffres augmente, le reste est conservé.
 *
 * Service enregistré automatiquement par le mixin scan-classes ; ses méthodes hook_* sont
 * appelées sans rien ajouter à don_corps.php.
 *
 * @service don_corps.numerotation
 */
class Numerotation extends \Civi\Core\Service\AutoService implements \Civi\Core\HookInterface {

  const GROUPE = 'Utilisation_du_corps';
  const CHAMP = 'N_de_pi_ce_ou_de_corps';
  const NOM_COMPLET = self::GROUPE . '.' . self::CHAMP;

  const REGLAGE_AUTO = 'doncorps_numerotation_auto';
  const REGLAGE_FORMAT = 'doncorps_numerotation_format';

  /** Plus haut numéro jamais enregistré, par série (interne, non affiché) : [série => numéro]. */
  const COMPTEUR = 'doncorps_numerotation_compteur';

  const FORMAT_INITIAL = '0000001';

  /** Au-delà de 18 chiffres, le nombre ne tient plus dans un entier PHP. */
  const CHIFFRES_MAX = 18;

  /**
   * Verrou MySQL : deux saisies simultanées ne peuvent pas prendre le même numéro.
   *
   * @var \Civi\Core\Lock\LockInterface|null
   */
  private static $verrou;

  public static function active(): bool {
    return (bool) \Civi::settings()->get(self::REGLAGE_AUTO);
  }

  // ---------------------------------------------------------------- Hooks

  public static function hook_civicrm_customPre($op, $groupID, $entityID, &$params): void {
    self::avantEcriture((string) $op, (int) $groupID, $params);
  }

  public static function hook_civicrm_custom($op, $groupID, $entityID, &$params): void {
    self::apresEcriture();
  }

  /** Formulaires de CiviCRM : l'erreur s'affiche à côté du champ. */
  public static function hook_civicrm_validateForm($formName, &$fields, &$files, &$form, &$errors): void {
    // recherche, configuration : le champ n'y est pas saisi
    if (!is_array($fields) || str_contains((string) $formName, 'Search')) {
      return;
    }
    $vus = [];
    foreach ($fields as $nom => $valeur) {
      if (!is_string($valeur) || !preg_match('/^custom_(\d+)(?:_(-?\d+))?$/', (string) $nom, $m)) {
        continue;
      }
      $champ = $champ ?? self::champ();
      if (!$champ || (int) $m[1] !== (int) $champ['id'] || trim($valeur) === '') {
        continue;
      }
      if (!isset($m[2])) {
        continue;   // profil : ligne inconnue ici, contrôle fait à l'enregistrement
      }
      $cle = self::cle($valeur);
      $erreur = isset($vus[$cle])
        ? E::ts('Le numéro « %1 » figure deux fois dans ce formulaire.', [1 => trim($valeur)])
        : self::erreurDoublon($valeur, max(0, (int) $m[2]));
      $vus[$cle] = TRUE;
      if ($erreur) {
        $errors[$nom] = $erreur;
      }
    }
  }

  /**
   * Form Builder : contrôle avant tout enregistrement, sinon le contact serait créé
   * avant que le numéro ne soit refusé.
   */
  public static function on_civi_afform_validate($event): void {
    // valeurs brutes : l'identifiant des lignes existantes y figure encore
    $valeurs = $event->getApiRequest()->getValues();
    $saisis = [];
    foreach ($event->getFormDataModel()->getEntities() as $nom => $entite) {
      foreach ($valeurs[$nom] ?? [] as $fiche) {
        $champs = $fiche['fields'] ?? [];
        if (($entite['type'] ?? '') === 'Custom_' . self::GROUPE) {
          $saisis[] = [$champs[self::CHAMP] ?? '', (int) ($champs['id'] ?? 0)];
        }
        elseif (isset($champs[self::NOM_COMPLET]) && ($champ = self::champ())) {
          $saisis[] = [$champs[self::NOM_COMPLET], self::ligneExistante($champ, ['entity_id' => $champs['id'] ?? 0])];
        }
        foreach ($fiche['joins']['Custom_' . self::GROUPE] ?? [] as $ligne) {
          $saisis[] = [$ligne[self::CHAMP] ?? '', (int) ($ligne['id'] ?? 0)];
        }
      }
    }
    $vus = [];
    foreach ($saisis as [$numero, $id]) {
      if (!is_scalar($numero) || trim((string) $numero) === '') {
        continue;
      }
      $numero = (string) $numero;
      $cle = self::cle($numero);
      $erreur = isset($vus[$cle])
        ? E::ts('Le numéro « %1 » figure deux fois dans ce formulaire.', [1 => trim($numero)])
        : self::erreurDoublon($numero, $id);
      $vus[$cle] = TRUE;
      if ($erreur) {
        method_exists($event, 'addError') ? $event->addError($erreur) : $event->setError($erreur);
      }
    }
  }

  /** Script qui propose le numéro suivant dans les formulaires. */
  public static function hook_civicrm_coreResourceList(&$list, $region): void {
    static $fait = FALSE;
    if ($fait || $region !== 'html-header' || !self::active() || !\CRM_Core_Permission::check('edit all contacts')) {
      return;
    }
    $champ = self::champ();
    if (!$champ) {
      return;
    }
    $fait = TRUE;
    \Civi::resources()
      ->addVars('donCorpsNumeroCorps', [
        'cle' => 'custom_' . $champ['id'],
        'nom' => self::NOM_COMPLET,
        'champ' => self::CHAMP,
        'url' => \CRM_Utils_System::url('civicrm/don-corps/numero', NULL, FALSE, NULL, FALSE),
        'note' => E::ts('numéro suivant proposé'),
      ])
      ->addScriptFile(E::LONG_NAME, 'js/numero_corps.js', 0, 'html-header');
  }

  // ------------------------------------------------------------- Écriture

  /**
   * Avant l'écriture d'une ligne : refuse un doublon, attribue le numéro s'il manque et met le
   * compteur à jour. Une exception annule l'enregistrement.
   */
  public static function avantEcriture(string $op, int $groupeId, &$champs): void {
    if (!in_array($op, ['create', 'edit'], TRUE) || !is_array($champs) || !$champs) {
      return;
    }
    $champ = self::champ();
    if (!$champ || (int) $champ['custom_group_id'] !== $groupeId) {
      return;
    }

    $premier = reset($champs);
    $cle = NULL;
    $numero = '';
    $autresVides = TRUE;
    foreach ($champs as $k => $ligne) {
      $valeur = is_scalar($ligne['value'] ?? NULL) ? trim((string) $ligne['value']) : (empty($ligne['value']) ? '' : '*');
      $valeur = $valeur === 'null' ? '' : $valeur;
      if ((int) ($ligne['custom_field_id'] ?? 0) === (int) $champ['id']) {
        $cle = $k;
        $numero = $valeur;
      }
      elseif ($valeur !== '') {
        $autresVides = FALSE;
      }
    }

    $ligneId = self::ligneExistante($champ, $premier);
    if ($ligneId) {
      if ($cle === NULL) {
        return;   // le numéro n'est pas modifié
      }
      $actuel = self::numeroDeLaLigne($champ, $ligneId);
      if ($numero === $actuel) {
        return;   // inchangé : une ancienne fiche en double ou sans numéro reste modifiable
      }
      if ($numero === '') {
        if (!empty($champ['is_required'])) {
          self::refuser(E::ts('Le N° de pièce ou de corps est obligatoire : il ne peut pas être effacé.'));
        }
      }
    }
    elseif ($numero === '') {
      if (empty($premier['is_multiple']) && $autresVides) {
        return;   // groupe à une seule ligne laissé entièrement vide : pas d'utilisation du corps
      }
      if (!self::active()) {
        if (!empty($champ['is_required'])) {
          self::refuser(E::ts('Le N° de pièce ou de corps est obligatoire.'));
        }
        return;
      }
    }

    self::verrouiller();
    try {
      // les numéros présents en base entrent dans le compteur avant toute modification
      $lignes = self::lignes(TRUE);
      $compteur = self::cumuler(self::lireCompteur(TRUE), $lignes);
      if ($numero === '' && !$ligneId) {
        $numero = self::calculer($lignes, $compteur);
        if ($cle !== NULL) {
          $champs[$cle]['value'] = $numero;
        }
        else {
          // champ non transmis : on l'ajoute
          $champs[] = [
            'custom_field_id' => $champ['id'],
            'column_name' => $champ['column_name'],
            'type' => 'String',
            'html_type' => $champ['html_type'],
            'serialize' => 0,
            'file_id' => NULL,
            'value' => $numero,
          ] + $premier;
        }
      }
      elseif ($numero !== '') {
        $erreur = self::erreurDoublon($numero, $ligneId, $lignes, $compteur);
        if ($erreur) {
          self::refuser($erreur);
        }
      }
      self::ecrireCompteur(self::cumuler($compteur, [['numero' => $numero]]));
    }
    catch (\Throwable $e) {
      self::apresEcriture();
      throw $e;
    }
  }

  /**
   * La ligne est écrite, on libère. Si une transaction est ouverte, CiviCRM reporte la
   * libération à sa fin.
   */
  public static function apresEcriture(): void {
    if (self::$verrou) {
      self::$verrou->release();
      self::$verrou = NULL;
    }
  }

  // -------------------------------------------------------------- Calculs

  /**
   * Prochain numéro, au format réglé.
   *
   * @param string[] $pris
   *   Numéros à sauter en plus de ceux de la base.
   */
  public static function prochain(array $pris = []): string {
    $lignes = self::lignes();
    foreach ($pris as $numero) {
      $lignes[] = ['numero' => $numero];
    }
    return self::calculer($lignes, self::lireCompteur());
  }

  /** Valeur proposée dans les réglages : plus haut numéro connu, ou 0000001. */
  public static function formatParDefaut(): string {
    return self::formatDeduit(self::lignes(), self::lireCompteur());
  }

  private static function formatDeduit(array $lignes, array $compteur): string {
    return self::plusHaute(array_column($lignes, 'numero'))
      ?? self::plusHaute(array_values($compteur))
      ?? self::FORMAT_INITIAL;
  }

  private static function calculer(array $lignes, array $compteur): string {
    $format = trim((string) \Civi::settings()->get(self::REGLAGE_FORMAT));
    if ($format === '') {
      $format = self::formatDeduit($lignes, $compteur);
    }
    $modele = self::decouper($format);
    if (!$modele) {
      self::refuser(E::ts('Numérotation automatique : le format « %1 » n\'est pas valide.', [1 => $format]));
    }
    // Le numéro réglé sert de premier numéro, sauf si la série est déjà arrivée là ou plus
    // loin. « 12 » et « 0000012 » comptent pour le même.
    $suivant = $modele['nombre'];
    $dernier = self::decouper(self::cumuler($compteur, $lignes)[$modele['serie']] ?? '');
    if ($dernier && $dernier['nombre'] >= $suivant) {
      $suivant = $dernier['nombre'] + 1;
    }
    return $modele['prefixe']
      . str_pad((string) $suivant, $modele['largeur'], '0', STR_PAD_LEFT)
      . $modele['suffixe'];
  }

  /**
   * Plus haut numéro. Si plusieurs formes coexistent (« 0000123 », « T-45 »),
   * on retient la plus fréquente, pour ignorer les saisies atypiques.
   */
  public static function plusHaute(array $valeurs): ?string {
    $formes = [];
    foreach ($valeurs as $valeur) {
      if (self::decouper($valeur)) {
        $formes[preg_replace('/\d+/', '#', mb_strtolower($valeur))][] = $valeur;
      }
    }
    if (!$formes) {
      return NULL;
    }
    uasort($formes, fn($a, $b) => count($b) <=> count($a));
    $candidats = reset($formes);
    usort($candidats, 'strnatcasecmp');
    return end($candidats);
  }

  /** Découpe « T-2026-001 » en préfixe « T-2026- », nombre 1, largeur 3. */
  public static function decouper(string $valeur): ?array {
    if (!preg_match('/^(.*?)(\d+)(\D*)$/us', trim($valeur), $m)) {
      return NULL;
    }
    if (strlen(ltrim($m[2], '0')) > self::CHIFFRES_MAX) {
      return NULL;
    }
    return [
      'prefixe' => $m[1],
      'nombre' => (int) $m[2],
      'largeur' => strlen($m[2]),
      'suffixe' => $m[3],
      'serie' => mb_strtolower($m[1] . '{n}' . $m[3]),
    ];
  }

  /** Ajoute des lignes au compteur : le maximum de chaque série ne peut qu'augmenter. */
  private static function cumuler(array $compteur, array $lignes): array {
    foreach ($lignes as $ligne) {
      $v = self::decouper((string) $ligne['numero']);
      if (!$v) {
        continue;
      }
      $connu = self::decouper($compteur[$v['serie']] ?? '');
      if (!$connu || $v['nombre'] > $connu['nombre']) {
        $compteur[$v['serie']] = trim((string) $ligne['numero']);
      }
    }
    return $compteur;
  }

  /** Message si une autre ligne porte déjà ce numéro (majuscules, espaces autour et zéros de tête ignorés). */
  private static function erreurDoublon(string $numero, int $sauf = 0, ?array $lignes = NULL, ?array $compteur = NULL): ?string {
    $lignes = $lignes ?? self::lignes();
    foreach ($lignes as $ligne) {
      if (self::cle($ligne['numero']) !== self::cle($numero)) {
        continue;
      }
      if ($sauf && (int) $ligne['id'] === $sauf) {
        return NULL;   // c'est son propre numéro, inchangé
      }
      $trouve = $ligne;
    }
    if (empty($trouve)) {
      return NULL;
    }
    $msg = $trouve['numero'] === trim($numero)
      ? E::ts('Le N° de pièce ou de corps « %1 » est déjà utilisé.', [1 => trim($numero)])
      : E::ts('Le N° de pièce ou de corps « %1 » est déjà utilisé, sous la forme « %2 ».', [1 => trim($numero), 2 => $trouve['numero']]);
    if (self::active()) {
      $msg .= ' ' . E::ts('Prochain numéro libre : %1.', [1 => self::calculer($lignes, $compteur ?? self::lireCompteur())]);
    }
    return $msg;
  }

  /** Deux numéros de même clé sont le même numéro : « 12 » = « 0000012 », « T-1 » = « t-001 ». */
  private static function cle(string $numero): string {
    $v = self::decouper($numero);
    return $v ? $v['serie'] . '|' . $v['nombre'] : mb_strtolower(trim($numero));
  }

  /** Numéros portés par plusieurs lignes, ex. « 12 = 0000012 (2) ». */
  private static function doublons(array $lignes): array {
    $n = $texte = [];
    foreach ($lignes as $ligne) {
      $cle = '=' . self::cle($ligne['numero']);
      $n[$cle] = ($n[$cle] ?? 0) + 1;
      $texte[$cle][$ligne['numero']] = $ligne['numero'];
    }
    $res = [];
    foreach (array_filter($n, fn($x) => $x > 1) as $cle => $x) {
      $res[] = implode(' = ', $texte[$cle]) . " ($x)";
    }
    return $res;
  }

  // ------------------------------------------------------ Page des réglages

  /**
   * Appelé par AideReglages : préremplit le format et renvoie les textes à afficher sous le champ.
   */
  public static function preparerReglages(\CRM_Core_Form $form): array {
    if (!self::champ()) {
      return ['alerte' => E::ts('Le champ %1 est introuvable sur ce site.', [1 => self::NOM_COMPLET])];
    }
    // relève les numéros présents, pour que le compteur les connaisse même s'ils sont supprimés ensuite
    self::verrouiller();
    try {
      $lignes = self::lignes();
      self::ecrireCompteur(self::cumuler(self::lireCompteur(), $lignes));
    }
    finally {
      self::apresEcriture();
    }
    if (trim((string) \Civi::settings()->get(self::REGLAGE_FORMAT)) === '') {
      $form->setDefaults([self::REGLAGE_FORMAT => self::formatParDefaut()]);
    }
    $textes = [];
    try {
      $textes['prochain'] = E::ts('Prochain numéro avec les réglages enregistrés : %1', [1 => self::prochain()]);
    }
    catch (\CRM_Core_Exception $e) {
      $textes['alerte'] = $e->getMessage();
    }
    $doublons = self::doublons($lignes);
    if ($doublons) {
      $textes['alerte'] = E::ts('Numéros déjà en double dans la base, à corriger à la main (nombre de fiches) : %1',
        [1 => implode(', ', array_slice($doublons, 0, 20)) . (count($doublons) > 20 ? '…' : '')]);
    }
    return $textes;
  }

  /** Le caractère obligatoire vu par l'API dépend du réglage : ses métadonnées sont en cache. */
  public static function reglageChange($ancien, $nouveau): void {
    if ((bool) $ancien !== (bool) $nouveau) {
      \Civi::cache('metadata')->clear();
    }
  }

  public static function validerAuto($valeur): bool {
    if ($valeur && !self::champ()) {
      throw new \CRM_Core_Exception(E::ts('Le champ %1 est introuvable.', [1 => self::NOM_COMPLET]));
    }
    return TRUE;
  }

  public static function validerFormat($valeur): bool {
    $valeur = trim((string) $valeur);
    if ($valeur !== '' && !self::decouper($valeur)) {
      throw new \CRM_Core_Exception(E::ts('Le format doit contenir un nombre (18 chiffres au plus), par exemple 0000001 ou T-2026-001.'));
    }
    return TRUE;
  }

  // --------------------------------------------------------------- Interne

  /** Le message est affiché tel quel par Form Builder et par les pages Ajax. */
  private static function refuser(string $message): void {
    throw new \CRM_Core_Exception($message, 0, ['validation' => $message, 'show_detailed_error' => TRUE]);
  }

  private static function champ(): ?array {
    return \CRM_Core_BAO_CustomField::getFieldByName(self::NOM_COMPLET);
  }

  /** Identifiant de la ligne modifiée, 0 pour une nouvelle ligne. */
  private static function ligneExistante(array $champ, array $premier): int {
    if (!empty($premier['id'])) {
      return (int) $premier['id'];
    }
    if (!empty($premier['is_multiple']) || empty($premier['entity_id'])) {
      return 0;
    }
    // groupe à une seule ligne : CiviCRM peut annoncer « create » alors que la ligne existe
    return (int) \CRM_Core_DAO::singleValueQuery("SELECT id FROM `{$champ['custom_group']['table_name']}` WHERE entity_id = %1",
      [1 => [(int) $premier['entity_id'], 'Integer']]);
  }

  private static function numeroDeLaLigne(array $champ, int $id): string {
    return trim((string) \CRM_Core_DAO::singleValueQuery(
      "SELECT `{$champ['column_name']}` FROM `{$champ['custom_group']['table_name']}` WHERE id = %1", [1 => [$id, 'Integer']]));
  }

  /**
   * Toutes les lignes numérotées. La lecture verrouillante voit les dernières lignes validées,
   * même si la transaction en cours a commencé avant.
   */
  private static function lignes(bool $verrouillante = FALSE): array {
    $champ = self::champ();
    if (!$champ) {
      return [];
    }
    $c = $champ['column_name'];
    $dao = \CRM_Core_DAO::executeQuery("SELECT id, `$c` AS numero FROM `{$champ['custom_group']['table_name']}`
      WHERE `$c` IS NOT NULL AND `$c` <> ''" . ($verrouillante ? ' LOCK IN SHARE MODE' : ''));
    $lignes = [];
    while ($dao->fetch()) {
      $lignes[] = ['id' => (int) $dao->id, 'numero' => trim($dao->numero)];
    }
    return $lignes;
  }

  /** Identifiant de la ligne du compteur dans civicrm_setting. */
  private static function idCompteur(bool $verrouillante = FALSE): int {
    $sql = 'SELECT MIN(id) FROM civicrm_setting WHERE name = %1';
    $p = [1 => [self::COMPTEUR, 'String']];
    $id = (int) \CRM_Core_DAO::singleValueQuery($sql, $p);
    return $id ?: ($verrouillante ? (int) \CRM_Core_DAO::singleValueQuery("$sql LOCK IN SHARE MODE", $p) : 0);
  }

  /** Lu directement en base : les réglages de CiviCRM sont mis en cache par chaque processus. */
  private static function lireCompteur(bool $verrouillante = FALSE): array {
    $id = self::idCompteur($verrouillante);
    if (!$id) {
      return [];
    }
    $v = \CRM_Core_DAO::singleValueQuery('SELECT value FROM civicrm_setting WHERE id = %1' . ($verrouillante ? ' FOR UPDATE' : ''),
      [1 => [$id, 'Integer']]);
    return (array) (\CRM_Utils_String::unserialize($v) ?: []);
  }

  /** À appeler sous verrou, avec un compteur issu de cumuler(). */
  private static function ecrireCompteur(array $compteur): void {
    $id = self::idCompteur(TRUE);
    if ($id) {
      \CRM_Core_DAO::executeQuery('UPDATE civicrm_setting SET value = %1 WHERE id = %2',
        [1 => [serialize($compteur), 'String'], 2 => [$id, 'Integer']]);
    }
    elseif ($compteur) {
      \CRM_Core_DAO::executeQuery('INSERT INTO civicrm_setting (name, value, domain_id, is_domain, created_date) VALUES (%1, %2, %3, 1, NOW())',
        [1 => [self::COMPTEUR, 'String'], 2 => [serialize($compteur), 'String'], 3 => [\CRM_Core_Config::domainID(), 'Integer']]);
    }
  }

  private static function verrouiller(): void {
    if (self::$verrou) {
      return;
    }
    $verrou = \Civi::lockManager()->create('data.doncorps.numerotation');
    if (!$verrou->acquire(15)) {
      self::refuser(E::ts('N° de pièce ou de corps : une autre saisie est en cours, veuillez réessayer.'));
    }
    self::$verrou = $verrou;
  }

}
