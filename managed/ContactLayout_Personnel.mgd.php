<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'ContactLayout_Personnel',
    'entity' => 'ContactLayout',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('Personnel'),
        'contact_type' => 'Individual',
        'weight' => 4,
        'blocks' => [
          [
            [
              [
                'title' => E::ts('Type de contact'),
                'collapsible' => FALSE,
                'name' => 'profile.Type_de_contact_23',
                'collapsed' => FALSE,
                'showTitle' => FALSE,
              ],
              [
                'title' => E::ts('Employeur'),
                'collapsible' => FALSE,
                'name' => 'profile.Employeur',
                'collapsed' => FALSE,
                'showTitle' => FALSE,
              ],
              [
                'title' => E::ts('Informations Personnel'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.infos_personnel',
                'showTitle' => FALSE,
              ],
            ],
            [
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
              ],
              [
                'title' => E::ts('Téléphone'),
                'name' => 'core.Phone',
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
            'id' => 'contribute',
            'is_active' => 1,
            'icon' => 'crm-i fa-money',
          ],
          [
            'id' => 'participant',
            'is_active' => 1,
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
            'is_active' => 1,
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
            'id' => 'contact_documents',
            'is_active' => 1,
          ],
          [
            'id' => 'custom_4',
            'is_active' => 0,
            'icon' => 'crm-i fa-ambulance',
          ],
          [
            'id' => 'custom_15',
            'is_active' => FALSE,
          ],
          [
            'id' => 'custom_17',
            'is_active' => FALSE,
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
