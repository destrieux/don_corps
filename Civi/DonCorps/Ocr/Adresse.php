<?php
namespace Civi\DonCorps\Ocr;

/**
 * Nouvelle vérification d'une adresse corrigée à la validation, avec le géocodeur de
 * l'IGN (Géoplateforme, Base Adresse Nationale) : même méthode que le service OCR.
 * Chaque candidat est noté sur son accord avec la rue (40 %), le code postal (30 %)
 * et la ville (30 %).
 */
class Adresse {

  const URL = 'https://data.geopf.fr/geocodage/search/';
  const SEUIL = 0.80;

  public static function verifier(string $rue, string $cp, string $ville): array {
    $rue = trim($rue);
    $cp = preg_replace('/\s+/', '', trim($cp));
    $ville = trim($ville);
    $res = ['propose' => NULL, 'accord' => 0, 'sur' => FALSE, 'ecarts' => [], 'candidats' => []];
    if ($rue === '' && $ville === '' && $cp === '') {
      return $res;
    }
    $requetes = [];
    if ($rue !== '') {
      $requetes[] = ['q' => trim("$rue $cp $ville")];
      if ($ville !== '') {
        $requetes[] = ['q' => "$rue $ville"];
      }
      if (preg_match('/^\d{5}$/', $cp)) {
        $requetes[] = ['q' => $rue, 'postcode' => $cp];
      }
    }
    else {
      $requetes[] = ['q' => trim("$ville $cp") ?: $cp, 'type' => 'municipality'];
    }
    $http = new \GuzzleHttp\Client(['timeout' => 10, 'http_errors' => FALSE]);
    $vus = [];
    $candidats = [];
    foreach ($requetes as $r) {
      try {
        $rep = $http->get(self::URL, ['query' => $r + ['limit' => 5, 'autocomplete' => 0]]);
        $json = json_decode((string) $rep->getBody(), TRUE);
      }
      catch (\Throwable $e) {
        $res['erreur'] = 'géocodeur injoignable : ' . $e->getMessage();
        continue;
      }
      foreach ($json['features'] ?? [] as $f) {
        $p = $f['properties'];
        $voie = in_array($p['type'] ?? '', ['housenumber', 'street', 'locality'], TRUE) ? ($p['name'] ?? NULL) : NULL;
        $cle = $voie . '|' . ($p['postcode'] ?? '') . '|' . ($p['citycode'] ?? '');
        if (isset($vus[$cle])) {
          continue;
        }
        $vus[$cle] = TRUE;
        $candidats[] = [
          'libelle' => $p['label'] ?? '',
          'rue' => $voie,
          'code_postal' => $p['postcode'] ?? NULL,
          'ville' => $p['city'] ?? NULL,
          'niveau' => $p['type'] ?? NULL,
          'score' => round((float) ($p['score'] ?? 0), 3),
        ];
      }
    }
    if (!$candidats) {
      if (empty($res['erreur'])) {
        $res['ecarts'][] = 'adresse introuvable dans la Base Adresse Nationale';
      }
      return $res;
    }
    $poids = ['rue' => $rue !== '' ? 0.4 : 0, 'cp' => $cp !== '' ? 0.3 : 0, 'ville' => $ville !== '' ? 0.3 : 0];
    $total = array_sum($poids) ?: 1;
    foreach ($candidats as &$c) {
      $c['accord'] = round(($poids['rue'] * self::ressemblance($rue, $c['rue'])
        + $poids['cp'] * self::accordCp($cp, $c['code_postal'])
        + $poids['ville'] * self::ressemblance($ville, $c['ville'])) / $total, 3);
    }
    unset($c);
    usort($candidats, fn($a, $b) => [$b['accord'], $b['score']] <=> [$a['accord'], $a['score']]);
    $m = $candidats[0];
    $res['candidats'] = array_slice($candidats, 0, 3);
    $res['propose'] = ['rue' => $m['rue'], 'code_postal' => $m['code_postal'], 'ville' => $m['ville'], 'libelle' => $m['libelle']];
    $res['accord'] = $m['accord'];
    if ($cp !== '' && $m['code_postal'] && $cp !== $m['code_postal']) {
      $res['ecarts'][] = "code postal $cp -> {$m['code_postal']}";
    }
    if ($ville !== '' && $m['ville'] && self::norm($ville) !== self::norm($m['ville'])) {
      $res['ecarts'][] = "ville $ville -> {$m['ville']}";
    }
    if ($rue !== '' && !$m['rue']) {
      $res['ecarts'][] = 'voie introuvable, seule la commune est reconnue';
    }
    elseif ($rue !== '' && self::ressemblance($rue, $m['rue']) < 0.9) {
      $res['ecarts'][] = "voie $rue -> {$m['rue']}";
    }
    $rival = NULL;
    foreach (array_slice($candidats, 1) as $c) {
      if ([$c['rue'], $c['code_postal'], $c['ville']] !== [$m['rue'], $m['code_postal'], $m['ville']]) {
        $rival = $c;
        break;
      }
    }
    $ambigu = $rival && $m['accord'] - $rival['accord'] < 0.05;
    if ($ambigu) {
      $res['ecarts'][] = 'autre adresse presque aussi probable : ' . $rival['libelle'];
    }
    $niveauOk = $rue === '' || in_array($m['niveau'], ['housenumber', 'street', 'locality'], TRUE);
    $res['sur'] = $m['accord'] >= self::SEUIL && $niveauOk && !$ambigu;
    return $res;
  }

  /** Minuscules, sans accents ni ponctuation, « st » -> « saint ». */
  public static function norm(?string $s): string {
    $s = (string) $s;
    if (function_exists('transliterator_transliterate')) {
      $s = transliterator_transliterate('Any-Latin; Latin-ASCII', $s);
    }
    else {
      $s = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    }
    $s = strtolower($s);
    $s = preg_replace("/[-'’_.,]/", ' ', $s);
    $s = preg_replace('/\bste\b/', 'sainte', $s);
    $s = preg_replace('/\bst\b/', 'saint', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
  }

  private static function ressemblance(?string $a, ?string $b): float {
    $a = self::norm($a);
    $b = self::norm($b);
    if ($a === '' || $b === '') {
      return 0.0;
    }
    similar_text($a, $b, $pct);
    return $pct / 100;
  }

  private static function accordCp(string $lu, ?string $officiel): float {
    if ($lu === '' || !$officiel || strlen($lu) !== strlen($officiel)) {
      return 0.0;
    }
    $n = 0;
    for ($i = 0; $i < strlen($lu); $i++) {
      $n += $lu[$i] === $officiel[$i] ? 1 : 0;
    }
    return $n / strlen($officiel);
  }

}
