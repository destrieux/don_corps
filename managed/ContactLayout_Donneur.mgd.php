<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'ContactLayout_Donneur',
    'entity' => 'ContactLayout',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('Donneur'),
        'contact_type' => 'Individual',
        'contact_sub_type' => ['Donateur'],
        'weight' => 2,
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
                'title' => E::ts('Dates naissance et décès'),
                'collapsible' => FALSE,
                'name' => 'profile.Dates_naissance_et_d_c_s_17',
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Adresse'),
                'name' => 'core.Address',
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Vérification adresse'),
                'collapsible' => FALSE,
                'name' => 'profile.Profil_sans_nom_20',
                'collapsed' => FALSE,
                'showTitle' => FALSE,
              ],
              [
                'title' => E::ts('Courriel'),
                'name' => 'core.Email',
              ],
              [
                'title' => E::ts('Téléphone'),
                'name' => 'core.Phone',
              ],
              [
                'title' => E::ts('Antécédents médicaux'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.Ant_c_dents_m_dicaux',
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Demande d\'information'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.Demandeur_information',
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Promesse de don'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.Promesse_de_don',
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Annulation'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.Annulation',
                'showTitle' => TRUE,
              ],
            ],
            [
              [
                'title' => E::ts('Prise en charge au décès'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.Prise_en_charge_au_d_c_s',
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('En cas de transfert vers un autre centre'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.Transfert_vers_autre_centre',
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('CESP'),
                'collapsible' => FALSE,
                'name' => 'profile.CESP_29',
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Opérations funéraires réalisées'),
                'collapsible' => FALSE,
                'name' => 'profile.Op_rations_fun_raires_r_alis_es_30',
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('Restitution'),
                'collapsible' => FALSE,
                'name' => 'profile.Restitution_28',
                'collapsed' => FALSE,
                'showTitle' => TRUE,
              ],
              [
                'title' => E::ts('champs caches'),
                'collapsible' => FALSE,
                'collapsed' => FALSE,
                'name' => 'custom.champs_caches',
                'showTitle' => FALSE,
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
            'id' => 'note',
            'is_active' => 1,
          ],
          [
            'id' => 'tag',
            'is_active' => 1,
          ],
          [
            'id' => 'group',
            'is_active' => 1,
          ],
          [
            'id' => 'log',
            'is_active' => 1,
          ],
          [
            'id' => 'custom_4',
            'is_active' => 1,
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
            'is_active' => TRUE,
          ],
        ],
        'settings' => [
          'sub_type_operator' => 'OR',
        ],
      ],
    ],
  ],
];
