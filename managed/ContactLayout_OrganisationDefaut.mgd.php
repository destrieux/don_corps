<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'ContactLayout_OrganisationDefaut',
    'entity' => 'ContactLayout',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('OrganisationDefaut'),
        'contact_type' => 'Organization',
        'weight' => 10,
        'blocks' => [
          [
            [
              [
                'title' => E::ts('Adresse'),
                'name' => 'core.Address',
              ],
            ],
            [],
          ],
        ],
        'tabs' => [
          [
            'id' => 'summary',
            'is_active' => TRUE,
          ],
          [
            'id' => 'contact_documents',
            'is_active' => TRUE,
          ],
          [
            'id' => 'contribute',
            'is_active' => FALSE,
          ],
          [
            'id' => 'participant',
            'is_active' => TRUE,
          ],
          [
            'id' => 'mailing',
            'is_active' => FALSE,
          ],
          [
            'id' => 'activity',
            'is_active' => TRUE,
          ],
          [
            'id' => 'rel',
            'is_active' => TRUE,
          ],
          [
            'id' => 'group',
            'is_active' => TRUE,
          ],
          [
            'id' => 'note',
            'is_active' => TRUE,
          ],
          [
            'id' => 'tag',
            'is_active' => FALSE,
          ],
          [
            'id' => 'custom_4',
            'is_active' => FALSE,
          ],
          [
            'id' => 'log',
            'is_active' => TRUE,
          ],
          [
            'id' => 'custom_15',
            'is_active' => TRUE,
          ],
          [
            'id' => 'custom_17',
            'is_active' => TRUE,
          ],
          [
            'id' => 'custom_24',
            'is_active' => FALSE,
          ],
          [
            'id' => 'sites_exploites',
            'is_active' => FALSE,
          ],
        ],
        'settings' => [
          'sub_type_operator' => 'OR',
        ],
      ],
    ],
  ],
];
