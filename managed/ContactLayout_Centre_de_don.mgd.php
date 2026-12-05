<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'ContactLayout_Centre_de_don',
    'entity' => 'ContactLayout',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('Centre de don'),
        'contact_type' => 'Organization',
        'weight' => 8,
        'blocks' => [
          [
            [
              [
                'title' => E::ts('CDC admin'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.CDC_admin',
                'showTitle' => FALSE,
              ],
              [
                'title' => E::ts('Adresse'),
                'name' => 'core.Address',
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Courriel'),
                'name' => 'core.Email',
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Téléphone'),
                'name' => 'core.Phone',
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
            ],
          ],
        ],
        'tabs' => [
          [
            'id' => 'summary',
            'is_active' => 1,
          ],
          [
            'id' => 'contact_documents',
            'is_active' => 1,
          ],
          [
            'id' => 'contribute',
            'is_active' => 0,
            'icon' => 'crm-i fa-money',
          ],
          [
            'id' => 'participant',
            'is_active' => 0,
            'icon' => 'crm-i fa-users',
          ],
          [
            'id' => 'mailing',
            'is_active' => 1,
          ],
          [
            'id' => 'activity',
            'is_active' => 1,
          ],
          [
            'id' => 'rel',
            'is_active' => 0,
          ],
          [
            'id' => 'group',
            'is_active' => 1,
          ],
          [
            'id' => 'note',
            'is_active' => 1,
          ],
          [
            'id' => 'tag',
            'is_active' => 1,
          ],
          [
            'id' => 'log',
            'is_active' => 1,
          ],
          [
            'id' => 'custom_4',
            'is_active' => 0,
            'icon' => 'crm-i fa-ambulance',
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
