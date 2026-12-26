<?php
/**
 * Entité « Inscription OCR » : un formulaire d'inscription scanné, du dépôt du PDF
 * jusqu'à la création des contacts.
 *
 * Statuts : a_envoyer -> envoye -> a_valider -> valide | rejete   (ou erreur)
 */
use CRM_DonCorps_ExtensionUtil as E;

return [
  'name' => 'InscriptionOcr',
  'table' => 'civicrm_inscription_ocr',
  'class' => 'CRM_DonCorps_DAO_InscriptionOcr',
  'getInfo' => fn() => [
    'title' => E::ts('Inscription OCR'),
    'title_plural' => E::ts('Inscriptions OCR'),
    'description' => E::ts('Formulaires d\'inscription scannés, lus par OCR et en attente de validation'),
    'log' => FALSE,
  ],
  'getIndices' => fn() => [
    'index_statut' => ['fields' => ['statut' => TRUE]],
  ],
  'getFields' => fn() => [
    'id' => [
      'title' => E::ts('ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'required' => TRUE,
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
    ],
    'statut' => [
      'title' => E::ts('Statut'),
      'sql_type' => 'varchar(32)',
      'input_type' => 'Select',
      'required' => TRUE,
      'default' => 'a_envoyer',
      'pseudoconstant' => [
        'callback' => ['CRM_DonCorps_BAO_InscriptionOcr', 'statuts'],
      ],
    ],
    'nom_fichier' => [
      'title' => E::ts('Fichier'),
      'sql_type' => 'varchar(255)',
      'input_type' => 'Text',
      'description' => E::ts('Nom du PDF déposé'),
    ],
    'chemin' => [
      'title' => E::ts('Chemin'),
      'sql_type' => 'varchar(255)',
      'input_type' => 'Text',
      'description' => E::ts('Emplacement du PDF dans le répertoire privé de CiviCRM'),
    ],
    'travail_id' => [
      'title' => E::ts('N° de travail OCR'),
      'sql_type' => 'varchar(64)',
      'input_type' => 'Text',
    ],
    'modele' => [
      'title' => E::ts('Version du formulaire'),
      'sql_type' => 'varchar(128)',
      'input_type' => 'Text',
    ],
    'nb_incertains' => [
      'title' => E::ts('Champs à vérifier'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
    ],
    'resultat' => [
      'title' => E::ts('Résultat OCR (JSON)'),
      'sql_type' => 'longtext',
      'input_type' => 'TextArea',
    ],
    'erreur' => [
      'title' => E::ts('Erreur'),
      'sql_type' => 'text',
      'input_type' => 'TextArea',
    ],
    'contact_id' => [
      'title' => E::ts('Donneur'),
      'sql_type' => 'int unsigned',
      'input_type' => 'EntityRef',
      'entity_reference' => ['entity' => 'Contact', 'key' => 'id', 'on_delete' => 'SET NULL'],
    ],
    'created_id' => [
      'title' => E::ts('Déposé par'),
      'sql_type' => 'int unsigned',
      'input_type' => 'EntityRef',
      'entity_reference' => ['entity' => 'Contact', 'key' => 'id', 'on_delete' => 'SET NULL'],
      'default_callback' => ['CRM_Core_Session', 'getLoggedInContactID'],
    ],
    'created_date' => [
      'title' => E::ts('Déposé le'),
      'sql_type' => 'timestamp',
      'input_type' => 'Select Date',
      'default' => 'CURRENT_TIMESTAMP',
    ],
    'modified_date' => [
      'title' => E::ts('Modifié le'),
      'sql_type' => 'timestamp',
      'input_type' => 'Select Date',
      'default' => 'CURRENT_TIMESTAMP',
      'readonly' => TRUE,
      'description' => E::ts('Mis à jour automatiquement'),
    ],
  ],
];
