<?php
/**
 * Numérotation automatique du champ « N° de pièce ou de corps », affichée dans
 * « Réglages généraux » de la page civicrm/admin/setting/don_corps_ocr.
 */
use CRM_DonCorps_ExtensionUtil as E;

return [
  'doncorps_numerotation_auto' => [
    'name' => 'doncorps_numerotation_auto',
    'group_name' => 'Don du corps',
    'type' => 'Boolean',
    'html_type' => 'radio',
    'quick_form_type' => 'YesNo',
    'default' => FALSE,
    'add' => '6.0',
    'title' => E::ts('Numérotation automatique (N° de pièce ou de corps)'),
    'description' => E::ts('Oui : le numéro suivant est proposé dans le formulaire, et attribué à l\'enregistrement s\'il manque'),
    'is_domain' => 1,
    'is_contact' => 0,
    'html_attributes' => ['on' => E::ts('Oui'), 'off' => E::ts('Non')],
    'on_change' => ['\\Civi\\DonCorps\\Numerotation::reglageChange'],
    'validate_callback' => '\\Civi\\DonCorps\\Numerotation::validerAuto',
    'settings_pages' => ['don_corps_ocr' => ['weight' => -9]],
  ],
  'doncorps_numerotation_format' => [
    'name' => 'doncorps_numerotation_format',
    'group_name' => 'Don du corps',
    'type' => 'String',
    'html_type' => 'text',
    'quick_form_type' => 'Element',
    // vide = plus haut numéro trouvé dans la base, sinon 0000001
    'default' => '',
    'add' => '6.0',
    'title' => E::ts('Format / premier numéro'),
    'description' => E::ts('Un numéro complet, ex. 0000001 ou T-2026-001 : le dernier groupe de chiffres augmente de 1, le reste est conservé'),
    'is_domain' => 1,
    'is_contact' => 0,
    'validate_callback' => '\\Civi\\DonCorps\\Numerotation::validerFormat',
    'html_attributes' => ['size' => 25, 'maxlength' => 64],
    'settings_pages' => ['don_corps_ocr' => ['weight' => -8]],
  ],
];
