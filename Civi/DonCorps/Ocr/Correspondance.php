<?php
namespace Civi\DonCorps\Ocr;

/**
 * Lecture du fichier de correspondance (mapping_ocr.json) et préparation des champs
 * affichés à la validation à partir du résultat OCR.
 */
class Correspondance {

  public static function charger(): array {
    $chemin = (string) \Civi::settings()->get('don_corps_ocr_correspondance');
    if (!$chemin) {
      $chemin = \CRM_DonCorps_ExtensionUtil::path('mapping_ocr.json');
    }
    $donnees = json_decode((string) @file_get_contents($chemin), TRUE);
    if (!is_array($donnees) || empty($donnees['sections'])) {
      throw new \CRM_Core_Exception("Fichier de correspondance illisible : $chemin");
    }
    return $donnees;
  }

  /** Une cible non encore renseignée dans le fichier de correspondance. */
  public static function aCompleter(?string $cible): bool {
    return $cible === NULL || $cible === '' || str_starts_with($cible, 'A_COMPLETER');
  }

  /**
   * Champs à afficher, section par section, avec la valeur lue, les alertes et la zone
   * du scan correspondante.
   */
  public static function preparer(array $resultat, array $mapping): array {
    $incertains = array_flip($resultat['incertains'] ?? []);
    $verifs = $resultat['verifications'] ?? [];
    $zones = $resultat['_zones'] ?? [];
    $sections = [];
    foreach ($mapping['sections'] as $sid => $sec) {
      $presente = empty($sec['si']) || !empty($resultat[$sec['si']]);
      $champs = [];
      foreach ($sec['champs'] as $i => $ch) {
        if (!empty($ch['suit'])) {
          continue;                       // champ déduit d'un autre (ex. civilité <- genre)
        }
        $ocr = $ch['ocr'];
        $brut = $resultat[$ocr] ?? NULL;
        $c = [
          'cle' => "$sid|$i",
          'libelle' => $ch['libelle'] ?? $ch['cible'],
          'cible' => $ch['cible'],
          'non_enregistre' => self::aCompleter($ch['cible']),
          'type' => $ch['type'] ?? (isset($ch['choix']) ? 'choix' : 'texte'),
          'incertain' => isset($incertains[$ocr]) || isset($incertains[$ch['zone'] ?? '']),
          'notes' => self::notes($verifs[$ocr] ?? NULL),
          'zone' => $zones[$ch['zone'] ?? $ocr] ?? NULL,
        ];
        if (isset($ch['choix'])) {
          $c['options'] = [];
          foreach ($ch['choix'] as $cleChoix => $valeurCivi) {
            $c['options'][] = ['valeur' => (string) $cleChoix, 'libelle' => self::libelleChoix($cleChoix, $ocr)];
          }
          $c['valeur'] = is_bool($brut) ? ($brut ? 'true' : 'false') : (string) ($brut ?? '');
        }
        else {
          $c['valeur'] = is_scalar($brut) ? (string) $brut : '';
          if ($c['type'] === 'date' && self::estVide($c['valeur'], $ch)) {
            $c['valeur'] = '';
          }
          if ($c['type'] === 'date' && $c['valeur'] !== '' && !str_contains($c['valeur'], '??')) {
            [$d, $n, $ok] = self::normaliserDate($c['valeur']);
            $c['valeur'] = $d;
            $c['notes'] = array_merge($c['notes'], $n);
            if (!$ok || $n) {
              $c['incertain'] = $c['incertain'] || !$ok || (bool) preg_grep('/complétée/', $n);
            }
          }
        }
        if (!empty($ch['verification']) && isset($verifs[$ch['verification']])) {
          $v = $verifs[$ch['verification']];
          $c['notes'] = array_merge($c['notes'], self::notes($v));
          if (empty($v['sur'])) {
            $c['incertain'] = TRUE;
          }
        }
        if (!empty($ch['masque_carte']) && $c['valeur'] !== '') {
          $masque = (string) \Civi::settings()->get('don_corps_ocr_masque_carte');
          if ($masque && !preg_match(self::regexMasque($masque), $c['valeur'])) {
            $c['incertain'] = TRUE;
            $c['notes'][] = "ne suit pas le format attendu $masque";
          }
        }
        $c['notes'] = array_values(array_unique($c['notes']));
        $champs[] = $c;
      }
      $sections[$sid] = [
        'id' => $sid,
        'libelle' => $sec['libelle'] ?? $sid,
        'presente' => $presente,
        'relation' => $sec['relation'] ?? NULL,
        'champs' => $champs,
      ];
    }
    return $sections;
  }

  /**
   * Date au format JJ/MM/AAAA (même règle que le service OCR) : séparateurs remplacés par /,
   * jour et mois sur 2 chiffres, année sur 2 chiffres complétée (20AA si ce n'est pas dans
   * le futur, sinon 19AA). Renvoie [date, notes, valide].
   */
  public static function normaliserDate(string $v): array {
    $v = trim($v);
    if (!preg_match('#^(\d{1,2})\s*[/.\- ]\s*(\d{1,2})\s*[/.\- ]\s*(\d{4}|\d{2})$#', $v, $m)
      && !preg_match('#^(\d{2})(\d{2})(\d{4}|\d{2})$#', $v, $m)) {
      return [$v, ["date non reconnue : $v"], FALSE];
    }
    [, $j, $mo, $a] = $m;
    $notes = [];
    if (strlen($a) === 2) {
      $siecle = (2000 + (int) $a) <= (int) date('Y') ? 2000 : 1900;
      $notes[] = "année complétée : $a -> " . ($siecle + (int) $a) . ', à vérifier';
      $a = (string) ($siecle + (int) $a);
    }
    $date = sprintf('%02d/%02d/%s', $j, $mo, $a);
    if (!checkdate((int) $mo, (int) $j, (int) $a)) {
      return [$date, array_merge($notes, ["date impossible : $date"]), FALSE];
    }
    return [$date, $notes, TRUE];
  }

  /** '37#AAAA-NNNNN' -> '/^37\\#\\d{4}\\-\\d{5}$/' (A et N = un chiffre, le reste est fixe). */
  public static function regexMasque(string $masque): string {
    $r = '';
    foreach (preg_split('//u', $masque, -1, PREG_SPLIT_NO_EMPTY) as $c) {
      $r .= ($c === 'A' || $c === 'N') ? '\\d' : preg_quote($c, '/');
    }
    return '/^' . $r . '$/u';
  }

  /**
   * Champs vides pour lesquels le fichier de correspondance prévoit une proposition :
   * « aujourdhui » (date du jour) ou « numero_carte » (numéro suivant de l'année en cours).
   */
  public static function proposer(array &$sections, array $mapping): void {
    foreach ($sections as $sid => &$sec) {
      foreach ($sec['champs'] as &$c) {
        // La ligne du fichier de correspondance se retrouve par la clé « section|n° de ligne » :
        // la position dans $sec['champs'] ne suffit pas, les champs déduits (« suit ») n'y figurent pas.
        $i = (int) substr($c['cle'], strrpos($c['cle'], '|') + 1);
        $ch = $mapping['sections'][$sid]['champs'][$i] ?? [];
        if (empty($ch['proposer']) || !self::estVide($c['valeur'], $ch)) {
          continue;
        }
        $v = NULL;
        if ($ch['proposer'] === 'aujourdhui') {
          $v = date('d/m/Y');
          $c['notes'][] = 'non rempli : date du jour proposée';
        }
        elseif ($ch['proposer'] === 'numero_carte' && !self::aCompleter($ch['cible'])) {
          $masque = (string) \Civi::settings()->get('don_corps_ocr_masque_carte');
          $v = $masque ? Numerotation::prochain($masque, $ch['cible']) : NULL;
          $c['notes'][] = $v ? 'non rempli : numéro suivant de l\'année ' . date('Y') . ' proposé'
            : 'non rempli : aucun numéro n\'a pu être proposé (format des réglages ?)';
        }
        elseif (in_array($ch['proposer'], ['organisme', 'organisme_complement2'], TRUE)) {
          // organisme par défaut du site (Administrer > Organisation) : nom, ou complément
          // d'adresse 2 de son adresse principale (où est indiqué le responsable)
          $org = self::organismeParDefaut();
          $v = $ch['proposer'] === 'organisme' ? ($org['organization_name'] ?? NULL)
            : ($org['address_primary.supplemental_address_2'] ?? NULL);
          $v = $v ?: NULL;
          $c['notes'][] = $v ? 'non rempli : valeur de l\'organisme par défaut proposée'
            : 'non rempli : rien à proposer (organisme par défaut ou son complément d\'adresse 2 vide)';
        }
        if ($v !== NULL) {
          $c['valeur'] = $v;
          $c['propose'] = TRUE;
          $c['incertain'] = TRUE;       // à confirmer par la personne qui valide
        }
      }
    }
  }

  /** Organisme par défaut du site (contact du domaine). */
  public static function organismeParDefaut(): array {
    static $org = NULL;
    if ($org === NULL) {
      $cid = \Civi\Api4\Domain::get(FALSE)->addSelect('contact_id')
        ->addWhere('id', '=', \CRM_Core_Config::domainID())->execute()->first()['contact_id'] ?? NULL;
      $org = $cid ? (\Civi\Api4\Contact::get(FALSE)
        ->addSelect('organization_name', 'display_name', 'address_primary.supplemental_address_2')
        ->addWhere('id', '=', $cid)->execute()->first() ?: []) : [];
    }
    return $org;
  }

  /**
   * Valeur lue considérée comme vide : rien, ou pour une date aucun chiffre
   * (seules les barres obliques imprimées ont été lues).
   */
  public static function estVide($v, array $ch): bool {
    $v = trim((string) $v);
    if ($v === '') {
      return TRUE;
    }
    // « ?? » = écrit mais illisible : ce n'est pas vide
    return ($ch['type'] ?? '') === 'date' && !preg_match('/\d/', $v) && !str_contains($v, '??');
  }

  /** Texte des vérifications (corrections, écarts, notes) pour l'écran de validation. */
  private static function notes($v): array {
    if (!is_array($v)) {
      return [];
    }
    $n = [];
    foreach (['correction', 'note'] as $k) {
      if (!empty($v[$k]) && is_string($v[$k])) {
        $n[] = $v[$k];
      }
    }
    foreach (['corrections', 'ecarts', 'notes'] as $k) {
      foreach ((array) ($v[$k] ?? []) as $t) {
        if (is_string($t) && $t !== '') {
          $n[] = $t;
        }
      }
    }
    if (!empty($v['concordance']['etat']) && $v['concordance']['etat'] === 'sans rapport') {
      $n[] = 'courriel sans rapport visible avec le nom';
    }
    return $n;
  }

  private static function libelleChoix(string $cle, string $groupe): string {
    $l = [
      'true' => 'oui', 'false' => 'non',
      'Devenir_cremation_dispersion' => 'crémation, cendres dispersées',
      'Devenir_cremation_remise_cendres' => 'crémation, cendres remises',
      'Devenir_remise_corps' => 'corps remis au référent',
      'Devenir_sans_volonte' => 'sans volonté particulière',
      'Referente_aucune' => 'aucune', 'Referente_designee' => 'désignée',
    ];
    if (isset($l[$cle])) {
      return $l[$cle];
    }
    // DonneurSexe_femme -> femme ; Ceremonie_nom_lu_oui -> oui
    $p = strrpos($cle, '_');
    return $p === FALSE ? $cle : substr($cle, $p + 1);
  }

  /**
   * Champ « suit » : valeur déduite du choix d'un autre champ de la même section.
   * Les clés de « choix » peuvent être le nom complet de la case (DonneurSexe_femme) ou
   * sa fin (femme), ce qui permet le même réglage pour le donneur et les référents.
   */
  public static function deduire(array $ch, ?string $valeurSuivie) {
    $valeurSuivie = trim((string) $valeurSuivie);
    if ($valeurSuivie === '' || empty($ch['choix'])) {
      return NULL;
    }
    $fin = ($p = strrpos($valeurSuivie, '_')) === FALSE ? $valeurSuivie : substr($valeurSuivie, $p + 1);
    $v = $ch['choix'][$valeurSuivie] ?? $ch['choix'][$fin] ?? NULL;
    return self::aCompleter($v) ? NULL : $v;
  }

  /**
   * Valeur saisie à la validation -> valeur à enregistrer (NULL = ne rien enregistrer).
   */
  public static function convertir(array $ch, ?string $valeur) {
    $valeur = trim((string) $valeur);
    if ($valeur === '') {
      return NULL;
    }
    if (isset($ch['choix'])) {
      $v = $ch['choix'][$valeur] ?? NULL;
      return self::aCompleter($v) ? NULL : $v;
    }
    if (($ch['type'] ?? '') === 'date') {
      if (preg_match('#^\d{4}-\d{2}-\d{2}$#', $valeur)) {
        return $valeur;
      }
      [$date, , $valide] = self::normaliserDate($valeur);
      if (!$valide) {
        throw new \CRM_Core_Exception("Date invalide pour « {$ch['libelle']} » : $valeur (attendu JJ/MM/AAAA)");
      }
      [$j, $m, $a] = explode('/', $date);
      return "$a-$m-$j";
    }
    return $valeur;
  }

}
