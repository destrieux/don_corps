<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'Job_DonCorpsOcr',
    'entity' => 'Job',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => E::ts('Lecture OCR des inscriptions'),
        'description' => E::ts('Envoie les formulaires scannés au service OCR et récupère les résultats à valider'),
        'run_frequency' => 'Always',
        'api_entity' => 'Job',
        'api_action' => 'don_corps_ocr',
        'parameters' => 'version=3',
        'is_active' => TRUE,
      ],
    ],
  ],
];
