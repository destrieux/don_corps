<?php

namespace Civi\DonCorps\Prevision;

/**
 * Prévision des corps reçus au labo et des inscriptions nécessaires.
 *
 * Portage PHP de prevision_dons.py (aucune dépendance).
 *
 * Données attendues : une ligne par inscrit, avec les clés
 *   id, centre_inscription, annee_inscription, annee_naissance, age_a_inscription,
 *   genre, annee_deces, ann_annulation, devenir
 * « devenir » : Recu au labo | Presume vivant | Annule | Presume DCD | Decede non recu
 *
 * Méthode : probabilités annuelles (corps reçus / années d'exposition) par âge atteint
 * (5 ans), ancienneté (0-9, 10-19, 20+) et sexe ; probabilité de sortie (annulation,
 * décès non reçu) par âge × ancienneté. Le stock d'inscrits vieillit année par année ;
 * de nouveaux inscrits au profil des 4 dernières années sont ajoutés.
 *
 * Usage :
 *   $m = Modele::depuisCsv('/chemin/stats.csv');      // ou Modele::depuisLignes($lignes)
 *   $r = $m->calculer(['cible' => 230, 'debut_cible' => 2027]);
 */
class Modele {

  const AGE_MAX = 110;
  const EXPO_MIN_SEXE = 300;

  /** @var array inscrits retenus : ai, age, sortie, type, sexes [sexe => poids] */
  private $d = [];
  /** @var int[] année de décès => nombre, inscrits d'autres centres (sans année d'inscription) */
  private $autres = [];
  /** @var array contrôle des données (libellé => nombre) */
  private $controle = [];

  /** @var string centre étudié (nom de l'option) */
  private $centre;

  public static function depuisCsv(string $chemin, string $sep = ';', string $centre = ''): self {
    $f = fopen($chemin, 'r');
    if (!$f) {
      throw new \RuntimeException("Impossible d'ouvrir $chemin");
    }
    $entete = array_map('trim', fgetcsv($f, 0, $sep, '"', ''));
    $entete[0] = preg_replace('/^\xEF\xBB\xBF/', '', $entete[0]);
    $lignes = [];
    while (($l = fgetcsv($f, 0, $sep, '"', '')) !== FALSE) {
      if (count($l) === count($entete)) {
        $lignes[] = array_combine($entete, $l);
      }
    }
    fclose($f);
    return new self($lignes, $centre);
  }

  public static function depuisLignes(array $lignes, string $centre = ''): self {
    return new self($lignes, $centre);
  }

  private static function num($v): ?float {
    $v = is_string($v) ? trim($v) : $v;
    return is_numeric($v) ? (float) $v : NULL;
  }

  private function __construct(array $lignes, string $centre) {
    $this->centre = $centre;
    $c = [
      'lignes' => count($lignes), 'sans_annee_inscription' => 0, 'dont_autres_centres' => 0,
      'age_absent_ou_hors_plage' => 0, 'decede_non_recu_sans_annee' => 0, 'sortie_avant_inscription' => 0,
    ];
    $devenirs = [];
    $tmp = [];
    $nF = $nConnu = 0;
    foreach ($lignes as $l) {
      $dev = trim($l['devenir'] ?? '');
      $devenirs[$dev] = ($devenirs[$dev] ?? 0) + 1;
      $ai = self::num($l['annee_inscription'] ?? NULL);
      $age = self::num($l['age_a_inscription'] ?? NULL);
      $dc = self::num($l['annee_deces'] ?? NULL);
      $an = self::num($l['ann_annulation'] ?? NULL);
      if ($ai === NULL || $ai < 1950 || $ai > 2100) {
        $c['sans_annee_inscription']++;
        if (trim((string) ($l['centre_inscription'] ?? '')) !== $this->centre) {
          $c['dont_autres_centres']++;
        }
        if ($dev === 'Recu au labo' && $dc !== NULL) {
          $this->autres[(int) $dc] = ($this->autres[(int) $dc] ?? 0) + 1;
        }
        continue;
      }
      if ($age === NULL || $age < 15 || $age > self::AGE_MAX) {
        $c['age_absent_ou_hors_plage']++;
        continue;
      }
      if ($dev === 'Decede non recu' && $dc === NULL) {
        $c['decede_non_recu_sans_annee']++;
        continue;
      }
      if (($an !== NULL && $an < $ai) || ($dc !== NULL && $dc < $ai)) {
        $c['sortie_avant_inscription']++;
        continue;
      }
      $genre = trim($l['genre'] ?? '');
      if ($genre === 'Female' || $genre === 'Male') {
        $nConnu++;
        $nF += $genre === 'Female' ? 1 : 0;
      }
      $tmp[] = [
        'ai' => (int) $ai,
        'age' => (int) $age,
        'sortie' => $dev === 'Annule' ? ($an === NULL ? NULL : (int) $an) : ($dc === NULL ? NULL : (int) $dc),
        'type' => $dev === 'Recu au labo' ? 'r' : (in_array($dev, ['Annule', 'Decede non recu']) ? 'x' : ''),
        'genre' => $genre,
      ];
    }
    // Sexe manquant : réparti entre femmes et hommes selon la proportion observée.
    $pF = $nConnu ? $nF / $nConnu : 0.5;
    foreach ($tmp as $r) {
      $r['sexes'] = ($r['genre'] === 'Female' || $r['genre'] === 'Male')
        ? [$r['genre'] => 1.0]
        : ['Female' => $pF, 'Male' => 1 - $pF];
      unset($r['genre']);
      $this->d[] = $r;
    }
    $c['devenir'] = $devenirs;
    $c['part_femmes'] = round($pF, 3);
    $this->controle = $c;
  }

  private static function trancheAge(int $a): int {
    return min(intdiv($a, 5) * 5, 105);
  }

  private static function trancheAnc(int $t): int {
    return $t < 10 ? 0 : ($t < 20 ? 10 : 20);
  }

  /**
   * Probabilités annuelles mesurées sur [$y0, $y1].
   * @return array clé "s|t|a" => [hr, hx]
   */
  public function caler(int $y0, int $y1): array {
    $R = [];
    $P = [];
    for ($y = $y0; $y <= $y1; $y++) {
      foreach ($this->d as $r) {
        if ($r['ai'] > $y || ($r['sortie'] !== NULL && $r['sortie'] < $y)) {
          continue;
        }
        $ageAtt = $r['age'] + $y - $r['ai'];
        if ($ageAtt > self::AGE_MAX) {
          continue;
        }
        $t = self::trancheAnc($y - $r['ai']);
        $a = self::trancheAge($ageAtt);
        $ev = $r['sortie'] === $y;
        $er = $ev && $r['type'] === 'r';
        $ex = $ev && $r['type'] === 'x';
        $kp = "$t|$a";
        $P[$kp]['e'] = ($P[$kp]['e'] ?? 0) + 1;
        $P[$kp]['r'] = ($P[$kp]['r'] ?? 0) + ($er ? 1 : 0);
        $P[$kp]['x'] = ($P[$kp]['x'] ?? 0) + ($ex ? 1 : 0);
        foreach ($r['sexes'] as $s => $w) {
          $k = "$s|$t|$a";
          $R[$k]['e'] = ($R[$k]['e'] ?? 0) + $w;
          $R[$k]['r'] = ($R[$k]['r'] ?? 0) + ($er ? $w : 0);
        }
      }
    }
    $H = [];
    foreach (['Female', 'Male'] as $s) {
      foreach ($P as $kp => $p) {
        $k = "$s|$kp";
        $hrP = $p['r'] / $p['e'];
        $hr = (isset($R[$k]) && $R[$k]['e'] >= self::EXPO_MIN_SEXE) ? $R[$k]['r'] / $R[$k]['e'] : $hrP;
        $H[$k] = [$hr, $p['x'] / $p['e']];
      }
    }
    return $H;
  }

  /**
   * Fait vieillir un stock. $S : liste de [ag, du, sx, w] en année $y0.
   * @return array année => corps reçus attendus
   */
  public function projeter(array $H, array $S, int $y0, int $y1): array {
    // Regroupement par profil pour aller plus vite.
    $g = [];
    foreach ($S as [$ag, $du, $sx, $w]) {
      $k = "$ag|$du|$sx";
      $g[$k] = [$ag, $du, $sx, ($g[$k][3] ?? 0) + $w];
    }
    $S = array_values($g);
    $out = [];
    for ($y = $y0; $y <= $y1; $y++) {
      $tot = 0.0;
      $suiv = [];
      foreach ($S as [$ag, $du, $sx, $w]) {
        if ($ag > self::AGE_MAX || $w < 1e-9) {
          continue;
        }
        [$hr, $hx] = $H[$sx . '|' . self::trancheAnc($du) . '|' . self::trancheAge($ag)] ?? [0.0, 0.0];
        $tot += $w * $hr;
        $suiv[] = [$ag + 1, $du + 1, $sx, $w * (1 - $hr - $hx)];
      }
      $out[$y] = $tot;
      $S = $suiv;
    }
    return $out;
  }

  /** Inscrits actifs au 1er janvier de $annee, inscrits au plus tard en $maxAi. */
  private function stock(int $annee, int $maxAi): array {
    $S = [];
    foreach ($this->d as $r) {
      if ($r['ai'] <= $maxAi && ($r['sortie'] === NULL || $r['sortie'] >= $annee)) {
        foreach ($r['sexes'] as $s => $w) {
          $S[] = [$r['age'] + $annee - $r['ai'], $annee - $r['ai'], $s, $w];
        }
      }
    }
    return $S;
  }

  private function cohorte(int $c): array {
    $S = [];
    foreach ($this->d as $r) {
      if ($r['ai'] === $c) {
        foreach ($r['sexes'] as $s => $w) {
          $S[] = [$r['age'], 0, $s, $w];
        }
      }
    }
    return $S;
  }

  /**
   * Calcul complet.
   * Options : cible (230), annee_ref (dernière année complète), annees_calage (8),
   *           debut_cible (année en cours + 2), lissage (0.2),
   *           compter_autres (TRUE : ajouter les corps reçus d'inscrits d'autres centres).
   */
  public function calculer(array $o = []): array {
    $cible = (float) ($o['cible'] ?? 230);
    $maxDc = 0;
    foreach ($this->d as $r) {
      if ($r['type'] === 'r' && $r['sortie'] !== NULL) {
        $maxDc = max($maxDc, $r['sortie']);
      }
    }
    if (!$this->d) {
      throw new \RuntimeException('Aucun inscrit exploitable après nettoyage : ' . json_encode($this->controle, JSON_UNESCAPED_UNICODE));
    }
    if (!$maxDc && !isset($o['annee_ref'])) {
      throw new \RuntimeException('Aucun corps reçu avec une année de décès : vérifier les colonnes devenir et annee_deces.');
    }
    $ref = (int) ($o['annee_ref'] ?? $maxDc - 1);
    // Période de mesure : 4 ans au minimum (le test en coupe la moitié), 30 au maximum.
    $nCal = max(4, min(30, (int) ($o['annees_calage'] ?? 8)));
    $y0 = $ref - $nCal + 1;
    $debut = $ref + 1;
    $debutCible = (int) ($o['debut_cible'] ?? $debut + 2);
    $lissage = (float) ($o['lissage'] ?? 0.2);

    $autresAn = 0;
    for ($y = $ref - 4; $y <= $ref; $y++) {
      $autresAn += $this->autres[$y] ?? 0;
    }
    $autresAn /= 5;
    // Les corps reçus d'inscrits d'autres centres n'ont de sens que pour le centre du labo.
    if (isset($o['compter_autres']) && !$o['compter_autres']) {
      $autresAn = 0.0;
    }

    // Contrôle : calage sur la 1re moitié, prédiction de la seconde.
    $mid = $y0 + intdiv($nCal, 2);
    $Hb = $this->caler($y0, $mid - 1);
    $pred = $this->projeter($Hb, $this->stock($mid, $mid - 1), $mid, $ref);
    for ($c = $mid; $c <= $ref; $c++) {
      foreach ($this->projeter($Hb, $this->cohorte($c), $c, $ref) as $y => $v) {
        $pred[$y] += $v;
      }
    }
    $obs = array_fill($mid, $ref - $mid + 1, 0);
    foreach ($this->d as $r) {
      if ($r['type'] === 'r' && $r['sortie'] !== NULL && $r['sortie'] >= $mid && $r['sortie'] <= $ref) {
        $obs[$r['sortie']]++;
      }
    }
    $controle = [];
    foreach ($obs as $y => $n) {
      $controle[] = ['annee' => $y, 'prevu' => (int) round($pred[$y]), 'observe' => $n];
    }
    $ecart = array_sum($obs) ? array_sum($pred) / array_sum($obs) - 1 : NULL;

    // Projection.
    $H = $this->caler($y0, $ref);
    $base = $this->projeter($H, $this->stock($debut, $debut), $debut, $debut + 75);
    $nouv = [];
    $ages = [];
    $nF = 0;
    foreach ($this->d as $r) {
      if ($r['ai'] >= $debut - 3 && $r['ai'] <= $debut) {
        $ages[] = $r['age'];
        $nF += $r['sexes']['Female'] ?? 0;
        foreach ($r['sexes'] as $s => $w) {
          $nouv[] = [$r['age'], 0, $s, $w];
        }
      }
    }
    $n = count($ages);
    if ($n === 0) {
      throw new \RuntimeException("Aucun inscrit entre " . ($debut - 3) . " et $debut : impossible d'établir le profil des nouveaux inscrits.");
    }
    foreach ($nouv as &$x) {
      $x[3] /= $n;
    }
    unset($x);
    $un = array_values($this->projeter($H, $nouv, 0, 60));
    $rendement = array_sum($un);
    sort($ages);

    $cumul = function (int $k) use ($un) {
      return array_sum(array_slice($un, 0, $k));
    };
    $total = function (int $Y, float $N) use ($base, $cumul, $autresAn, $debut) {
      return $base[$Y] + $N * $cumul($Y - $debut) + $autresAn;
    };

    $horizons = [];
    foreach ([4, 9, 14, 19, 24] as $h) {
      $Y = $debut + $h;
      $N = NULL;
      for ($k = 0; $k <= 5000; $k += 5) {
        if ($total($Y, $k) >= $cible) {
          $N = $k;
          break;
        }
      }
      $horizons[] = ['annee' => $Y, 'inscriptions' => $N];
    }

    $annees = [$debut + 1, $debut + 4, $debut + 9, $debut + 14, $debut + 24, $debut + 34];
    $scenarios = [];
    foreach ([0, 300, 400, 500, 650, 800] as $N) {
      $ligne = ['inscriptions_par_an' => $N];
      foreach ($annees as $Y) {
        $ligne[$Y] = (int) round($total($Y, $N));
      }
      $scenarios[] = $ligne;
    }

    $calendrier = $this->calendrier($base, $un, $autresAn, $cible, $debut, $debutCible, $lissage);
    $rythme = $rendement > 0 ? ($cible - $autresAn) / $rendement : NULL;

    // Séries annuelles pour les courbes (année en cours + 44 ans).
    $nFixe = $rythme ? (int) (5 * round($rythme / 5)) : 0;
    $parAnnee = array_column($calendrier, NULL, 'annee');
    $courbes = ['annees' => [], 'avec_calendrier' => [], 'rythme_fixe' => [], 'sans_nouveaux' => [],
      'inscriptions_calendrier' => [], 'n_fixe' => $nFixe];
    for ($Y = $debut; $Y <= $debut + 44; $Y++) {
      $courbes['annees'][] = $Y;
      $courbes['sans_nouveaux'][] = $base[$Y] + $autresAn;
      $courbes['rythme_fixe'][] = $total($Y, $nFixe);
      $courbes['avec_calendrier'][] = isset($parAnnee[$Y]) ? $parAnnee[$Y]['deces_prevus'] : $base[$Y] + $autresAn;
      $courbes['inscriptions_calendrier'][] = $parAnnee[$Y]['inscriptions'] ?? NULL;
    }

    return [
      'courbes' => $courbes,
      'controle_donnees' => $this->controle,
      'annee_ref' => $ref,
      'periode_calage' => [$y0, $ref],
      'autres_centres_par_an' => $autresAn,
      'test' => ['lignes' => $controle, 'ecart' => $ecart],
      'nouveaux_inscrits' => [
        'periode' => [$debut - 3, $debut], 'nombre' => $n,
        'age_median' => $n ? $ages[intdiv($n, 2)] : NULL, 'part_femmes' => $n ? $nF / $n : NULL,
        'recus_10_ans' => $cumul(10), 'recus_20_ans' => $cumul(20), 'recus_vie' => $rendement,
      ],
      'annee_en_cours' => ['annee' => $debut, 'prevu' => $base[$debut] + $autresAn],
      'cible' => $cible,
      'centre' => $this->centre,
      'rythme_durable' => $rythme,
      'horizons' => $horizons,
      'scenarios' => ['annees' => $annees, 'lignes' => $scenarios],
      'calendrier' => $calendrier,
    ];
  }

  /**
   * Inscriptions annuelles (>= 0) qui gardent les corps reçus au plus près de la cible
   * à partir de $debutCible, en limitant les à-coups (moindres carrés lissés).
   */
  public function calendrier(array $base, array $o, float $autres, float $cible, int $debut, int $debutCible, float $lissage): array {
    $Y = range($debut + 1, $debut + 74);
    $n = count($Y);
    $no = count($o);
    $M = [];
    $v = [];
    foreach ($Y as $i => $y) {
      $w = $y >= $debutCible ? 1.0 : 0.0;
      $ligne = array_fill(0, $n, 0.0);
      foreach ($Y as $j => $c) {
        $k = $y - $c;
        if ($k >= 0 && $k < $no) {
          $ligne[$j] = $w * $o[$k];
        }
      }
      $M[] = $ligne;
      $v[] = $w * ($cible - ($base[$y] ?? 0) - $autres);
    }
    for ($i = 0; $i < $n - 1; $i++) {
      $ligne = array_fill(0, $n, 0.0);
      $ligne[$i] = -$lissage;
      $ligne[$i + 1] = $lissage;
      $M[] = $ligne;
      $v[] = 0.0;
    }
    $N = self::moindresCarresPositifs($M, $v);
    $res = [];
    foreach ($Y as $i => $y) {
      $dec = ($base[$y] ?? 0) + $autres;
      foreach ($Y as $j => $c) {
        $k = $y - $c;
        if ($k >= 0 && $k < $no) {
          $dec += $N[$j] * $o[$k];
        }
      }
      $res[] = [
        'annee' => $y,
        'inscriptions' => (int) (5 * round($N[$i] / 5)),
        'deces_prevus' => (int) round($dec),
        'deces_sans_nouveaux' => (int) round(($base[$y] ?? 0) + $autres),
      ];
    }
    return $res;
  }

  /** min ||Mx - v||² avec x >= 0 (ensemble actif de Lawson-Hanson). */
  public static function moindresCarresPositifs(array $M, array $v): array {
    $m = count($M);
    $n = count($M[0]);
    $AtA = array_fill(0, $n, array_fill(0, $n, 0.0));
    $Atb = array_fill(0, $n, 0.0);
    for ($r = 0; $r < $m; $r++) {
      $nz = [];
      foreach ($M[$r] as $j => $x) {
        if ($x != 0.0) {
          $nz[$j] = $x;
        }
      }
      foreach ($nz as $i => $xi) {
        $Atb[$i] += $xi * $v[$r];
        foreach ($nz as $j => $xj) {
          $AtA[$i][$j] += $xi * $xj;
        }
      }
    }
    $x = array_fill(0, $n, 0.0);
    $P = [];
    for ($iter = 0; $iter < 3 * $n; $iter++) {
      // Gradient w = A'b - A'A x
      $w = [];
      for ($i = 0; $i < $n; $i++) {
        $s = $Atb[$i];
        for ($j = 0; $j < $n; $j++) {
          $s -= $AtA[$i][$j] * $x[$j];
        }
        $w[$i] = $s;
      }
      $best = NULL;
      $bw = 1e-9;
      for ($i = 0; $i < $n; $i++) {
        if (!isset($P[$i]) && $w[$i] > $bw) {
          $bw = $w[$i];
          $best = $i;
        }
      }
      if ($best === NULL) {
        break;
      }
      $P[$best] = TRUE;
      while (TRUE) {
        $idx = array_keys($P);
        $z = array_fill(0, $n, 0.0);
        $sol = self::resoudre($AtA, $Atb, $idx);
        foreach ($idx as $k => $i) {
          $z[$i] = $sol[$k];
        }
        $neg = array_filter($idx, fn($i) => $z[$i] <= 0);
        if (!$neg) {
          $x = $z;
          break;
        }
        $alpha = 1.0;
        foreach ($neg as $i) {
          $alpha = min($alpha, $x[$i] / ($x[$i] - $z[$i]));
        }
        foreach ($idx as $i) {
          $x[$i] += $alpha * ($z[$i] - $x[$i]);
          if ($x[$i] <= 1e-12) {
            $x[$i] = 0.0;
            unset($P[$i]);
          }
        }
        if (!$P) {
          break;
        }
      }
    }
    return $x;
  }

  /** Résout le sous-système AtA[idx,idx] z = Atb[idx] (Gauss avec pivot partiel). */
  private static function resoudre(array $AtA, array $Atb, array $idx): array {
    $k = count($idx);
    $A = [];
    foreach ($idx as $r => $i) {
      $ligne = [];
      foreach ($idx as $j) {
        $ligne[] = $AtA[$i][$j];
      }
      $ligne[] = $Atb[$i];
      $A[] = $ligne;
    }
    for ($c = 0; $c < $k; $c++) {
      $p = $c;
      for ($r = $c + 1; $r < $k; $r++) {
        if (abs($A[$r][$c]) > abs($A[$p][$c])) {
          $p = $r;
        }
      }
      [$A[$c], $A[$p]] = [$A[$p], $A[$c]];
      if (abs($A[$c][$c]) < 1e-14) {
        continue;
      }
      for ($r = $c + 1; $r < $k; $r++) {
        $f = $A[$r][$c] / $A[$c][$c];
        if ($f != 0.0) {
          for ($j = $c; $j <= $k; $j++) {
            $A[$r][$j] -= $f * $A[$c][$j];
          }
        }
      }
    }
    $z = array_fill(0, $k, 0.0);
    for ($r = $k - 1; $r >= 0; $r--) {
      $s = $A[$r][$k];
      for ($j = $r + 1; $j < $k; $j++) {
        $s -= $A[$r][$j] * $z[$j];
      }
      $z[$r] = abs($A[$r][$r]) < 1e-14 ? 0.0 : $s / $A[$r][$r];
    }
    return $z;
  }

}
