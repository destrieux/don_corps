<?php
namespace Civi\DonCorps\Ocr;

use Civi\Api4\InscriptionOcr;

/**
 * Tâche planifiée : envoie les PDF déposés au service OCR et récupère les résultats.
 * Appelée à chaque passage du cron (Job.don_corps_ocr).
 */
class Traitement {

  /** Nombre maximal d'envois par passage (le serveur traite une page à la fois). */
  const ENVOIS_PAR_PASSAGE = 20;

  /**
   * Envoie les PDF en attente et récupère les lectures terminées.
   * @param array|null $ids limiter l'envoi à ces inscriptions (dépôt depuis la page)
   */
  public static function executer(?array $ids = NULL): array {
    $bilan = ['envoyes' => 0, 'recuperes' => 0, 'erreurs' => 0, 'en_cours' => 0];
    $client = new Client();
    $client->sante();   // lève une exception claire si le serveur est injoignable

    // 1. Envoi des PDF déposés
    $q = InscriptionOcr::get(FALSE)
      ->addWhere('statut', '=', 'a_envoyer')
      ->addOrderBy('id')
      ->setLimit(self::ENVOIS_PAR_PASSAGE);
    if ($ids) {
      $q->addWhere('id', 'IN', $ids);
    }
    $aEnvoyer = $q->execute();
    foreach ($aEnvoyer as $ins) {
      try {
        $tid = $client->envoyer($ins['chemin'], (string) $ins['id']);
        self::maj($ins['id'], ['statut' => 'envoye', 'travail_id' => $tid, 'erreur' => NULL]);
        $bilan['envoyes']++;
      }
      catch (\Throwable $e) {
        self::maj($ins['id'], ['erreur' => $e->getMessage()]);
        $bilan['erreurs']++;
      }
    }

    // 2. Récupération des travaux terminés
    $envoyes = InscriptionOcr::get(FALSE)
      ->addWhere('statut', '=', 'envoye')
      ->addOrderBy('id')
      ->execute();
    foreach ($envoyes as $ins) {
      try {
        $etat = $client->etat($ins['travail_id']);
      }
      catch (\Throwable $e) {
        if (str_contains($e->getMessage(), 'HTTP 404')) {
          // travail perdu sur le serveur (purgé, réinstallé) : on le renvoie
          self::maj($ins['id'], ['statut' => 'a_envoyer', 'travail_id' => NULL,
            'erreur' => 'Travail introuvable sur le serveur OCR : renvoyé']);
        }
        $bilan['erreurs']++;
        continue;
      }
      if ($etat['etat'] === 'termine') {
        $res = $etat['resultat'];
        $dir = \CRM_DonCorps_BAO_InscriptionOcr::repertoire($ins['id']);
        foreach ($etat['pages'] ?? [] as $p) {
          file_put_contents("$dir/page-" . (int) $p . '.jpg', $client->page($ins['travail_id'], (int) $p));
        }
        self::maj($ins['id'], [
          'statut' => 'a_valider',
          'resultat' => json_encode($res, JSON_UNESCAPED_UNICODE),
          'modele' => $res['formulaire']['modele'] ?? NULL,
          'nb_incertains' => count($res['incertains'] ?? []),
          'erreur' => NULL,
        ]);
        $client->supprimer($ins['travail_id']);
        $bilan['recuperes']++;
      }
      elseif ($etat['etat'] === 'erreur') {
        self::maj($ins['id'], ['statut' => 'erreur', 'erreur' => $etat['erreur'] ?? 'erreur inconnue']);
        $client->supprimer($ins['travail_id']);
        $bilan['erreurs']++;
      }
      else {
        $bilan['en_cours']++;
      }
    }
    return $bilan;
  }

  private static function maj(int $id, array $valeurs): void {
    InscriptionOcr::update(FALSE)->addWhere('id', '=', $id)->setValues($valeurs)->execute();
  }

}
