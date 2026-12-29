<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'Navigation_R_glages_OCR',
    'entity' => 'Navigation',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('Dons du corps'),
        'name' => 'Réglages OCR',
        'url' => 'civicrm/admin/setting/don_corps_ocr',
        'icon' => 'crm-i fa-brain',
        'permission' => ['access CiviCRM'],
        'permission_operator' => 'AND',
        'parent_id.name' => 'Administer',
        'weight' => 19,
      ],
      'match' => ['name', 'domain_id'],
    ],
  ],
];
