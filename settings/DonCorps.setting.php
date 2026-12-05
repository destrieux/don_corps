<?php
// Paramètres de l'extension don_corps (chargés par le mixin setting-php@1).
return [
  'don_corps_centre_labo' => [
    'name' => 'don_corps_centre_labo',
    'type' => 'String',
    'html_type' => 'select',
    'pseudoconstant' => [
      'optionGroupName' => 'centre_de_don_20210419175120',
      'keyColumn' => 'name',
    ],
    'default' => '',
    'add' => '1.0',
    'title' => 'Centre de don du labo',
    'description' => "Nom de l'option du groupe « Centre de don » qui correspond au labo de cette base (ex. Tours). Vide : centre qui compte le plus de donateurs.",
    'is_domain' => 1,
    'is_contact' => 0,
  ],
];
