<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'Navigation_Dons_du_corps',
    'entity' => 'Navigation',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('Dons du corps'),
        'name' => 'Dons du corps',
        'icon' => 'crm-i fa-brain',
        'permission' => ['access CiviCRM'],
        'permission_operator' => 'AND',
        'parent_id.name' => 'Administer',
        'has_separator' => 2,
        'weight' => 19,
      ],
      'match' => ['name', 'domain_id'],
    ],
  ],
  [
    'name' => 'Navigation_Dons_du_corps_Navigation_R_glages_OCR',
    'entity' => 'Navigation',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('Réglages OCR'),
        'name' => 'Réglages OCR',
        'url' => 'civicrm/admin/setting/don_corps_ocr',
        'permission' => ['access CiviCRM'],
        'permission_operator' => 'AND',
        'parent_id.name' => 'Dons du corps',
      ],
      'match' => ['name', 'domain_id'],
    ],
  ],
];
