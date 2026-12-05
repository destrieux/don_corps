<?php
use CRM_DonCorps_ExtensionUtil as E;

return [
  'description' => E::ts('Particulier tab display for sites'),
  'type' => 'search',
  'permission' => [
    'access all custom data',
  ],
  'title' => E::ts('sites'),
  'placement_filters' => [
    'contact_type' => ['Donateur'],
  ],
  'placement' => [
    'contact_summary_tab',
  ],
];
