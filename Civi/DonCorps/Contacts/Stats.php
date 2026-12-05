<?php
// Civi/DonCorps/Contacts/Stats.php
namespace Civi\DonCorps\Contacts;

use DateTimeImmutable;
use CRM_Core_Config;

/**
 * Statistiques des donateurs : une ligne par donateur
 * (id;centre_inscription;annee_inscription;annee_naissance;age_a_inscription;genre;annee_deces;ann_annulation;devenir).
 *
 * - lignes() : renvoie les données sans rien afficher (utilisée par la page de prévision) ;
 * - Stats()  : comme avant, affiche la progression et écrit ConfigAndLog/stats2.csv.
 */
class Stats {

  const COLONNES = ['id', 'centre_inscription', 'annee_inscription', 'annee_naissance', 'age_a_inscription', 'genre', 'annee_deces', 'ann_annulation', 'devenir'];

  private static function AnnInscr(string $centre, ?string $DonNunDon, ?string $DonCentre) {
    if ($DonCentre <> $centre) {
      return 'NA';
    }
    $pos = strpos((string) $DonNunDon, '#');
    if ($pos) {
      $pos++;
      return substr($DonNunDon, $pos, 4);
    }
    return 'NA';
  }

  private static function GetAnn(?string $DonAnn, ?string $DonDate, ?string $DonNum) {
    if ($DonAnn) {
      return $DonAnn;
    }
    if ($DonDate) {
      return (new DateTimeImmutable($DonDate))->format('Y');
    }
    if ($DonNum) {
      $pos = strpos($DonNum, '#');
      if ($pos === FALSE) {
        return 'NA';
      }
      return substr($DonNum, $pos + 1, 4);
    }
    return 'NA';
  }

  private static function Devenir(?string $DCAnn, bool $estDCD, ?string $DCNum, ?string $ann_annul) {
    if ($DCNum) {
      return 'Recu au labo';
    }
    if ($DCAnn && $DCAnn <> 'NA') { // sans num de DC et avec année de DC connue et non nulle
      return 'Decede non recu';
    }
    if ($estDCD) { // sans num de DC, sans année de DC connue, noté DCD
      return 'Decede non recu';
    }
    if ($ann_annul <> 'NA' && $ann_annul <> NULL) {
      return 'Annule';
    }
    return 'Presume vivant';
  }

  /**
   * Données des donateurs, sans affichage.
   * @return array liste de tableaux associatifs (clés = self::COLONNES ; 'NA' si inconnu)
   */
  public static function lignes(int $begin_inscriptions, int $end, string $centre, int $age_limit): array {
    $contacts = civicrm_api4('Contact', 'get', [
      'select' => [
        'id',
        'birth_date',
        'Compl_m_nt_tat_civil.Ann_e_naissance',
        'Promesse_de_don.N_de_don',
        'gender_id:name',
        'Prise_en_charge_au_d_c_s.Motif_de_refus_du_corps:description',
        'Prise_en_charge_au_d_c_s.N_de_d_c_s',
        'Promesse_de_don.Centre_de_don:name',
        'is_deceased',
        'deceased_date',
        'Compl_m_nt_tat_civil.Ann_e_de_d_c_s_auto_',
        'Annulation.N_annulation',
      ],
      'where' => [
        ['contact_sub_type', 'CONTAINS', 'Donateur'],
      ],
      'checkPermissions' => FALSE,
    ]);

    $table = [];
    foreach ($contacts as $contact) {
      $annee_inscr = self::AnnInscr($centre, $contact['Promesse_de_don.N_de_don'], $contact['Promesse_de_don.Centre_de_don:name']);
      $annee_naiss = self::GetAnn($contact['Compl_m_nt_tat_civil.Ann_e_naissance'], $contact['birth_date'], NULL);

      if ($annee_inscr <> 'NA' && $annee_naiss <> 'NA') {
        $age_a_inscription = (int) $annee_inscr - (int) $annee_naiss;
        if ($age_a_inscription < 18) {
          continue;
        }
      }
      else {
        $age_a_inscription = 'NA';
      }

      $annee_DC = self::GetAnn($contact['Compl_m_nt_tat_civil.Ann_e_de_d_c_s_auto_'], $contact['deceased_date'], $contact['Prise_en_charge_au_d_c_s.N_de_d_c_s']);

      $pos = strpos((string) $contact['Annulation.N_annulation'], '#');
      $ann_annul = $pos ? substr($contact['Annulation.N_annulation'], $pos + 1, 4) : 'NA';

      $devenir = self::Devenir($annee_DC, (bool) $contact['is_deceased'], $contact['Prise_en_charge_au_d_c_s.N_de_d_c_s'], $contact['Annulation.N_annulation']);
      if ($devenir == 'Presume vivant' && $annee_naiss <> 'NA' && ((int) $end - (int) $annee_naiss) > $age_limit) {
        $devenir = 'Presume DCD';
      }

      $table[] = [
        'id' => $contact['id'],
        'centre_inscription' => $contact['Promesse_de_don.Centre_de_don:name'],
        'annee_inscription' => $annee_inscr,
        'annee_naissance' => $annee_naiss,
        'age_a_inscription' => $age_a_inscription,
        'genre' => $contact['gender_id:name'] ?: 'NA',
        'annee_deces' => $annee_DC,
        'ann_annulation' => $ann_annul,
        'devenir' => $devenir,
      ];
    }
    return $table;
  }

  /**
   * Comme avant : affiche la progression et écrit le fichier stats2.csv
   * dans wp-content/uploads/civicrm/ConfigAndLog.
   * @return bool TRUE si le fichier a été écrit
   */
  public static function Stats(int $begin_inscriptions, int $end, string $centre, int $age_limit): bool {
    echo "Prépare stats pour le centre " . $centre . " depuis " . $begin_inscriptions . ", jusqu'à " . $end . PHP_EOL;

    $dir = CRM_Core_Config::singleton()->configAndLogDir;
    $csvFile = $dir . '/stats2.csv';

    $fp = fopen($csvFile, 'w');
    if (!$fp) {
      echo "Impossible d'ouvrir le fichier (" . $csvFile . ")\n";
      return FALSE;
    }
    // même propriétaire et groupe que le répertoire de log principal (sinon les menus ne s'affichent pas)
    @chown($csvFile, fileowner($dir));
    @chgrp($csvFile, filegroup($dir));

    fwrite($fp, implode(';', self::COLONNES) . PHP_EOL);
    foreach (self::lignes($begin_inscriptions, $end, $centre, $age_limit) as $l) {
      fwrite($fp, implode(';', $l) . PHP_EOL);
    }
    fclose($fp);
    echo "Fichier ecrit : " . $csvFile . "\n";
    return TRUE;
  }

}
