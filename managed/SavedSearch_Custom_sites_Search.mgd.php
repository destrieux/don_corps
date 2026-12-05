<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  [
    'name' => 'SavedSearch_Custom_sites_Search',
    'entity' => 'SavedSearch',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Custom_sites_Search',
        'label' => E::ts('sites Search'),
        'api_entity' => 'Custom_sites',
        'api_params' => [
          'version' => 4,
          'select' => ['Oeil_droit', 'Oeil_gauche', 'id', 'entity_id'],
          'join' => [],
        ],
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'SavedSearch_Custom_sites_Search_SearchDisplay_Custom_sites_Tab',
    'entity' => 'SearchDisplay',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Custom_sites_Tab',
        'label' => E::ts('sites'),
        'saved_search_id.name' => 'Custom_sites_Search',
        'type' => 'table',
        'settings' => [
          'placeholder' => 5,
          'columns' => [
            [
              'type' => 'field',
              'key' => 'Oeil_droit:label',
              'label' => E::ts('Oeil droit'),
              'sortable' => TRUE,
              'break' => TRUE,
            ],
            [
              'type' => 'field',
              'key' => 'Oeil_gauche:label',
              'label' => E::ts('Oeil gauche'),
              'sortable' => TRUE,
              'break' => TRUE,
            ],
            [
              'size' => 'btn-xs',
              'links' => [
                [
                  'entity' => 'Custom_sites',
                  'action' => 'view',
                  'target' => 'crm-popup',
                  'icon' => 'fa-eye',
                  'text' => E::ts('Consulter'),
                  'style' => 'default',
                ],
                [
                  'entity' => 'Custom_sites',
                  'action' => 'update',
                  'target' => 'crm-popup',
                  'icon' => 'fa-pencil',
                  'text' => E::ts('Modifier'),
                  'style' => 'default',
                ],
                [
                  'entity' => 'Custom_sites',
                  'task' => 'delete',
                  'target' => 'crm-popup',
                  'icon' => 'fa-trash',
                  'text' => E::ts('Supprimer'),
                  'style' => 'danger',
                ],
              ],
              'type' => 'buttons',
              'alignment' => 'text-right',
            ],
          ],
          'pager' => [
            'show_count' => TRUE,
            'expose_limit' => TRUE,
            'hide_single' => TRUE,
          ],
          'headerCount' => TRUE,
          'actions' => TRUE,
          'classes' => ['table', 'table-striped'],
          'actions_display_mode' => 'menu',
          'colno' => '3',
          'toolbar' => [
            [
              'action' => 'add',
              'entity' => 'Custom_sites',
              'text' => E::ts('Ajouter sites'),
              'icon' => 'fa-plus',
              'style' => 'default',
              'target' => 'crm-popup',
              'join' => '',
              'task' => '',
            ],
          ],
        ],
      ],
      'match' => [
        'saved_search_id',
        'name',
      ],
    ],
  ],
];
