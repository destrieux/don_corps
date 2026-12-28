/**
 * Fiche du contact et profils : au clic dans un champ « numéro » vide (n° d'annulation, n° de décès…),
 * propose le numéro suivant de l'année en cours. Fonctionne aussi pour les formulaires
 * chargés après coup (modification en ligne), grâce à la délégation d'événement.
 */
(function ($, CRM) {
  'use strict';
  var V = CRM.vars && CRM.vars.donCorpsNumeros;
  if (!V || !V.champs) { return; }
  if (window.console) { console.info('don_corps : numéros automatiques pour', V.champs); }
  // Profils : name="custom_12" ; fiche contact : name="custom_12_7" ou "custom_12_-1".
  var selecteurs = Object.keys(V.champs).map(function (c) {
    return 'input[name="' + c + '"],input[name^="' + c + '_"]';
  }).join(',');
  $(document).on('focusin', selecteurs, function () {
    var $in = $(this);
    if ($.trim($in.val()) || $in.data('numeroDemande')) { return; }
    $in.data('numeroDemande', true);
    var cle = ($in.attr('name').match(/^(custom_\d+)(_|$)/) || [])[1];
    var sep = V.url.indexOf('?') >= 0 ? '&' : '?';
    $.getJSON(V.url + sep + $.param({champ: V.champs[cle]})).fail(function (x) {
      $in.data('numeroDemande', false);
      if (window.console) { console.warn('don_corps : échec de', V.url, x.status, x.responseText); }
    }).done(function (r) {
      if (r.erreur && window.console) { console.warn('don_corps :', r.erreur, V.champs[cle]); }
      if (r.numero && !$.trim($in.val())) {
        $in.val(r.numero).trigger('change');
        $('<div class="description">').text(V.note).insertAfter($in);
      }
    });
  });
})(CRM.$, CRM);
