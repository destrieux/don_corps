<?php
// Civi/DonCorps/Contacts/ImportCDC.php
namespace Civi\DonCorps\Contacts; //Le nom complet de la classe est \Civi\DonCorps\Contacts\ImportCDC.php, 
                                 //et il correspond au fichier Civi/DonCorps/Contacts/ImportCDC.php.
use DateTimeImmutable;
use CRM_Core_Config;

class Stats {        // Nom de la classe
  /**
   * Importe les CDC, leurs adresses, telephone et mail à partir de fichiers situés dans managed/
   * Invoquée à l'installation et à la mise à jour en cas de modification de ces coordonnées
   * @return bool TRUE si les contacts ont été crées ou mis à jour avec succes 
   */


  private static function AnnInscr(string $centre, string|null $DonNunDon, string $DonCentre){
    if ($DonCentre <> $centre){
      return 'NA';
    }

    $pos = strpos($DonNunDon, '#');

    if($pos){
      $pos++;
      return substr($DonNunDon, $pos,4);  
    }

      return 'NA';
  }

  private static function GetAnn(string|null $DonAnn, string|null $DonDate, string|null $DonNum){
    if($DonAnn){
      return $DonAnn;
    }

    if($DonDate){
      return (new DateTimeImmutable($DonDate))->format('Y');
    }

    if ($DonNum){
      try {
        $pos = strpos($DonNum, '#');
        $pos++;
        return substr($DonNum, $pos,4);  

        }catch (\Throwable $e) {
        return 'NA';
        } 
    }

    return 'NA';
  }

  private static function Devenir(string|null $DCAnn, bool $estDCD, string|null $DCNum, string|null $ann_annul){
    if ($DCNum){
      return 'Recu au labo';
    }
    if ($DCAnn && $DCAnn<>'NA'){ // sans num de DC et avec année de DC connu et non nulle 
      return 'Decede non recu';
    }
    if ($estDCD){ // sans num de DC, sans année de DC connu, noté DCD
      return 'Decede non recu';
    }
    if ($ann_annul <> 'NA' && $ann_annul <> NULL){
      return 'Annule';
    }
    return "Presume vivant";
  }

  public static function Stats(int $begin_inscriptions, int $end, string $centre, int $age_limit): bool { 

    echo "Prépare stats pour le centre ".$centre." depuis ".$begin_inscriptions.", jusqu'à ".$end.PHP_EOL;

    ## ligne entetes
    $row = 'id;centre_inscription;annee_inscription;annee_naissance;age_a_inscription;genre;annee_deces;ann_annulation;devenir';
    $table[]=$row;

    # on récupere les donneurs 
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
        ['contact_sub_type', '=', 'Donateur'],
      ],
      //'limit' => 100,
      'checkPermissions' => FALSE,
    ]);

    foreach($contacts as $contact){
      echo '.';
      ## id et centre de don
      $row = $contact['id'].';'.$contact['Promesse_de_don.Centre_de_don:name'].';';

      ## année inscription
      $annee_inscr=self::AnnInscr($centre, $contact['Promesse_de_don.N_de_don'], $contact['Promesse_de_don.Centre_de_don:name']);
      $row = $row.$annee_inscr.';';

      ## année naissance
      $annee_naiss=self::GetAnn($contact['Compl_m_nt_tat_civil.Ann_e_naissance'],$contact['birth_date'], NULL);
      $row = $row.$annee_naiss.';';

      ## age à l'inscription
      if ($annee_inscr <> 'NA' && $annee_naiss <> 'NA'){
        $age_a_inscription = (int)$annee_inscr - (int)$annee_naiss;
      } else {
        $age_a_inscription = 'NA';
      }
      
      if ($age_a_inscription<18){
        continue;
      }

      $row = $row.$age_a_inscription.';';

      ## genre
      if ($contact['gender_id:name']){
        $gender=$contact['gender_id:name'];
      }else{
        $gender='NA';
      }
      $row = $row.$gender.';';

      ## année de décès
      $annee_DC=self::GetAnn($contact['Compl_m_nt_tat_civil.Ann_e_de_d_c_s_auto_'],$contact['deceased_date'], $contact['Prise_en_charge_au_d_c_s.N_de_d_c_s']);
      $row = $row.$annee_DC.';';

      ## année annulation
      $pos = strpos($contact['Annulation.N_annulation'], '#');
      if($pos){
        $pos++;
        $ann_annul= substr($contact['Annulation.N_annulation'], $pos,4);  
      }else{
        $ann_annul= 'NA';  
      }
      $row = $row.$ann_annul.';';

      ## devenir
      $devenir = self::Devenir($annee_DC, $contact['is_deceased'], $contact['Prise_en_charge_au_d_c_s.N_de_d_c_s'],$contact['Annulation.N_annulation']);

      if ($annee_naiss<>'NA'){
        $age_end = (int)$end-(int)$annee_naiss;

      }

      if (($devenir == "Presume vivant") && ($age_end>$age_limit)){
        $devenir = "Presume DCD";
      }
      $row = $row.$devenir;

      $table[]=$row;
    }

  print_r($table);


define("CSVFILE", CRM_Core_Config::singleton()->configAndLogDir."/stats2.csv"); // définition du ficher de log dans wp-content/uploads/civicrm/ConfigAndLogs

if (is_writable(CSVFILE)) {  // le ficher log existe 
      if (!$fp = fopen(CSVFILE, 'a')) {
          echo "Impossible d'ouvrir le fichier (".CSVFILE.")"."\n";
          exit;
      }

  } else {  // le fichier log n'existe pas  ; le créer
      $fp = fopen(CSVFILE, 'c+b');
      echo "Création nouveau log : ".CSVFILE."\n";
      fclose($fp);
  }


  // change le propriétaire et le groupe du fichier de log identique au repertoire de log principal
  // dans le cas contraire, les menus ne s'affichent pas 
  $own= fileowner(CRM_Core_Config::singleton()->configAndLogDir);
  $grp= filegroup(CRM_Core_Config::singleton()->configAndLogDir);
  chown(CSVFILE, $own);
  chgrp(CSVFILE, $grp);

  $fp=fopen(CSVFILE, 'w'); // ouvre le fichier de log w pour le vidr à l'ouverture

  foreach ($table as $row){
    fwrite($fp, $row.PHP_EOL);
  }

  fclose($fp); 
  echo "Fichier ecrit : ".CSVFILE."\n";

  return TRUE;
    }
}