<?php
namespace Civi\DonCorps\Ocr;

use Civi\Api4\Activity;
use Civi\Api4\Address;
use Civi\Api4\Contact;
use Civi\Api4\Email;
use Civi\Api4\InscriptionOcr;
use Civi\Api4\Phone;
use Civi\Api4\Relationship;
use Civi\Api4\RelationshipType;

/**
 * Création des contacts après validation : donneur (sous-type Donateur), personnes de
 * confiance (sous-type Proches), relations, et formulaire PDF joint à une activité.
 */
class Import {

  /**
   * Recherche des contacts déjà présents qui ressemblent à chaque personne lue.
   * @return array section => [[id, display_name, birth_date, ville, sous_types], ...]
   */
  public static function doublons(array $sections, array $mapping): array {
    $res = [];
    foreach ($sections as $sid => $sec) {
      if (!$sec['presente']) {
        continue;
      }
      $valeurs = [];
      foreach ($sec['champs'] as $c) {
        if (in_array($c['cible'], ['first_name', 'last_name'], TRUE) && $c['valeur'] !== '') {
          $valeurs[$c['cible']] = $c['valeur'];
        }
        if ($c['cible'] === 'courriel.email' && $c['valeur'] !== '') {
          $valeurs['email_primary.email'] = $c['valeur'];
        }
        if ($c['cible'] === 'birth_date' && $c['valeur'] !== '') {
          try {
            $valeurs['birth_date'] = Correspondance::convertir(['type' => 'date', 'libelle' => ''], $c['valeur']);
          }
          catch (\Throwable $e) {
          }
        }
      }
      if (empty($valeurs['last_name'])) {
        continue;
      }
      $valeurs['contact_type'] = 'Individual';
      try {
        $ids = Contact::getDuplicates(FALSE)
          ->setDedupeRule($mapping['sections'][$sid]['regle_doublons'] ?? 'Individual.Supervised')
          ->setValues($valeurs)
          ->execute()->column('id');
      }
      catch (\Throwable $e) {
        $ids = [];
      }
      if (!$ids) {
        continue;
      }
      $res[$sid] = Contact::get(FALSE)
        ->addSelect('id', 'display_name', 'birth_date', 'address_primary.city', 'contact_sub_type')
        ->addWhere('id', 'IN', $ids)
        ->setLimit(10)
        ->execute()->getArrayCopy();
    }
    return $res;
  }

  /**
   * @param int $id inscription OCR
   * @param array $valeurs cle du champ ("section|n") => valeur validée
   * @param array $personnes section => "nouveau" | id d'un contact existant à mettre à jour
   * @return int id du donneur
   */
  public static function importer(int $id, array $valeurs, array $personnes): int {
    $mapping = Correspondance::charger();
    $ins = InscriptionOcr::get(FALSE)->addWhere('id', '=', $id)->execute()->single();
    if ($ins['statut'] !== 'a_valider') {
      throw new \CRM_Core_Exception('Cette inscription a déjà été traitée.');
    }
    $tx = new \CRM_Core_Transaction();
    try {
      $contacts = [];
      foreach ($mapping['sections'] as $sid => $sec) {
        $donnees = self::donneesSection($sid, $sec, $valeurs);
        if ($sid !== 'donneur' && empty($donnees['contact']['last_name'])) {
          continue;                       // personne de confiance non renseignée
        }
        $contacts[$sid] = self::enregistrerPersonne($donnees, $sec, $personnes[$sid] ?? 'nouveau', $mapping);
      }
      if (empty($contacts['donneur'])) {
        throw new \CRM_Core_Exception('Le nom du donneur est obligatoire.');
      }
      $donneur = $contacts['donneur'];
      foreach ($mapping['sections'] as $sid => $sec) {
        if (!empty($sec['relation']) && !empty($contacts[$sid])) {
          self::relation($donneur, $contacts[$sid], $sec['relation']);
        }
      }
      self::activite($donneur, $ins, $mapping);
      InscriptionOcr::update(FALSE)->addWhere('id', '=', $id)
        ->setValues(['statut' => 'valide', 'contact_id' => $donneur, 'erreur' => NULL])
        ->execute();
    }
    catch (\Throwable $e) {
      $tx->rollback();
      throw $e;
    }
    $tx->commit();
    \CRM_DonCorps_BAO_InscriptionOcr::nettoyer($id);   // les pages ne servent plus
    return $donneur;
  }

  /** Répartit les valeurs validées d'une section : contact, adresse, téléphone, courriel. */
  private static function donneesSection(string $sid, array $sec, array $valeurs): array {
    $d = ['contact' => [], 'adresse' => [], 'telephone' => [], 'courriel' => []];
    foreach ($sec['champs'] as $i => $ch) {
      if (Correspondance::aCompleter($ch['cible'])) {
        continue;
      }
      $v = Correspondance::convertir($ch, $valeurs["$sid|$i"] ?? NULL);
      if ($v === NULL) {
        continue;
      }
      [$groupe, $champ] = str_contains($ch['cible'], '.') && preg_match('/^(adresse|telephone|courriel)\./', $ch['cible'])
        ? explode('.', $ch['cible'], 2) : ['contact', $ch['cible']];
      $d[$groupe][$champ] = $v;
    }
    return $d;
  }

  private static function enregistrerPersonne(array $d, array $sec, $choix, array $mapping): int {
    $valeurs = $d['contact'];
    $sousType = $sec['sous_type'] ?? NULL;
    if (is_numeric($choix) && (int) $choix > 0) {
      $cid = (int) $choix;
      $existant = Contact::get(FALSE)->addSelect('contact_sub_type')->addWhere('id', '=', $cid)
        ->execute()->single();
      $types = (array) ($existant['contact_sub_type'] ?? []);
      if ($sousType && !in_array($sousType, $types, TRUE)) {
        $valeurs['contact_sub_type'] = array_merge($types, [$sousType]);
      }
      if ($valeurs) {
        Contact::update(FALSE)->addWhere('id', '=', $cid)->setValues($valeurs)->execute();
      }
    }
    else {
      $valeurs['contact_type'] = 'Individual';
      if ($sousType) {
        $valeurs['contact_sub_type'] = [$sousType];
      }
      $cid = (int) Contact::create(FALSE)->setValues($valeurs)->execute()->first()['id'];
    }
    $lieu = $mapping['adresse']['type_lieu'] ?? 'Home';
    if (!empty($d['adresse']['street_address']) || !empty($d['adresse']['city'])) {
      self::adresse($cid, $d['adresse'], $lieu, $mapping['adresse']['pays'] ?? NULL);
    }
    if (!empty($d['telephone']['phone'])) {
      self::telephone($cid, $d['telephone']['phone'], $lieu);
    }
    if (!empty($d['courriel']['email'])) {
      self::courriel($cid, $d['courriel']['email'], $lieu);
    }
    return $cid;
  }

  private static function adresse(int $cid, array $a, string $lieu, ?string $pays): void {
    // adresse sur plusieurs lignes : 1re ligne = rue, la suite = complément
    $lignes = preg_split('/\R/', trim($a['street_address'] ?? '')) ?: [''];
    $valeurs = [
      'contact_id' => $cid,
      'location_type_id:name' => $lieu,
      'street_address' => array_shift($lignes),
      'supplemental_address_1' => implode(', ', $lignes) ?: NULL,
      'postal_code' => $a['postal_code'] ?? NULL,
      'city' => $a['city'] ?? NULL,
    ];
    if ($pays) {
      $valeurs['country_id:name'] = $pays;
    }
    $deja = Address::get(FALSE)->addWhere('contact_id', '=', $cid)
      ->addWhere('street_address', '=', $valeurs['street_address'])
      ->addWhere('postal_code', '=', $valeurs['postal_code'])
      ->selectRowCount()->execute()->count();
    if (!$deja) {
      $valeurs['is_primary'] = !Address::get(FALSE)->addWhere('contact_id', '=', $cid)
        ->selectRowCount()->execute()->count();
      Address::create(FALSE)->setValues($valeurs)->execute();
    }
  }

  private static function telephone(int $cid, string $tel, string $lieu): void {
    $chiffres = preg_replace('/\D/', '', $tel);
    foreach (Phone::get(FALSE)->addSelect('phone')->addWhere('contact_id', '=', $cid)->execute() as $p) {
      if (preg_replace('/\D/', '', $p['phone']) === $chiffres) {
        return;
      }
    }
    Phone::create(FALSE)->setValues([
      'contact_id' => $cid,
      'phone' => $tel,
      'location_type_id:name' => $lieu,
      'phone_type_id:name' => preg_match('/^0[67]/', $chiffres) ? 'Mobile' : 'Phone',
    ])->execute();
  }

  private static function courriel(int $cid, string $email, string $lieu): void {
    $deja = Email::get(FALSE)->addWhere('contact_id', '=', $cid)->addWhere('email', '=', $email)
      ->selectRowCount()->execute()->count();
    if (!$deja) {
      Email::create(FALSE)->setValues([
        'contact_id' => $cid,
        'email' => $email,
        'location_type_id:name' => $lieu,
      ])->execute();
    }
  }

  /** Relation « a pour personne de confiance » (donneur -> référent), sans doublon. */
  private static function relation(int $donneur, int $referent, string $type): void {
    $rt = RelationshipType::get(FALSE)
      ->addSelect('id')
      ->addClause('OR', ['name_a_b', '=', $type], ['label_a_b', '=', $type])
      ->execute()->first();
    if (!$rt) {
      throw new \CRM_Core_Exception("Type de relation introuvable : « $type » (fichier de correspondance)");
    }
    $deja = Relationship::get(FALSE)
      ->addWhere('contact_id_a', '=', $donneur)
      ->addWhere('contact_id_b', '=', $referent)
      ->addWhere('relationship_type_id', '=', $rt['id'])
      ->selectRowCount()->execute()->count();
    if (!$deja) {
      Relationship::create(FALSE)->setValues([
        'contact_id_a' => $donneur,
        'contact_id_b' => $referent,
        'relationship_type_id' => $rt['id'],
        'is_active' => TRUE,
      ])->execute();
    }
  }

  /** Activité sur le donneur, avec le PDF du formulaire joint. */
  private static function activite(int $donneur, array $ins, array $mapping): void {
    $act = $mapping['activite'] ?? [];
    if (Correspondance::aCompleter($act['type'] ?? NULL)) {
      return;
    }
    $aid = Activity::create(FALSE)->setValues([
      'activity_type_id:name' => $act['type'],
      'subject' => $act['sujet'] ?? 'Formulaire d\'inscription',
      'source_contact_id' => \CRM_Core_Session::getLoggedInContactID() ?: $donneur,
      'target_contact_id' => [$donneur],
      'status_id:name' => 'Completed',
      'activity_date_time' => date('Y-m-d H:i:s'),
    ])->execute()->first()['id'];
    if (!empty($act['joindre_pdf']) && is_file($ins['chemin'])) {
      civicrm_api3('Attachment', 'create', [
        'entity_table' => 'civicrm_activity',
        'entity_id' => $aid,
        'name' => $ins['nom_fichier'] ?: 'formulaire.pdf',
        'mime_type' => 'application/pdf',
        'content' => file_get_contents($ins['chemin']),
      ]);
    }
  }

}
