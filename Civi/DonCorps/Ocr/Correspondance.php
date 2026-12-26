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
        }
        if (!empty($ch['verification']) && isset($verifs[$ch['verification']])) {
          $v = $verifs[$ch['verification']];
          $c['notes'] = array_merge($c['notes'], self::notes($v));
          if (empty($v['sur'])) {
            $c['incertain'] = TRUE;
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
      if (preg_match('#^(\d{1,2})[/.\- ](\d{1,2})[/.\- ](\d{4})$#', $valeur, $m)) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
      }
      if (preg_match('#^\d{4}-\d{2}-\d{2}$#', $valeur)) {
        return $valeur;
      }
      throw new \CRM_Core_Exception("Date invalide pour « {$ch['libelle']} » : $valeur (attendu JJ/MM/AAAA)");
    }
    return $valeur;
  }

}
