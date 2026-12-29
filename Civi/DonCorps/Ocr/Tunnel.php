<?php
namespace Civi\DonCorps\Ocr;

use CRM_DonCorps_ExtensionUtil as E;

/**
 * Tunnel SSH vers le serveur OCR : fabrique le fichier du service à partir des réglages
 * (adresse et port SSH) et des modèles de serveur-ocr/tunnel/. Les fichiers de l'extension ne
 * contiennent donc aucune valeur propre au site, et rien n'y est écrit.
 *
 *   cv ev 'echo \Civi\DonCorps\Ocr\Tunnel::service();'   serveur Linux (systemd)
 *   cv ev 'echo \Civi\DonCorps\Ocr\Tunnel::agentMac();'  Mac (launchd)
 */
class Tunnel {

  /** Contrôle du réglage « Adresse du serveur OCR » (vide accepté). */
  public static function validerServeur($valeur, $meta = NULL): bool {
    $v = (string) $valeur;
    return $v === '' || (bool) preg_match('/\A[A-Za-z0-9]([A-Za-z0-9.-]{0,252}[A-Za-z0-9])?\z/', $v);
  }

  /** Contrôle du réglage « Port SSH du serveur OCR » (vide accepté : 22). */
  public static function validerPort($valeur, $meta = NULL): bool {
    $v = (string) $valeur;
    return $v === '' || (preg_match('/\A[0-9]{1,5}\z/', $v) && (int) $v >= 1 && (int) $v <= 65535);
  }

  public static function serveur(): string {
    return (string) \Civi::settings()->get('don_corps_ocr_ssh_serveur');
  }

  public static function port(): string {
    return (string) \Civi::settings()->get('don_corps_ocr_ssh_port') ?: '22';
  }

  /** Contenu de /etc/systemd/system/ocr-tunnel.service. */
  public static function service(): string {
    // dans un fichier systemd, % et \ sont des caractères spéciaux
    $etat = strtr(Activation::fichierEtatTunnel(), ['\\' => '\\\\', '"' => '\\"', '%' => '%%', '$' => '$$']);
    return self::remplir('ocr-tunnel.service', ['FICHIER_ETAT' => $etat]);
  }

  /** Contenu de ~/Library/LaunchAgents/fr.don-corps.ocr-tunnel.plist, pour le compte qui lance cv. */
  public static function agentMac(): string {
    $maison = rtrim((string) getenv('HOME'), '/');
    if ($maison === '') {
      throw new \CRM_Core_Exception('Dossier personnel inconnu (variable HOME).');
    }
    return self::remplir('fr.don-corps.ocr-tunnel.plist', [
      'FICHIER_ETAT' => htmlspecialchars(Activation::fichierEtatTunnel(), ENT_XML1),
      'DOSSIER_PERSONNEL' => htmlspecialchars($maison, ENT_XML1),
    ]);
  }

  private static function remplir(string $modele, array $valeurs): string {
    if (self::serveur() === '' || !self::validerServeur(self::serveur()) || !self::validerPort(self::port())) {
      throw new \CRM_Core_Exception('Renseignez l\'adresse et le port SSH du serveur OCR dans la page « Réglages extension don du corps ».');
    }
    // le fichier d'état n'est pas écrit ici : créé par root avec cv, il ne serait plus modifiable par le serveur web
    $contenu = file_get_contents(E::path("serveur-ocr/tunnel/$modele"));
    if ($contenu === FALSE) {
      throw new \CRM_Core_Exception("Modèle serveur-ocr/tunnel/$modele introuvable.");
    }
    return strtr($contenu, $valeurs + ['SERVEUR_OCR' => self::serveur(), 'PORT_SSH' => self::port()]);
  }

  /** Commandes à lancer sur cette machine pour installer ou mettre à jour le tunnel. */
  public static function commandes(): string {
    $lignes = ['cd ' . escapeshellarg(rtrim(E::path(''), '/'))];
    if (PHP_OS_FAMILY === 'Darwin') {
      return implode("\n", array_merge($lignes, [
        'mkdir -p ~/bin && install -m 755 serveur-ocr/tunnel/ocr-tunnel.sh ~/bin/',
        'A=~/Library/LaunchAgents/fr.don-corps.ocr-tunnel.plist',
        'F=$(mktemp) && cv ev \'echo \Civi\DonCorps\Ocr\Tunnel::agentMac();\' > "$F" && install -m 644 "$F" "$A"',
        'launchctl bootout gui/$(id -u)/fr.don-corps.ocr-tunnel 2>/dev/null ; sleep 2',
        'launchctl bootstrap gui/$(id -u) "$A"',
      ]));
    }
    return implode("\n", array_merge($lignes, [
      'sudo install -m 755 serveur-ocr/tunnel/ocr-tunnel.sh /usr/local/sbin/',
      'F=$(mktemp) && cv ev \'echo \Civi\DonCorps\Ocr\Tunnel::service();\' > "$F" && sudo install -m 644 "$F" /etc/systemd/system/ocr-tunnel.service',
      'sudo systemctl daemon-reload && sudo systemctl enable ocr-tunnel && sudo systemctl restart ocr-tunnel',
    ]));
  }

}
