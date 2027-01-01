/**
 * N° de pièce ou de corps : propose le numéro suivant dans le champ vide, dès que le formulaire
 * s'affiche (fiche contact, fenêtre Ajax, profil ou Form Builder). Le numéro reste modifiable.
 */
(function ($, CRM) {
  'use strict';
  var V = CRM.vars && CRM.vars.donCorpsNumeroCorps;
  if (!V) { return; }
  var selecteur = [
    // fiche contact : custom_12_-1 (nouvelle ligne) ou custom_12_7 (ligne existante)
    'input[type="text"][name^="' + V.cle + '_"]',
    // profils
    'form.CRM_Profile_Form_Edit input[type="text"][name="' + V.cle + '"]',
    // Form Builder, formulaires de saisie seulement (un formulaire de recherche n'a pas de nom de modèle)
    'af-form [af-fieldset]:not([af-fieldset=""]) af-field[name="' + V.nom + '"] input[type="text"]',
    'af-form [af-fieldset]:not([af-fieldset=""]) af-field[name="' + V.champ + '"] input[type="text"]'
  ].join(',');
  var occupe = false;

  function suivant() {
    if (occupe) { return; }
    var $tous = $(selecteur);
    var $in = $tous.filter(function () { return !$(this).data('numeroPropose') && !this.disabled; }).first();
    if (!$in.length) { return; }
    $in.data('numeroPropose', true);
    if ($.trim($in.val())) { suivant(); return; }
    occupe = true;
    var pris = $tous.map(function () { return $.trim(this.value) || null; }).get();
    $.getJSON(V.url + (V.url.indexOf('?') >= 0 ? '&' : '?') + $.param({champ: V.nom, pris: pris})).done(function (r) {
      if (r.erreur && window.console) { console.warn('don_corps :', r.erreur); }
      if (r.numero && !$.trim($in.val())) {
        $in.val(r.numero).trigger('input').trigger('change');
        $('<div class="description">').text(V.note).insertAfter($in);
      }
    }).fail(function (x) {
      if (window.console) { console.warn('don_corps : échec de', V.url, x.status); }
    }).always(function () { occupe = false; suivant(); });
  }

  var attente;
  function planifier() {
    clearTimeout(attente);
    // laisse à Form Builder le temps de charger une fiche existante
    attente = setTimeout(suivant, 300);
  }
  $(function () {
    planifier();
    new MutationObserver(planifier).observe(document.body, {childList: true, subtree: true});
  });
})(CRM.$, CRM);
