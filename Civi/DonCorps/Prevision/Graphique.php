<?php

namespace Civi\DonCorps\Prevision;

/**
 * Courbes en SVG généré côté serveur (aucune bibliothèque JavaScript).
 * Un seul axe vertical par graphique ; légende + étiquette en bout de courbe ;
 * info-bulle au survol de chaque année.
 */
class Graphique {

  /** Palette catégorielle validée (ordre fixe) et encres de texte. */
  const COULEURS = ['#257de0', '#f47230', '#00b894'];
  const TEXTE = '#191919';
  const TEXTE_2 = '#666666';
  const GRILLE = '#e5e5e5';

  /**
   * @param string $titre
   * @param int[] $annees
   * @param array $series liste de ['nom' => string, 'valeurs' => float[], 'tirets' => bool]
   * @param array|null $reference ['nom' => string, 'valeur' => float, 'position' => 'gauche'|'droite']
   * @param string $unite  libellé de l'axe vertical
   */
  public static function lignes(string $titre, array $annees, array $series, ?array $reference, string $unite): string {
    $W = 760;
    $H = 340;
    $g = 56;
    $d = 150;
    $h = 30;
    $b = 36;
    $pw = $W - $g - $d;
    $ph = $H - $h - $b;

    $toutes = $reference ? [$reference['valeur']] : [];
    foreach ($series as $s) {
      $toutes = array_merge($toutes, $s['valeurs']);
    }
    $ymax = self::arrondiHaut(max($toutes) * 1.05);
    $x0 = min($annees);
    $x1 = max($annees);
    $X = fn($a) => $g + ($a - $x0) / max(1, $x1 - $x0) * $pw;
    $Y = fn($v) => $h + $ph - $v / $ymax * $ph;
    $e = fn($t) => htmlspecialchars($t, ENT_QUOTES);

    $svg = "<svg class=\"dc-graph\" viewBox=\"0 0 $W $H\" width=\"100%\" style=\"max-width:{$W}px;font:12px sans-serif\" role=\"img\" aria-label=\"{$e($titre)}\">";
    // Grille et axe vertical
    $pas = self::pas($ymax);
    for ($v = 0; $v <= $ymax + 1e-9; $v += $pas) {
      $y = round($Y($v), 1);
      $svg .= "<line x1=\"$g\" x2=\"" . ($g + $pw) . "\" y1=\"$y\" y2=\"$y\" stroke=\"" . self::GRILLE . "\"/>";
      $svg .= "<text x=\"" . ($g - 6) . "\" y=\"" . ($y + 4) . "\" text-anchor=\"end\" fill=\"" . self::TEXTE_2 . "\">" . round($v) . "</text>";
    }
    $svg .= "<text x=\"$g\" y=\"14\" fill=\"" . self::TEXTE_2 . "\">{$e($unite)}</text>";
    // Axe horizontal : tous les 5 ans
    foreach ($annees as $a) {
      if ($a % 5 == 0) {
        $x = round($X($a), 1);
        $svg .= "<text x=\"$x\" y=\"" . ($h + $ph + 18) . "\" text-anchor=\"middle\" fill=\"" . self::TEXTE_2 . "\">$a</text>";
      }
    }
    // Ligne de référence
    if ($reference) {
      $y = round($Y($reference['valeur']), 1);
      $svg .= "<line x1=\"$g\" x2=\"" . ($g + $pw) . "\" y1=\"$y\" y2=\"$y\" stroke=\"" . self::TEXTE_2 . "\" stroke-width=\"1\" stroke-dasharray=\"2 3\"/>";
      // 'position' => 'droite' : étiquette sous la ligne, à droite ; sinon au-dessus, à gauche.
      $svg .= (($reference['position'] ?? '') === 'droite')
        ? "<text x=\"" . ($g + $pw - 4) . "\" y=\"" . ($y + 16) . "\" text-anchor=\"end\" fill=\"" . self::TEXTE_2 . "\">{$e($reference['nom'])}</text>"
        : "<text x=\"" . ($g + 6) . "\" y=\"" . ($y - 6) . "\" fill=\"" . self::TEXTE_2 . "\">{$e($reference['nom'])}</text>";
    }
    // Courbes + étiquettes en bout (décalées si elles se chevauchent)
    $etiq = [];
    foreach ($series as $i => $s) {
      $c = self::COULEURS[$i % count(self::COULEURS)];
      $pts = [];
      foreach ($annees as $k => $a) {
        $pts[] = round($X($a), 1) . ',' . round($Y($s['valeurs'][$k]), 1);
      }
      $dash = !empty($s['tirets']) ? ' stroke-dasharray="6 4"' : '';
      $svg .= "<polyline points=\"" . implode(' ', $pts) . "\" fill=\"none\" stroke=\"$c\" stroke-width=\"2\" stroke-linejoin=\"round\"$dash/>";
      $etiq[] = ['y' => $Y(end($s['valeurs'])), 'nom' => $s['nom'], 'c' => $c];
    }
    if (count($series) < 2) {
      $etiq = [];
    }
    else {
      // Légende en haut (identité jamais portée par la seule couleur : tirets + étiquettes en bout).
      $lx = $g + 150;
      foreach ($series as $i => $s) {
        $c = self::COULEURS[$i % count(self::COULEURS)];
        $dash = !empty($s['tirets']) ? ' stroke-dasharray="6 4"' : '';
        $svg .= "<line x1=\"$lx\" x2=\"" . ($lx + 22) . "\" y1=\"10\" y2=\"10\" stroke=\"$c\" stroke-width=\"2\"$dash/>";
        $svg .= "<text x=\"" . ($lx + 28) . "\" y=\"14\" fill=\"" . self::TEXTE . "\">{$e($s['nom'])}</text>";
        $lx += 40 + 7 * mb_strlen($s['nom']);
      }
    }
    usort($etiq, fn($p, $q) => $p['y'] <=> $q['y']);
    $prec = -INF;
    foreach ($etiq as $t) {
      $y = max($t['y'] + 4, $prec + 14);
      $prec = $y;
      $svg .= "<circle cx=\"" . ($g + $pw) . "\" cy=\"" . round($t['y'], 1) . "\" r=\"4\" fill=\"{$t['c']}\" stroke=\"#fff\" stroke-width=\"2\"/>";
      $svg .= "<text x=\"" . ($g + $pw + 8) . "\" y=\"" . round($y, 1) . "\" fill=\"" . self::TEXTE . "\">{$e($t['nom'])}</text>";
    }
    // Zones de survol : une colonne par année, info-bulle native
    $larg = $pw / max(1, count($annees) - 1);
    foreach ($annees as $k => $a) {
      $lignes = [$a];
      foreach ($series as $s) {
        $lignes[] = $s['nom'] . ' : ' . round($s['valeurs'][$k]);
      }
      $x = round($X($a) - $larg / 2, 1);
      $svg .= "<rect x=\"$x\" y=\"$h\" width=\"" . round($larg, 1) . "\" height=\"$ph\" fill=\"transparent\"><title>{$e(implode("\n", $lignes))}</title></rect>";
    }
    return $svg . '</svg>';
  }

  private static function pas(float $max): float {
    foreach ([10, 20, 25, 50, 100, 200, 250, 500, 1000] as $p) {
      if ($max / $p <= 6) {
        return $p;
      }
    }
    return 2000;
  }

  private static function arrondiHaut(float $v): float {
    $p = self::pas($v);
    return ceil($v / $p) * $p;
  }

}
