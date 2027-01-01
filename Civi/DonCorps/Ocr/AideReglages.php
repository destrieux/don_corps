<?php
namespace Civi\DonCorps\Ocr;

use CRM_DonCorps_ExtensionUtil as E;

/**
 * Aide affichée en haut de la page des réglages OCR (civicrm/admin/setting/don_corps_ocr),
 * avec l'état de la connexion au service OCR.
 *
 * Enregistrée automatiquement par le mixin scan-classes (HookInterface).
 */
class AideReglages implements \Civi\Core\HookInterface {

  /** Documentation en ligne. */
  const DOC_INSTALLATION = 'https://destrieux.github.io/ddc-doc/GuideAdmin/OCR/OCR_installationOCR/';
  const DOC_TUNNEL = 'https://destrieux.github.io/ddc-doc/GuideAdmin/OCR/OCR_tunnelSSH/';

  public static function hook_civicrm_buildForm($formName, &$form): void {
    if ($formName !== 'CRM_Admin_Form_Generic'
      || \CRM_Utils_System::currentPath() !== 'civicrm/admin/setting/don_corps_ocr') {
      return;
    }
    // le fichier lu par le tunnel suit le réglage, même s'il a été changé avant cette version
    Activation::ecrireEtatTunnel(Activation::actif());
    if (\Civi::settings()->getExplicit('don_corps_ocr_actif') === NULL) {
      // case jamais enregistrée : la tâche planifiée et le menu suivent la valeur par défaut
      Activation::appliquer(NULL, Activation::actif());
    }
    \CRM_Core_Region::instance('page-body')->add([
      'markup' => self::html(),
      'weight' => -100,
    ]);
    \CRM_Core_Region::instance('page-body')->add([
      'script' => self::scriptNumerotation(\Civi\DonCorps\Numerotation::preparerReglages($form)) . self::scriptGrise(),
      'weight' => 100,
    ]);
  }

  /** Sous « Format / premier numéro » : prochain numéro et, s'il y en a, numéros en double. */
  private static function scriptNumerotation(array $textes): string {
    $json = json_encode($textes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_FORCE_OBJECT);
    return <<<JS
CRM.$(function ($) {
  var textes = $json;
  var \$in = $('[name="doncorps_numerotation_format"]');
  if (textes.alerte) { $('<div class="messages warning no-popup">').text(textes.alerte).insertAfter(\$in); }
  if (textes.prochain) { $('<div class="description don-corps-prochain">').css('font-weight', 'bold').text(textes.prochain).insertAfter(\$in); }
});

JS;
  }

  /**
   * Place les numéros (carte, pièce ou corps) dans une section « Réglages généraux » en haut de la
   * page, puis l'aide et les réglages de l'OCR dessous.
   * Case « Utiliser l'OCR » décochée : les autres réglages de l'OCR sont grisés. Ils restent envoyés
   * à l'enregistrement (pas de « disabled », qui les viderait) et sont conservés.
   */
  private static function scriptGrise(): string {
    return <<<'JS'
CRM.$(function ($) {
  var $case = $('input[name="don_corps_ocr_actif"]');
  if (!$case.length) { return; }
  var $form = $case.closest('form');
  var $masque = $form.find('[name="don_corps_ocr_masque_carte"], [name^="doncorps_numerotation_"]');
  var $ligne = $masque.closest('tr, .crm-section');
  var $bloc = $form.find('.crm-form-block').first();
  if (!$bloc.length) { $bloc = $form; }
  var $general = $('<div class="don-corps-reglages-generaux"><h3 class="crm-header-shaded">Réglages généraux</h3></div>');
  $general.append($ligne.is('tr') ? $('<table class="form-layout-compressed"><tbody></tbody></table>').find('tbody').append($ligne).end() : $ligne);
  $bloc.prepend($general, $('<h3 class="crm-header-shaded">Lecture OCR des inscriptions</h3>'), $('.don-corps-ocr-etat, .don-corps-ocr-aide'));
  var $autres = $form.find('input, select, textarea').not($case).not($masque).not('[type="hidden"], [type="submit"], button')
    .closest('tr, .crm-section').add('.don-corps-ocr-aide');
  function appliquer() {
    var actif = $case.is(':checked');
    $autres.css('opacity', actif ? '' : 0.45);
    $autres.filter('.don-corps-ocr-aide').css('opacity', actif ? '' : 0.75);
    // l'aide reste consultable : ses liens et ses rubriques s'ouvrent toujours
    $autres.not('.don-corps-ocr-aide').css('pointer-events', actif ? '' : 'none');
    $autres.find('input, select, textarea').attr('tabindex', actif ? null : -1);
  }
  $case.on('change', appliquer);
  appliquer();
});
JS;
  }

  /** Version du serveur OCR livré avec l'extension (serveur-ocr/VERSION). */
  public static function versionAttendue(): ?string {
    $f = E::path('serveur-ocr/VERSION');
    return is_file($f) ? (trim((string) file_get_contents($f)) ?: NULL) : NULL;
  }

  /** Commandes d'installation du tunnel, remplies d'après les réglages enregistrés. */
  private static function installationTunnel(): string {
    $debut = '<details><summary><strong>' . E::ts('Installer ou mettre à jour le tunnel SSH') . '</strong></summary><p>';
    if (Tunnel::serveur() === '') {
      return $debut . E::ts('Renseignez le serveur OCR et son port SSH, puis enregistrez : les commandes d\'installation s\'afficheront ici.') . '</p></details>';
    }
    return $debut
      . E::ts('À lancer dans un terminal de la machine CiviCRM, la première fois puis après chaque changement du serveur ou du port. La clé et l\'empreinte du serveur doivent déjà être en place (<a href="%3" target="_blank" rel="noopener">voir la documentation</a>). Valeurs utilisées : %1, port %2.',
        [1 => htmlspecialchars(Tunnel::serveur()), 2 => htmlspecialchars(Tunnel::port()), 3 => self::DOC_TUNNEL])
      . '</p><pre style="white-space:pre-wrap;user-select:all">' . htmlspecialchars(Tunnel::commandes()) . '</pre></details>';
  }

  /** OCR désactivé : dit si le tunnel est bien fermé (adresse locale qui ne répond plus). */
  private static function etatDesactive(string $url): string {
    $hote = parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT) ?: 80;
    $local = in_array($hote, ['127.0.0.1', 'localhost'], TRUE);
    $s = $local ? @fsockopen($hote, $port, $no, $msg, 1) : FALSE;
    if ($s) {
      fclose($s);
      return '<p class="messages warning no-popup"><i class="crm-i fa-exclamation-triangle"></i> '
        . E::ts('OCR désactivé, mais le tunnel SSH répond encore (%1). Rechargez la page dans quelques secondes ; si le message reste, le tunnel n\'utilise pas ocr-tunnel.sh avec le fichier %2 (voir « Installer ou mettre à jour le tunnel SSH » ci-dessous).',
          [1 => htmlspecialchars("$hote:$port"), 2 => htmlspecialchars(Activation::fichierEtatTunnel())]) . '</p>';
    }
    return '<p class="messages status no-popup">' . ($local ? E::ts('OCR désactivé, tunnel SSH fermé.') : E::ts('OCR désactivé.')) . '</p>';
  }

  private static function etatConnexion(): string {
    $url = (string) \Civi::settings()->get('don_corps_ocr_url');
    if (!Activation::actif()) {
      return self::etatDesactive($url);
    }
    if (!$url || !\Civi::settings()->get('don_corps_ocr_jeton')) {
      return '<p class="messages status no-popup">' . E::ts('Renseignez l\'adresse et le jeton du service OCR, puis enregistrez.') . '</p>';
    }
    try {
      $s = (new Client())->sante();
      $html = '<p class="messages success no-popup"><i class="crm-i fa-check"></i> '
        . E::ts('Service OCR joignable (%1), version %2 : %3 formulaire(s) en attente de lecture.',
          [1 => htmlspecialchars($url), 2 => htmlspecialchars((string) ($s['version'] ?? '?')), 3 => (int) ($s['en_attente'] ?? 0)]) . '</p>';
      // le serveur doit être celui livré avec cette version de l'extension (dossier serveur-ocr/)
      $attendue = self::versionAttendue();
      $serveur = (string) ($s['version'] ?? '');
      if ($attendue && $serveur !== $attendue) {
        $html .= '<p class="messages warning no-popup"><i class="crm-i fa-exclamation-triangle"></i> '
          . E::ts('Le serveur OCR est en version %1, l\'extension attend la version %2 : installez sur Ubuntu l\'archive ocr-don-corps-%2 (<a href="%3" target="_blank" rel="noopener">voir la documentation</a>).',
            [3 => self::DOC_INSTALLATION, 1 => htmlspecialchars($serveur ?: E::ts('ancienne, sans numéro')), 2 => htmlspecialchars($attendue)]) . '</p>';
      }
      return $html;
    }
    catch (\Throwable $e) {
      return '<p class="messages error no-popup"><i class="crm-i fa-exclamation-triangle"></i> '
        . E::ts('Service OCR injoignable : %1', [1 => htmlspecialchars($e->getMessage())]) . '</p>';
    }
  }

  private static function html(): string {
    $lien = \CRM_Utils_System::url('civicrm/don-corps/ocr', 'reset=1');
    $etat = self::etatConnexion();
    $tunnel = self::installationTunnel();
    $docInstallation = self::DOC_INSTALLATION;
    $docTunnel = self::DOC_TUNNEL;
    return <<<HTML
<div class="don-corps-ocr-etat">$etat</div>
<div class="crm-block help don-corps-ocr-aide" style="margin-bottom:1em">
  <p><strong>Lecture OCR des formulaires d'inscription.</strong> Les formulaires scannés déposés dans
  <a href="$lien">ContactsDDC &gt; Inscriptions scannées OCR</a> sont envoyés par un tunnel SSH au serveur OCR
  (Ubuntu/Ollama), lus, puis proposés à la validation avant la création des contacts.</p>
  <p>Documentation : <a href="$docInstallation" target="_blank" rel="noopener">installation du serveur OCR</a>,
  <a href="$docTunnel" target="_blank" rel="noopener">tunnel SSH</a>.</p>
  <details>
    <summary><strong>Première mise en service</strong></summary>
    <ol style="margin-top:.5em">
      <li>Installez le serveur OCR, puis la clé et l'empreinte du tunnel (voir la documentation).</li>
      <li>Sur cette page, cochez « Utiliser l'OCR », remplissez le serveur OCR, son port SSH, l'adresse du service et le jeton,
      puis enregistrez.</li>
      <li>Rouvrez cette page, dépliez « Installer ou mettre à jour le tunnel SSH » et lancez les commandes affichées.</li>
      <li>Rechargez la page : elle doit indiquer « Service OCR joignable ».</li>
    </ol>
  </details>
  $tunnel
  <details>
    <summary><strong>Aide sur chaque réglage</strong></summary>
    <dl style="margin-top:.5em">
      <dt>Format des numéros de carte</dt>
      <dd><code>A</code> = un chiffre de l'année, <code>N</code> = un chiffre du numéro, les autres caractères sont fixes.
      Ex. <code>37#AAAA-NNNNN</code> donne <code>37#2026-00012</code>. Ce format sert aux numéros proposés au clic
      (n° de don, d'annulation, de décès), ainsi qu'à la lecture OCR et au contrôle à la validation.</dd>
      <dt>Numérotation automatique (N° de pièce ou de corps)</dt>
      <dd>Sur Oui, le numéro suivant est proposé dans le formulaire et reste modifiable ; s'il manque (import, API), il est
      attribué à l'enregistrement. Sur Oui comme sur Non, un numéro déjà utilisé est refusé.</dd>
      <dt>Format / premier numéro</dt>
      <dd>Un numéro complet, ex. <code>0000001</code> ou <code>T-2026-001</code> : le dernier groupe de chiffres augmente de 1,
      le reste est conservé. Le compteur ne redescend jamais : le numéro d'une fiche supprimée n'est pas réattribué.
      Un nouveau préfixe commence une nouvelle série.</dd>
      <dt>Utiliser l'OCR</dt>
      <dd>Case décochée par défaut. Quand elle est décochée et enregistrée, l'entrée « Inscriptions scannées OCR » du menu
      ContactsDDC, les pages de dépôt et de validation et la tâche planifiée « Lecture OCR des inscriptions » sont
      désactivées, et le tunnel SSH se ferme en quelques secondes. Tout est réactivé quand la case est recochée.
      Les autres réglages sont conservés, et les numéros proposés au clic restent actifs.</dd>
      <dt>Serveur OCR (tunnel SSH) et port SSH</dt>
      <dd>Machine Ubuntu/Ollama où aboutit le tunnel. Après un changement, enregistrez, puis relancez les commandes
      « Installer ou mettre à jour le tunnel SSH ». Ces valeurs restent dans la base de ce site : elles ne sont pas
      dans les fichiers de l'extension.</dd>
      <dt>Adresse du service OCR</dt>
      <dd>Entrée locale du tunnel sur la machine CiviCRM, et non l'adresse du serveur Ubuntu/Ollama :
      <code>http://127.0.0.1:8765</code>.</dd>
      <dt>Jeton du service OCR</dt>
      <dd>Mot de passe partagé : la valeur de <code>OCR_JETON</code> dans <code>/etc/ocr-don-corps/ocr.env</code> sur le
      serveur Ubuntu/Ollama, sans espace ni retour à la ligne.</dd>
      <dt>PDF enregistré</dt>
      <dd>Allègement du PDF joint au donneur après validation : <em>tel que scanné</em>, <em>200 dpi en niveaux de gris</em>,
      ou <em>200 dpi en noir et blanc</em> (environ 10 fois plus léger, conseillé pour les formulaires remplis au stylo).
      Les valeurs ajoutées (date, n° de carte, structure d'accueil) y sont écrites en bleu.</dd>
      <dt>Fichier de correspondance</dt>
      <dd>Laissez vide pour utiliser <code>mapping_ocr.json</code> de l'extension. Ce fichier relie chaque champ lu à un
      champ CiviCRM (nom APIv4), et définit les règles de doublons, les relations, les valeurs proposées et le type
      d'activité où joindre le PDF. Les cibles <code>A_COMPLETER</code> sont affichées mais pas enregistrées.</dd>
    </dl>
    <p><strong>Tâche planifiée</strong> « Lecture OCR des inscriptions » : envoie et récupère à chaque passage du cron
    (en secours ; la page des inscriptions envoie déjà dès le dépôt). <strong>Organisme par défaut</strong> : son nom et le
    complément d'adresse 2 de son adresse principale sont proposés pour la structure d'accueil et son responsable.</p>
  </details>
</div>
HTML;
  }

}
