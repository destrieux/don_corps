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

  public static function hook_civicrm_buildForm($formName, &$form): void {
    if ($formName !== 'CRM_Admin_Form_Generic'
      || \CRM_Utils_System::currentPath() !== 'civicrm/admin/setting/don_corps_ocr') {
      return;
    }
    \CRM_Core_Region::instance('page-body')->add([
      'markup' => self::html(),
      'weight' => -100,
    ]);
    \CRM_Core_Region::instance('page-body')->add([
      'script' => self::scriptGrise(),
      'weight' => 100,
    ]);
  }

  /**
   * Case « Utiliser l'OCR » décochée : les autres réglages sont grisés. Ils restent envoyés
   * à l'enregistrement (pas de « disabled », qui les viderait) et sont conservés.
   */
  private static function scriptGrise(): string {
    return <<<'JS'
CRM.$(function ($) {
  var $case = $('input[name="don_corps_ocr_actif"]');
  if (!$case.length) { return; }
  var $form = $case.closest('form');
  var $autres = $form.find('input, select, textarea').not($case).not('[type="hidden"], [type="submit"], button')
    .closest('tr, .crm-section').add('.don-corps-ocr-aide');
  function appliquer() {
    var actif = $case.is(':checked');
    $autres.css({opacity: actif ? '' : 0.45, pointerEvents: actif ? '' : 'none'});
    $autres.find('input, select, textarea').attr('tabindex', actif ? null : -1);
  }
  $case.on('change', appliquer);
  appliquer();
});
JS;
  }

  private static function etatConnexion(): string {
    $url = (string) \Civi::settings()->get('don_corps_ocr_url');
    if (!$url || !\Civi::settings()->get('don_corps_ocr_jeton')) {
      return '<p class="messages status no-popup">' . E::ts('Renseignez l\'adresse et le jeton du service OCR, puis enregistrez.') . '</p>';
    }
    try {
      $s = (new Client())->sante();
      return '<p class="messages success no-popup"><i class="crm-i fa-check"></i> '
        . E::ts('Service OCR joignable (%1) : %2 formulaire(s) en attente de lecture.',
          [1 => htmlspecialchars($url), 2 => (int) ($s['en_attente'] ?? 0)]) . '</p>';
    }
    catch (\Throwable $e) {
      return '<p class="messages error no-popup"><i class="crm-i fa-exclamation-triangle"></i> '
        . E::ts('Service OCR injoignable : %1', [1 => htmlspecialchars($e->getMessage())]) . '</p>';
    }
  }

  private static function html(): string {
    $lien = \CRM_Utils_System::url('civicrm/don-corps/ocr', 'reset=1');
    $etat = self::etatConnexion();
    return <<<HTML
<div class="crm-block help don-corps-ocr-aide" style="margin-bottom:1em">
  $etat
  <p><strong>Lecture OCR des formulaires d'inscription.</strong> Les formulaires scannés déposés dans
  <a href="$lien">Contacts &gt; Inscriptions scannées (OCR)</a> sont envoyés au service OCR (serveur Ubuntu
  avec Ollama), lus, puis proposés à la validation avant la création des contacts.</p>
  <details>
    <summary><strong>Aide sur chaque réglage</strong></summary>
    <dl style="margin-top:.5em">
      <dt>Utiliser l'OCR</dt>
      <dd>Décochée, puis enregistrée : la page des inscriptions scannées et l'entrée « Inscriptions scannées OCR » du menu ContactsDDC sont désactivées,
      ainsi que la tâche planifiée « Lecture OCR des inscriptions ». Les autres réglages sont conservés.
      Les numéros proposés au clic (n° de don, d'annulation, de décès) restent actifs.</dd>
      <dt>Adresse du service OCR</dt>
      <dd>Adresse locale du tunnel SSH vers le serveur Ubuntu : <code>http://127.0.0.1:8765</code>.</dd>
      <dt>Jeton du service OCR</dt>
      <dd>Mot de passe partagé : la valeur de <code>OCR_JETON</code> dans le fichier <code>ocr.env</code> du serveur Ubuntu,
      sans espace ni retour à la ligne.</dd>
      <dt>Format des numéros de carte</dt>
      <dd><code>A</code> = un chiffre de l'année, <code>N</code> = un chiffre du numéro, les autres caractères sont fixes.
      Ex. <code>37#AAAA-NNNNN</code> donne <code>37#2026-00012</code>. Ce format sert à la lecture, au contrôle à la
      validation et au numéro proposé quand il manque (numéro suivant de l'année en cours).</dd>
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
