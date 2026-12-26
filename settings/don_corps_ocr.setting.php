<?php
/**
 * Réglages de la lecture OCR des formulaires d'inscription.
 * Formulaire : Administrer > ... ou directement civicrm/admin/setting/don_corps_ocr
 */
use CRM_DonCorps_ExtensionUtil as E;

return [
  'don_corps_ocr_url' => [
    'name' => 'don_corps_ocr_url',
    'type' => 'String',
    'html_type' => 'text',
    'default' => '',
    'add' => '6.0',
    'title' => E::ts('Adresse du service OCR'),
    'description' => E::ts('Ex. http://192.168.1.50:8765 (serveur Ubuntu avec Ollama)'),
    'is_domain' => 1,
    'is_contact' => 0,
    'html_attributes' => ['size' => 50],
    'settings_pages' => ['don_corps_ocr' => ['weight' => 10]],
  ],
  'don_corps_ocr_jeton' => [
    'name' => 'don_corps_ocr_jeton',
    'type' => 'String',
    'html_type' => 'password',
    'default' => '',
    'add' => '6.0',
    'title' => E::ts('Jeton du service OCR'),
    'description' => E::ts('Le même que la variable OCR_JETON du serveur Ubuntu'),
    'is_domain' => 1,
    'is_contact' => 0,
    'html_attributes' => ['size' => 50],
    'settings_pages' => ['don_corps_ocr' => ['weight' => 20]],
  ],
  'don_corps_ocr_correspondance' => [
    'name' => 'don_corps_ocr_correspondance',
    'type' => 'String',
    'html_type' => 'text',
    'default' => '',
    'add' => '6.0',
    'title' => E::ts('Fichier de correspondance'),
    'description' => E::ts('Chemin d\'un mapping_ocr.json ; vide = celui de l\'extension'),
    'is_domain' => 1,
    'is_contact' => 0,
    'html_attributes' => ['size' => 60],
    'settings_pages' => ['don_corps_ocr' => ['weight' => 30]],
  ],
];
