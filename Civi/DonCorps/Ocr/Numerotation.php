<?php
namespace Civi\DonCorps\Ocr;

use Civi\Api4\Contact;

/**
 * Numéros de carte : prochain numéro libre de l'année, selon le format des réglages
 * (A = chiffre de l'année, N = chiffre du numéro, le reste est fixe).
 */
class Numerotation {

  /**
   * Prochain numéro de l'année $annee (par défaut l'année en cours) : le plus grand numéro
   * déjà attribué cette année dans le champ $champ, plus un.
   * Ex. format 37#AAAA-NNNNN, dernier attribué 37#2026-00011 -> 37#2026-00012.
   */
  public static function prochain(string $masque, string $champ, ?int $annee = NULL): ?string {
    $annee = (string) ($annee ?? (int) date('Y'));
    $nbA = substr_count($masque, 'A');
    $nbN = substr_count($masque, 'N');
    if (!$nbN || ($nbA && $nbA !== strlen($annee))) {
      return NULL;
    }
    // début fixe du numéro pour cette année (jusqu'au premier N) et motif de lecture
    $debut = '';
    $motif = '';
    $ia = 0;
    $avantN = TRUE;
    foreach (preg_split('//u', $masque, -1, PREG_SPLIT_NO_EMPTY) as $c) {
      if ($c === 'A') {
        $car = $annee[$ia++];
        $motif .= preg_quote($car, '/');
      }
      elseif ($c === 'N') {
        $avantN = FALSE;
        $motif .= '(\d)';
        continue;
      }
      else {
        $car = $c;
        $motif .= preg_quote($c, '/');
      }
      if ($avantN) {
        $debut .= $car;
      }
    }
    $like = addcslashes($debut, '%_\\') . '%';
    $max = 0;
    $existants = Contact::get(FALSE)->addSelect($champ)->addWhere($champ, 'LIKE', $like)
      ->setLimit(0)->execute()->column($champ);
    foreach ($existants as $num) {
      if (preg_match('/^' . $motif . '$/u', (string) $num, $m)) {
        $max = max($max, (int) implode('', array_slice($m, 1)));
      }
    }
    $suite = str_pad((string) ($max + 1), $nbN, '0', STR_PAD_LEFT);
    if (strlen($suite) > $nbN) {
      return NULL;                 // plus de numéro disponible dans ce format pour l'année
    }
    $res = '';
    $ia = $in = 0;
    foreach (preg_split('//u', $masque, -1, PREG_SPLIT_NO_EMPTY) as $c) {
      $res .= $c === 'A' ? $annee[$ia++] : ($c === 'N' ? $suite[$in++] : $c);
    }
    return $res;
  }

  /**
   * Contacts (autres que $sauf) qui ont déjà ce numéro.
   */
  public static function dejaAttribue(string $champ, string $numero, int $sauf = 0): array {
    $q = Contact::get(FALSE)->addSelect('id', 'display_name')->addWhere($champ, '=', $numero);
    if ($sauf) {
      $q->addWhere('id', '!=', $sauf);
    }
    return (array) $q->execute()->getArrayCopy();
  }

}
