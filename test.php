<?php
eval(`cv php:boot`);
use CRM_DonCorps_ExtensionUtil as E;
use Civi\DonCorps\WPUsers\WPPriviledges;
use Civi\DonCorps\Export\OptionValues;
use Civi\DonCorps\Export\CleanManagedFiles;

$exp_dir = './managed/';       // racine du répertoire d'import export

### Définition des fonctions

  function export_stuffCDC(){
      $entity = func_get_arg(0);      // nom de l'entité à créer (optionvalue, contact.....)
      $subtype = func_get_arg(1);
      $name = func_get_arg(2);        // prefixe du fichier d'export
      $exp_file = $name.".txt";

    switch ($entity) {

      case 'Organization':                                                // Contacts : individuals, organization
        $exports = civicrm_api4('Contact', 'get', [
            'select' => [
                '*',
                'CDC_admin.*',
              ],
            'where' => [
              ['contact_type', '=', $entity],
              ['contact_sub_type', '=', $subtype],
            ],
            //'limit' => 40,
            'checkPermissions' => FALSE,
            'orderBy' => [
                'sort_name' => 'ASC',
              ],
        ]);
        echo PHP_EOL.count($exports)." ".$entity." / ".$subtype." exportés into ".$exp_file.PHP_EOL;
        break;

      case 'Address':


            $adresses = civicrm_api4('Address', 'get', [
              'select' => [
                  '*',
                  'location_type_id',
                  'country_id.name',
                  'contact_id.legal_identifier',
                ],
              'where' => [
                  ['contact_id.contact_sub_type', '=', $subtype],
                ],
              'checkPermissions' => FALSE,
            ]);

          // vérifie que ces adresses appartiennent à des contacts qui ne sont pas dans la corbeille

          $exports=array();
          $error_log=array();                   // chaine contenant les messages d'erreur à loguer
          foreach ($adresses as $adresse){

              $contacts = civicrm_api4('Contact', 'get', [
                  'select' => [
                      'id',
                      'display_name',
                    ],
                  'where' => [
                    ['legal_identifier', '=', $adresse['contact_id.legal_identifier']],
                    ['is_deleted', '=', FALSE],
                  ],
                  'checkPermissions' => FALSE,
                ]);


                if (isset($contacts[0])){// il existe un contact avec cette adresse
                  //echo ".";
                  unset ($adresse['id']);
                  unset ($adresse['country_id']);
                  unset ($adresse['master_id']) ;

                  array_push($exports, $adresse);
                  } else {

                  $error = "Contact id ".$adresse['contact_id']."lié à l'adresse ".$adresse['id']." n'existe pas  - Ignorée";
                  echo PHP_EOL.$error.PHP_EOL;
                  array_push($error_log,$error);

                  }
          }
          echo PHP_EOL.count($exports)." ".$entity." / ".$subtype." exportés into ".$exp_file.PHP_EOL;
        break;

      case 'Phone':
            $phones = civicrm_api4('Phone', 'get', [
              'select' => [
                  '*',
                  'location_type_id:name',
                  'phone_type_id:name',
                  'contact_id.legal_identifier',
                ],
              'where' => [
                  ['contact_id.contact_sub_type', '=', $subtype],
                ],
              'checkPermissions' => FALSE,
              //'limit' => 25,
            ]);
          // vérifie que ces telephones appartiennent à des contacts qui ne sont pas dans la corbeille

          $exports=array();
          $error_log=array();                   // chaine contenant les messages d'erreur à loguer
          foreach ($phones as $phone){                       // pour chaque telephone de la base originale

              //echo $phone[id].PHP_EOL;
              $contacts = civicrm_api4('Contact', 'get', [    // liste les contacts correpondant au contact_id du telephone, non anonymisé et non supprimés
                  'select' => [
                      'id',
                      'display_name',
                    ],
                  'where' => [
                    ['legal_identifier', '=', $phone['contact_id.legal_identifier']],
                    ['is_deleted', '=', FALSE],
                  ],
                  'checkPermissions' => FALSE,
                ]);


                if (isset($contacts[0])){// il existe un contact avec ce téléphone
                  //echo $phone['contact_id']." ".$contacts[0]['display_name'].PHP_EOL;
                  //echo ".";
                  unset ($phone['id']);
                  unset ($phone['location_type_id']);
                  unset ($phone['phone_type_id']) ;

                  array_push($exports, $phone);
                  } else {
                  $error = "Contact id ".$phone['contact_id']."lié au téléphone ".$phone['id']." n'existe pas  - Ignorée";
                  echo PHP_EOL.$error.PHP_EOL;
                  array_push($error_log,$error);
                  }
          }
          echo PHP_EOL.count($exports)." ".$entity." / ".$subtype." exportés into ".$exp_file.PHP_EOL;
        break;

      case 'Email':
          $emails = civicrm_api4('Email', 'get', [
            'select' => [
                '*',
                'location_type_id:name',
                'contact_id.legal_identifier',
              ],
            'where' => [
                  ['contact_id.contact_sub_type', '=', $subtype],
              ],
            'checkPermissions' => FALSE,
            //'limit' => 25,
          ]);
        // check if these emails belong to any contact non ANONYMISE et pas dana la corbeille

        $exports=array();
        $error_log=array();                   // chaine contenant les messages d'erreur à loguer
        foreach ($emails as $email){                       // pour chaque telephone de la base originale

            //echo $phone[id].PHP_EOL;
            $contacts = civicrm_api4('Contact', 'get', [    // liste les contacts correpondant au contact_id du telephone, non anonymisé et non supprimés
                'select' => [
                    'id',
                    'display_name',
                  ],
                'where' => [
                  ['legal_identifier', '=', $email['contact_id.legal_identifier']],
                  ['is_deleted', '=', FALSE],
                ],
                'checkPermissions' => FALSE,
              ]);


              if (isset($contacts[0])){// il existe un contact avec ce téléphone
                //echo $phone['contact_id']." ".$contacts[0]['display_name'].PHP_EOL;
                //echo ".";
                unset ($email['id']);
                unset ($email['location_type_id']);

                array_push($exports, $email);
                } else {
                $error = "Contact id ".$email['contact_id']."lié au téléphone ".$email['id']." n'existe pas  - Ignorée";
                echo PHP_EOL.$error.PHP_EOL;
                array_push($error_log,$error);
                }
        }
          echo PHP_EOL.count($exports)." ".$entity." / ".$subtype." exportés into ".$exp_file.PHP_EOL;
        break;

    }   // fin du switch

    if (isset($error_log[0])){
      echo PHP_EOL."Erreurs :".PHP_EOL;
      print_r($error_log).PHP_EOL;
    }

    file_put_contents($exp_file, json_encode($exports, JSON_PRETTY_PRINT));
  } // fin de la définition de la fonction export_stuffCDC

  function replaceInfile($file, $find, $replace) {
        if ($find != $replace) {
            //recupere la totalité du fichier
            $str = file_get_contents($file);
            if ($str === false) {
                return false;
            } else {
                //effectue le remplacement dans le texte
                $str = str_replace($find, $replace, $str);
                //remplace dans le fichier
                if (file_put_contents($file, $str) === false) {
                    return false;
                }
            }
        }
        return true;
  } // fin de définition de la fonction replaceInfile


  

  # Export des ContactLayouts avec civix export
    $contactLayouts = civicrm_api4('ContactLayout', 'get', [
      'select' => [
        'id',
        'label',
      ],
      'where' => [
        ['base_module', '=', 'don_corps'],
      ],
      'checkPermissions' => FALSE,
    ]);

    if(isset($contactLayouts[0])){
          foreach ($contactLayouts as $contactLayout){
            $name='ContactLayout_'.str_replace(' ', '_', $contactLayout['label']);
            echo "exporting Contact Layout ".$contactLayout['label']." (id : ".$contactLayout['id'].")".' as : '.$name.PHP_EOL;
            $cmd = "civix export ContactLayout ".$contactLayout['id'];
            echo $cmd.PHP_EOL;
            exec($cmd, $output, $retval);
            echo "Returned with status $retval and output:\n";
            print_r($output);
            unset ($output);

            $new="'name' => '".$name."'";
            echo $new.PHP_EOL;

            replaceInfile('managed/ContactLayout_1.mgd.php', "'name' => 'ContactLayout_1'", $new);
            rename('managed/ContactLayout_1.mgd.php', 'managed/'.$name.'.mgd.php');
        }

    }
  # Fin de l'export des ContactLayouts avec civix export
