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

  /** Règle de doublons utilisée si la section n'en indique pas. */
  const REGLE_DEFAUT = 'Nom_Prenon_num_inscription';

  /**
   * Recherche des contacts déjà présents qui ressemblent à chaque personne lue, avec la
   * règle de dédoublonnage de la section (« regle_doublons » du fichier de correspondance).
   * @return array section => [[id, display_name, birth_date, ville, sous_types], ...]
   */
  public static function doublons(array $sections, array $mapping): array {
    $res = [];
    foreach ($sections as $sid => $sec) {
      if (!$sec['presente'] || empty($mapping['sections'][$sid])) {
        continue;
      }
      $valeurs = [];
      foreach ($sec['champs'] as $c) {
        $valeurs[$c['cle']] = $c['valeur'];
      }
      $d = self::donneesSection($sid, $mapping['sections'][$sid], $valeurs, TRUE);
      $trouves = self::chercherDoublons($sid, $d, $mapping);
      if ($trouves) {
        $res[$sid] = $trouves;
      }
    }
    return $res;
  }

  /**
   * Contacts existants correspondant aux valeurs d'une personne, selon la règle de
   * dédoublonnage (toutes les valeurs du contact sont transmises : nom, prénom, n° de
   * carte, date de naissance…, plus le courriel).
   */
  public static function chercherDoublons(string $sid, array $d, array $mapping): array {
    $valeurs = $d['contact'];
    if (empty($valeurs['last_name'])) {
      return [];
    }
    if (!empty($d['courriel']['email'])) {
      $valeurs['email_primary.email'] = $d['courriel']['email'];
    }
    if (!empty($d['telephone']['phone'])) {
      $valeurs['phone_primary.phone'] = $d['telephone']['phone'];
    }
    foreach (['street_address', 'postal_code', 'city'] as $k) {
      if (!empty($d['adresse'][$k])) {
        $valeurs["address_primary.$k"] = $d['adresse'][$k];
      }
    }
    $valeurs['contact_type'] = 'Individual';
    $regle = $mapping['sections'][$sid]['regle_doublons'] ?? self::REGLE_DEFAUT;
    try {
      $ids = Contact::getDuplicates(FALSE)
        ->setDedupeRule($regle)
        ->setValues($valeurs)
        ->execute()->column('id');
    }
    catch (\Throwable $e) {
      \Civi::log()->warning("OCR : recherche de doublons impossible avec la règle « $regle » : " . $e->getMessage());
      return [];
    }
    if (!$ids) {
      return [];
    }
    $liste = Contact::get(FALSE)
      ->addSelect('id', 'display_name', 'birth_date', 'address_primary.city', 'contact_sub_type')
      ->addWhere('id', 'IN', $ids)
      ->setLimit(10)
      ->execute()->getArrayCopy();
    foreach ($liste as &$c) {
      $c['url'] = \CRM_Utils_System::url('civicrm/contact/view', "reset=1&cid={$c['id']}", TRUE, NULL, FALSE);
    }
    return $liste;
  }

  /**
   * Valeurs actuelles d'un contact existant, dans la forme affichée à la validation,
   * pour chaque champ de la section : cle => valeur (dates JJ/MM/AAAA, choix -> clé de case).
   */
  public static function valeursBase(int $cid, string $sid, array $mapping): array {
    $sec = $mapping['sections'][$sid] ?? NULL;
    if (!$sec) {
      return [];
    }
    $coord = [
      'adresse.street_address' => 'address_primary.street_address',
      'adresse.postal_code' => 'address_primary.postal_code',
      'adresse.city' => 'address_primary.city',
      'telephone.phone' => 'phone_primary.phone',
      'courriel.email' => 'email_primary.email',
    ];
    $select = ['id', 'address_primary.supplemental_address_1'];
    foreach ($sec['champs'] as $ch) {
      if (!Correspondance::aCompleter($ch['cible']) && empty($ch['suit'])) {
        $select[] = $coord[$ch['cible']] ?? $ch['cible'];
      }
    }
    $c = Contact::get(FALSE)->setSelect(array_values(array_unique($select)))
      ->addWhere('id', '=', $cid)->execute()->first();
    if (!$c) {
      return [];
    }
    $res = [];
    foreach ($sec['champs'] as $i => $ch) {
      if (Correspondance::aCompleter($ch['cible']) || !empty($ch['suit'])) {
        continue;
      }
      $v = $c[$coord[$ch['cible']] ?? $ch['cible']] ?? NULL;
      if ($ch['cible'] === 'adresse.street_address' && !empty($c['address_primary.supplemental_address_1'])) {
        $v = trim($v . "\n" . $c['address_primary.supplemental_address_1']);
      }
      if (is_array($v)) {
        $v = implode(', ', $v);
      }
      if ($v === NULL || $v === '') {
        $res["$sid|$i"] = '';
        continue;
      }
      if (isset($ch['choix'])) {
        $cle = array_search((string) (is_bool($v) ? (int) $v : $v), array_map('strval', $ch['choix']), TRUE);
        $v = $cle === FALSE ? (string) $v : (string) $cle;
      }
      elseif (($ch['type'] ?? '') === 'date' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $v, $m)) {
        $v = "$m[3]/$m[2]/$m[1]";
      }
      $res["$sid|$i"] = (string) $v;
    }
    return $res;
  }

  /**
   * @param int $id inscription OCR
   * @param array $valeurs cle du champ ("section|n") => valeur validée
   * @param array $personnes section => "nouveau" | "nouveau_force" | id d'un contact existant
   * @param array $choix cle du champ => "lu" (importer la valeur lue) | "base" (garder la valeur
   *   de la base) | "ajout" (téléphone, courriel, adresse : ajouter une valeur supplémentaire)
   * @return int id du donneur
   */
  public static function importer(int $id, array $valeurs, array $personnes, array $choix = []): int {
    $mapping = Correspondance::charger();
    $ins = InscriptionOcr::get(FALSE)->addWhere('id', '=', $id)->execute()->single();
    if ($ins['statut'] !== 'a_valider') {
      throw new \CRM_Core_Exception('Cette inscription a déjà été traitée.');
    }
    $tx = new \CRM_Core_Transaction();
    try {
      $contacts = [];
      $doublonsTrouves = [];
      foreach ($mapping['sections'] as $sid => $sec) {
        if ($sid !== 'donneur' && ($personnes[$sid] ?? NULL) === 'ignorer') {
          continue;                       // « ne pas créer de contact »
        }
        $donnees = self::donneesSection($sid, $sec, $valeurs, FALSE, $choix);
        if ($sid !== 'donneur' && empty($donnees['contact']['last_name'])) {
          continue;                       // personne de confiance non renseignée
        }
        // « nouveau » choisi : on revérifie avec les valeurs corrigées (règle de doublons)
        $personne = $personnes[$sid] ?? 'nouveau';
        if ($personne === 'nouveau') {
          $trouves = self::chercherDoublons($sid, $donnees, $mapping);
          if ($trouves) {
            $doublonsTrouves[$sid] = $trouves;
            continue;
          }
        }
        // numéro de carte déjà attribué à un autre contact ?
        foreach ($sec['champs'] as $ch) {
          $num = $donnees['contact'][$ch['cible']] ?? NULL;
          if (!empty($ch['masque_carte']) && $num) {
            $autres = Numerotation::dejaAttribue($ch['cible'], $num, is_numeric($personne) ? (int) $personne : 0);
            if ($autres) {
              throw new \CRM_Core_Exception("Le numéro de carte $num est déjà attribué à {$autres[0]['display_name']} (#{$autres[0]['id']}). "
                . 'Corrigez-le, ou rechargez la page pour obtenir un nouveau numéro proposé.');
            }
          }
        }
        $contacts[$sid] = self::enregistrerPersonne($donnees, $sec, $personne, $mapping);
        if ($sid === 'donneur') {
          $donneesDonneur = $donnees['contact'];
        }
      }
      if (!empty($doublonsTrouves)) {
        throw new DoublonsException($doublonsTrouves, $mapping);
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
      // PDF renommé « n°carte_nom_prénom.pdf » (parties définies dans le fichier de correspondance)
      $nom = self::nomFichier($donneesDonneur ?? [], $mapping) ?: $ins['nom_fichier'];
      $ins['nom_fichier'] = $nom;
      self::activite($donneur, $ins, $mapping, $valeurs);
      InscriptionOcr::update(FALSE)->addWhere('id', '=', $id)
        ->setValues(['statut' => 'valide', 'contact_id' => $donneur, 'erreur' => NULL, 'nom_fichier' => $nom])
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

  /**
   * Nom du PDF à partir des champs du donneur listés dans activite.nom_fichier
   * (par défaut : n° de carte, nom, prénom), ex. 37-2024-00153_DUPONT_Marie.pdf.
   * Seuls lettres, chiffres, « - » et « . » sont gardés (« # », « / », espaces -> « - »).
   */
  public static function nomFichier(array $contact, array $mapping): ?string {
    $parties = $mapping['activite']['nom_fichier'] ?? ['Promesse_de_don.N_de_don', 'last_name', 'first_name'];
    $morceaux = [];
    foreach ($parties as $cible) {
      $v = trim((string) ($contact[$cible] ?? ''));
      if ($v === '') {
        continue;
      }
      $v = preg_replace('/[^\p{L}\p{N}.\-]+/u', '-', $v);
      $morceaux[] = trim(preg_replace('/-{2,}/', '-', $v), '-.');
    }
    $morceaux = array_filter($morceaux);
    return $morceaux ? implode('_', $morceaux) . '.pdf' : NULL;
  }

  /** Répartit les valeurs validées d'une section : contact, adresse, téléphone, courriel. */
  private static function donneesSection(string $sid, array $sec, array $valeurs, bool $tolerant = FALSE, array $choix = []): array {
    $d = ['contact' => [], 'adresse' => [], 'telephone' => [], 'courriel' => [],
      'modes' => ['adresse' => NULL, 'telephone' => NULL, 'courriel' => NULL]];
    foreach ($sec['champs'] as $i => $ch) {
      if (Correspondance::aCompleter($ch['cible'])) {
        continue;
      }
      if (!empty($ch['suit'])) {
        // ex. civilité déduite du genre ; « Garder » sur le genre garde aussi la civilité
        $j = array_search($ch['suit'], array_column($sec['champs'], 'cible'), TRUE);
        if ($j === FALSE || ($choix["$sid|$j"] ?? NULL) === 'base') {
          continue;
        }
        $v = Correspondance::deduire($ch, $valeurs["$sid|$j"] ?? NULL);
        if ($v !== NULL) {
          $d['contact'][$ch['cible']] = $v;
        }
        continue;
      }
      $mode = $choix["$sid|$i"] ?? NULL;
      if (preg_match('/^(adresse|telephone|courriel)\./', $ch['cible'], $g) && in_array($mode, ['lu', 'ajout'], TRUE)) {
        // « ajout » l'emporte : une adresse en partie ajoutée devient une nouvelle adresse
        $d['modes'][$g[1]] = ($d['modes'][$g[1]] === 'ajout' || $mode === 'ajout') ? 'ajout' : 'remplacer';
      }
      if ($mode === 'base') {
        continue;                         // valeur de la base gardée : rien à écrire
      }
      try {
        $v = Correspondance::convertir($ch, $valeurs["$sid|$i"] ?? NULL);
      }
      catch (\CRM_Core_Exception $e) {
        if (!$tolerant) {
          throw $e;
        }
        $v = NULL;                        // date invalide : ignorée pour la recherche
      }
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
    $lieuSup = $mapping['adresse']['type_lieu_supplementaire'] ?? 'Other';
    $modes = $d['modes'] ?? [];
    if (array_filter($d['adresse'])) {
      self::adresse($cid, $d['adresse'], $lieu, $mapping['adresse']['pays'] ?? NULL, $modes['adresse'] ?? NULL, $lieuSup);
    }
    if (!empty($d['telephone']['phone'])) {
      self::telephone($cid, $d['telephone']['phone'], $lieu, $modes['telephone'] ?? NULL, $lieuSup);
    }
    if (!empty($d['courriel']['email'])) {
      self::courriel($cid, $d['courriel']['email'], $lieu, $modes['courriel'] ?? NULL, $lieuSup);
    }
    return $cid;
  }

  /**
   * Adresse. $mode : NULL (contact nouveau ou pas de différence : ajoutée si absente),
   * "remplacer" (l'adresse principale reçoit les valeurs importées), "ajout" (nouvelle
   * adresse, non principale, de type $lieuSup).
   */
  private static function adresse(int $cid, array $a, string $lieu, ?string $pays, ?string $mode = NULL, string $lieuSup = 'Other'): void {
    $valeurs = [];
    if (isset($a['street_address'])) {
      // adresse sur plusieurs lignes : 1re ligne = rue, la suite = complément
      $lignes = preg_split('/\R/', trim($a['street_address'])) ?: [''];
      $valeurs['street_address'] = array_shift($lignes);
      $valeurs['supplemental_address_1'] = implode(', ', $lignes) ?: NULL;
    }
    foreach (['postal_code', 'city'] as $k) {
      if (isset($a[$k])) {
        $valeurs[$k] = $a[$k];
      }
    }
    if ($pays) {
      $valeurs['country_id:name'] = $pays;
    }
    $principale = Address::get(FALSE)->addSelect('id')->addWhere('contact_id', '=', $cid)
      ->addWhere('is_primary', '=', TRUE)->execute()->first();
    if ($mode === 'remplacer' && $principale) {
      Address::update(FALSE)->addWhere('id', '=', $principale['id'])->setValues($valeurs)->execute();
      return;
    }
    if ($mode !== 'ajout' && isset($valeurs['street_address'])) {
      $deja = Address::get(FALSE)->addWhere('contact_id', '=', $cid)
        ->addWhere('street_address', '=', $valeurs['street_address'])
        ->addWhere('postal_code', '=', $valeurs['postal_code'] ?? NULL)
        ->selectRowCount()->execute()->count();
      if ($deja) {
        return;
      }
    }
    Address::create(FALSE)->setValues($valeurs + [
      'contact_id' => $cid,
      'location_type_id:name' => ($mode === 'ajout' && $principale) ? $lieuSup : $lieu,
      'is_primary' => !$principale,
    ])->execute();
  }

  /** Téléphone : même logique que l'adresse (remplacer le principal, ou en ajouter un). */
  private static function telephone(int $cid, string $tel, string $lieu, ?string $mode = NULL, string $lieuSup = 'Other'): void {
    $chiffres = preg_replace('/\D/', '', $tel);
    $type = preg_match('/^0[67]/', $chiffres) ? 'Mobile' : 'Phone';
    $principal = NULL;
    foreach (Phone::get(FALSE)->addSelect('id', 'phone', 'is_primary')->addWhere('contact_id', '=', $cid)->execute() as $p) {
      if (preg_replace('/\D/', '', $p['phone']) === $chiffres) {
        return;                           // déjà présent
      }
      if ($p['is_primary']) {
        $principal = $p;
      }
    }
    if ($mode === 'remplacer' && $principal) {
      Phone::update(FALSE)->addWhere('id', '=', $principal['id'])
        ->setValues(['phone' => $tel, 'phone_type_id:name' => $type])->execute();
      return;
    }
    Phone::create(FALSE)->setValues([
      'contact_id' => $cid,
      'phone' => $tel,
      'location_type_id:name' => ($mode === 'ajout' && $principal) ? $lieuSup : $lieu,
      'phone_type_id:name' => $type,
      'is_primary' => !$principal,
    ])->execute();
  }

  /** Courriel : même logique que l'adresse. */
  private static function courriel(int $cid, string $email, string $lieu, ?string $mode = NULL, string $lieuSup = 'Other'): void {
    $principal = NULL;
    foreach (Email::get(FALSE)->addSelect('id', 'email', 'is_primary')->addWhere('contact_id', '=', $cid)->execute() as $e) {
      if (strcasecmp($e['email'], $email) === 0) {
        return;
      }
      if ($e['is_primary']) {
        $principal = $e;
      }
    }
    if ($mode === 'remplacer' && $principal) {
      Email::update(FALSE)->addWhere('id', '=', $principal['id'])->setValues(['email' => $email])->execute();
      return;
    }
    Email::create(FALSE)->setValues([
      'contact_id' => $cid,
      'email' => $email,
      'location_type_id:name' => ($mode === 'ajout' && $principal) ? $lieuSup : $lieu,
      'is_primary' => !$principal,
    ])->execute();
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
  /**
   * PDF à joindre : les valeurs des champs « tamponner » restés vides sur le formulaire
   * (date d'acceptation, n° de carte…) y sont écrites à l'emplacement de leur zone, par le
   * service OCR. En cas d'échec, le PDF d'origine est joint et un avertissement s'affiche.
   */
  private static function pdfFinal(array $ins, array $mapping, array $valeurs): string {
    $pdf = (string) file_get_contents($ins['chemin']);
    $res = json_decode((string) $ins['resultat'], TRUE) ?: [];
    $textes = [];
    foreach ($mapping['sections'] as $sid => $sec) {
      foreach ($sec['champs'] as $i => $ch) {
        $v = trim((string) ($valeurs["$sid|$i"] ?? ''));
        $zone = $res['_zones'][$ch['zone'] ?? $ch['ocr']] ?? NULL;
        if (empty($ch['tamponner']) || $v === '' || !$zone || !Correspondance::estVide($res[$ch['ocr']] ?? '', $ch)) {
          continue;                       // rien à écrire, ou déjà rempli sur le formulaire
        }
        $rec = $res['recalage'][(string) $zone['page']] ?? NULL;
        if (!$rec || empty($rec['matrice'])) {
          $sansRecalage = TRUE;           // lu avant la mise à jour : position inconnue
          continue;
        }
        if (($ch['type'] ?? '') === 'date') {
          $v = Correspondance::normaliserDate($v)[0];
        }
        $textes[] = ['page_scan' => $rec['page_scan'], 'matrice' => $rec['matrice'],
          'dpi' => $rec['dpi'] ?? 200, 'boite' => $zone['boites'][0], 'texte' => $v];
      }
    }
    if (!empty($sansRecalage)) {
      \CRM_Core_Session::setStatus('Ce formulaire a été lu avant la mise à jour du service OCR : la date et le numéro '
        . 'n\'ont pas pu être écrits sur le PDF. Pour les prochains, c\'est automatique.', 'Inscription sur le PDF', 'alert', ['expires' => 0]);
    }
    $compression = (string) (\Civi::settings()->get('don_corps_ocr_compression') ?: 'aucune');
    if (!$textes && $compression === 'aucune') {
      return $pdf;
    }
    try {
      // le service OCR allège le PDF (200 dpi, gris ou noir et blanc) puis y écrit les valeurs
      return (new Client())->tamponner($pdf, $textes, $compression, 200);
    }
    catch (\Throwable $e) {
      // message affiché sur la liste, et gardé dans le journal de CiviCRM
      \Civi::log()->warning('OCR inscription ' . $ins['id'] . ' : PDF joint tel quel (ni allégé, ni complété) : ' . $e->getMessage());
      \CRM_Core_Session::setStatus('Le PDF a été joint tel quel, sans être allégé ni complété : ' . $e->getMessage(),
        'Inscription sur le PDF', 'alert', ['expires' => 0]);
      return $pdf;
    }
  }

  /** Fichier PDF joint lors du dernier importer() (id de civicrm_file), pour l'afficher ensuite. */
  public static ?int $fichierPdf = NULL;

  private static function activite(int $donneur, array $ins, array $mapping, array $valeurs = []): void {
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
      $piece = civicrm_api3('Attachment', 'create', [
        'entity_table' => 'civicrm_activity',
        'entity_id' => $aid,
        'name' => $ins['nom_fichier'] ?: 'formulaire.pdf',
        'mime_type' => 'application/pdf',
        'content' => self::pdfFinal($ins, $mapping, $valeurs),
      ]);
      self::$fichierPdf = (int) $piece['id'] ?: NULL;
    }
  }

}
