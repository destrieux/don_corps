<?php
namespace Civi\DonCorps\Ocr;

/**
 * Client du service OCR (serveur Ubuntu). C'est toujours CiviCRM qui appelle :
 * envoi des PDF, consultation de l'état, récupération des pages, suppression.
 */
class Client {

  private \GuzzleHttp\Client $http;

  public function __construct(?string $url = NULL, ?string $jeton = NULL) {
    $url = rtrim($url ?? (string) \Civi::settings()->get('don_corps_ocr_url'), '/');
    $jeton = $jeton ?? (string) \Civi::settings()->get('don_corps_ocr_jeton');
    if (!$url || !$jeton) {
      throw new \CRM_Core_Exception('Service OCR non configuré (adresse et jeton).');
    }
    $this->http = new \GuzzleHttp\Client([
      'base_uri' => $url . '/',
      'timeout' => 120,
      'connect_timeout' => 10,
      'headers' => ['Authorization' => 'Bearer ' . $jeton],
      'http_errors' => FALSE,
    ]);
  }

  /** Vérifie que le service répond. */
  public function sante(): array {
    return $this->json($this->http->get('sante'));
  }

  /** Envoie un PDF ; renvoie l'identifiant du travail. */
  public function envoyer(string $chemin, string $reference = ''): string {
    $r = $this->json($this->http->post('travaux', [
      'body' => fopen($chemin, 'rb'),
      'headers' => [
        'Content-Type' => 'application/pdf',
        'X-Reference' => $reference,
        // format attendu du numéro de carte (réglage), appliqué par le service OCR
        'X-Masque-Carte' => (string) \Civi::settings()->get('don_corps_ocr_masque_carte'),
      ],
    ]), [201]);
    return $r['id'];
  }

  /** État d'un travail (avec le résultat quand il est terminé). */
  public function etat(string $id): array {
    return $this->json($this->http->get('travaux/' . rawurlencode($id)));
  }

  /** Page recalée n°$page (JPEG) d'un travail terminé. */
  public function page(string $id, int $page): string {
    $r = $this->http->get('travaux/' . rawurlencode($id) . '/pages/' . $page);
    if ($r->getStatusCode() !== 200) {
      throw new \CRM_Core_Exception("Page $page indisponible (HTTP {$r->getStatusCode()})");
    }
    return (string) $r->getBody();
  }

  /**
   * Fait écrire des textes sur le PDF par le service OCR, aux emplacements des zones.
   * @param array $textes [["page_scan", "matrice", "dpi", "boite", "texte"], ...]
   * @return string le PDF modifié
   */
  public function tamponner(string $pdf, array $textes, string $compression = 'aucune', int $dpi = 200): string {
    $r = $this->http->post('tampon', ['json' => [
      'pdf' => base64_encode($pdf), 'textes' => $textes, 'compression' => $compression, 'dpi' => $dpi,
    ]]);
    if ($r->getStatusCode() !== 200) {
      $d = json_decode((string) $r->getBody(), TRUE);
      throw new \CRM_Core_Exception('Service OCR : ' . ($d['erreur'] ?? 'HTTP ' . $r->getStatusCode()));
    }
    return (string) $r->getBody();
  }

  /** Efface le travail sur le serveur OCR (PDF, résultat, images). */
  public function supprimer(string $id): void {
    $this->http->delete('travaux/' . rawurlencode($id));
  }

  private function json($reponse, array $codes = [200]): array {
    $corps = (string) $reponse->getBody();
    $donnees = json_decode($corps, TRUE);
    if (!in_array($reponse->getStatusCode(), $codes, TRUE) || !is_array($donnees)) {
      $msg = is_array($donnees) && isset($donnees['erreur']) ? $donnees['erreur'] : substr($corps, 0, 200);
      throw new \CRM_Core_Exception("Service OCR : HTTP {$reponse->getStatusCode()} $msg");
    }
    return $donnees;
  }

}
