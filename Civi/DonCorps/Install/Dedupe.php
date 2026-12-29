<?php
namespace Civi\DonCorps\Install;

use CRM_DonCorps_ExtensionUtil as E;

/**
 * Règles de dédoublonnage de don_corps.
 *
 * Les fichiers .mgd référencent les champs par table et colonne, qui varient
 * d'une installation à l'autre pour les champs personnalisés. Les règles sont
 * donc créées ici, à partir du nom des champs.
 *
 * Usages :
 * - Supervised   : lancée lors d'une création depuis l'interface ;
 * - Unsupervised : lancée lors d'une création en ligne ou d'un import ;
 * - General      : disponible pour une recherche de doublons manuelle.
 *
 * Un doublon est signalé quand la somme des poids des champs identiques
 * atteint le seuil du groupe de règles.
 */
class Dedupe {

  /**
   * Champs natifs utilisables dans les règles : nom => [table, colonne].
   *
   * Un nom absent de cette liste est cherché parmi les champs personnalisés.
   */
  private const NATIVE_FIELDS = [
    'first_name' => ['civicrm_contact', 'first_name'],
    'middle_name' => ['civicrm_contact', 'middle_name'],
    'last_name' => ['civicrm_contact', 'last_name'],
    'birth_date' => ['civicrm_contact', 'birth_date'],
    'gender_id' => ['civicrm_contact', 'gender_id'],
    'external_identifier' => ['civicrm_contact', 'external_identifier'],
    'organization_name' => ['civicrm_contact', 'organization_name'],
    'email' => ['civicrm_email', 'email'],
    // phone_numeric ne garde que les chiffres : la mise en forme est ignorée
    'phone' => ['civicrm_phone', 'phone_numeric'],
    'street_address' => ['civicrm_address', 'street_address'],
    'postal_code' => ['civicrm_address', 'postal_code'],
    'city' => ['civicrm_address', 'city'],
  ];

  /**
   * Installe toutes les règles de dédoublonnage de don_corps.
   */
  public static function install(): void {
    // Les règles existantes passent en "General", les nôtres prennent ensuite
    // les usages Supervised / Unsupervised
    self::setAllGeneral(['Individual', 'Organization']);

    // Individus (seuil 10) : un seul numéro identique (don, annulation ou décès),
    // ou nom + prénom + date de naissance identiques (4 + 3 + 3)
    $individualFields = [
      self::field('N_annulation', 10),
      self::field('N_de_don', 10),
      self::field('N_de_d_c_s', 10),
    ];
    self::saveRuleGroup('num_don_annulation_deces', 'Individual', 'Supervised', 10,
      E::ts('num don, annulation ou deces (supervisée)'), $individualFields);
    self::saveRuleGroup('numeros_don_annulation_dc_2', 'Individual', 'Unsupervised', 10,
      E::ts('num don, annulation ou deces (automatique)'), $individualFields);

    $individualFields = [
      self::field("first_name", 10),
      self::field('N_de_don', 20),
      self::field('last_name', 10),
    ];
    self::saveRuleGroup('Nom_Prenon_num_inscription', 'Individual', 'General', 15,
      E::ts('Nom Prenon num inscription'), $individualFields);


    // Organisations (seuil 20) : nom ou courriel identique
    $organizationFields = [
      self::field('organization_name', 20),
      self::field('email', 20),
    ];
    self::saveRuleGroup('OrganizationSupervised', 'Organization', 'Supervised', 20,
      E::ts('Nom ou courriel (supervisée)'), $organizationFields);
    self::saveRuleGroup('OrganizationUnsupervised', 'Organization', 'Unsupervised', 20,
      E::ts('Nom ou courriel (automatique)'), $organizationFields);
  }

  /**
   * Passe en usage "General" tous les groupes de règles des types de contact donnés.
   *
   * @param string[] $contactTypes
   */
  public static function setAllGeneral(array $contactTypes): void {
    civicrm_api4('DedupeRuleGroup', 'update', [
      'values' => ['used' => 'General'],
      'where' => [['contact_type', 'IN', $contactTypes]],
      'checkPermissions' => FALSE,
    ]);
  }

  /**
   * Crée ou met à jour un groupe de règles, puis remplace ses règles.
   *
   * @param array $fields Liste de [table, colonne] ou [table, colonne, poids]
   * @param int $defaultWeight Poids des règles qui n'en précisent pas
   * @return int id du groupe de règles
   */
  public static function saveRuleGroup(string $name, string $contactType, string $used,
                                       int $threshold, string $title, array $fields,
                                       int $defaultWeight = 10): int {
    $groupId = civicrm_api4('DedupeRuleGroup', 'save', [
      'records' => [[
        'name' => $name,
        'contact_type' => $contactType,
        'used' => $used,
        'threshold' => $threshold,
        'title' => $title,
      ]],
      'match' => ['name'],
      'checkPermissions' => FALSE,
    ])->first()['id'];

    // Remplace les règles existantes
    civicrm_api4('DedupeRule', 'delete', [
      'where' => [['dedupe_rule_group_id', '=', $groupId]],
      'checkPermissions' => FALSE,
    ]);

    $rules = [];
    foreach ($fields as $field) {
      $rules[] = [
        'dedupe_rule_group_id' => $groupId,
        'rule_table' => $field[0],
        'rule_field' => $field[1],
        'rule_weight' => $field[2] ?? $defaultWeight,
      ];
    }
    civicrm_api4('DedupeRule', 'save', [
      'records' => $rules,
      'checkPermissions' => FALSE,
    ]);

    $list = implode(', ', array_map(
      fn($r) => "{$r['rule_table']}.{$r['rule_field']} (poids {$r['rule_weight']})",
      $rules
    ));
    \Civi::log()->info("don_corps : dédoublonnage $name (id $groupId, $used, seuil $threshold) : $list");

    return $groupId;
  }

  /**
   * Table, colonne et poids d'un champ natif ou personnalisé, à partir de son nom.
   *
   * Si un champ personnalisé porte le nom d'un champ natif, le natif est
   * retenu : appeler alors customField() directement.
   *
   * @param int|null $weight Poids de la règle (NULL : poids par défaut du groupe)
   * @return array [table, colonne, poids]
   * @throws \CRM_Core_Exception si le champ n'est ni natif ni personnalisé
   */
  public static function field(string $name, ?int $weight = NULL): array {
    if (isset(self::NATIVE_FIELDS[$name])) {
      [$table, $column] = self::NATIVE_FIELDS[$name];
      return [$table, $column, $weight];
    }
    return self::customField($name, $weight);
  }

  /**
   * Table, colonne et poids d'un champ personnalisé, à partir de son nom.
   *
   * @param int|null $weight Poids de la règle (NULL : poids par défaut du groupe)
   * @return array [table, colonne, poids]
   * @throws \CRM_Core_Exception si le champ n'existe pas
   */
  public static function customField(string $name, ?int $weight = NULL): array {
    $field = civicrm_api4('CustomField', 'get', [
      'select' => ['column_name', 'custom_group_id.table_name'],
      'where' => [['name', '=', $name]],
      'checkPermissions' => FALSE,
    ])->first();

    if (!$field) {
      throw new \CRM_Core_Exception("don_corps : champ '$name' introuvable pour le dédoublonnage");
    }
    return [$field['custom_group_id.table_name'], $field['column_name'], $weight];
  }

}

