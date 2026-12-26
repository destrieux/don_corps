/**
 * Écran de validation d'un formulaire lu par OCR.
 * Données : CRM.vars.donCorpsOcr (sections, pages, repere, doublons, saisies, formulaire).
 */
(function ($, CRM) {
  'use strict';

  $(function () {
    var D = CRM.vars.donCorpsOcr;
    if (!D) { return; }
    var $champs = $('#ocr-champs');
    var $img = $('#ocr-image');
    var $cadre = $('#ocr-cadre');
    var $surl = $('#ocr-surlignage');
    var pageCourante = null;
    var saisies = D.saisies || {};

    function esc(t) { return $('<div>').text(t == null ? '' : String(t)).html(); }

    // ---- bandeau d'information --------------------------------------------------
    var nbIncertains = 0;
    D.sections.forEach(function (s) { s.champs.forEach(function (c) { if (c.incertain && s.presente) { nbIncertains++; } }); });
    var bandeau = '<div class="ocr-bandeau">';
    if (D.formulaire) {
      bandeau += 'Formulaire reconnu : <strong>' + esc(D.formulaire.modele) + '</strong>';
      if (!D.formulaire.fiable) {
        bandeau += ' <span class="ocr-alerte">reconnaissance incertaine : vérifiez toutes les valeurs</span>';
      }
      bandeau += '<br>';
    }
    bandeau += nbIncertains
      ? '<span class="ocr-alerte">' + nbIncertains + ' champ(s) à vérifier</span> (en orange). '
      : 'Aucun champ signalé. ';
    bandeau += 'Cliquez dans un champ pour voir la zone correspondante du scan.</div>';
    $champs.append(bandeau);

    // ---- sections et champs ---------------------------------------------------
    D.sections.forEach(function (s) {
      var $fs = $('<fieldset class="ocr-section">').attr('data-section', s.id);
      var titre = esc(s.libelle) + (s.relation ? ' <small>(relation « ' + esc(s.relation) + ' »)</small>' : '');
      $fs.append('<legend>' + titre + '</legend>');
      if (!s.presente) {
        $fs.addClass('ocr-vide').append('<p class="description">Non rempli sur le formulaire : ignoré, sauf si vous saisissez un nom.</p>');
      }
      // contacts déjà présents
      var doublons = D.doublons[s.id] || [];
      var choixPersonne = (saisies.personnes || {})[s.id] || 'nouveau';
      var $p = $('<div class="ocr-doublons">');
      $p.append('<label><input type="radio" name="personne_' + s.id + '" value="nouveau"' +
        (choixPersonne === 'nouveau' ? ' checked' : '') + '> Créer un nouveau contact</label>');
      if (doublons.length) {
        $p.prepend('<div class="ocr-alerte">Contact(s) déjà présent(s) qui lui ressemblent :</div>');
        doublons.forEach(function (c) {
          var info = [c.birth_date ? 'né(e) le ' + c.birth_date : '', c['address_primary.city'] || '',
            (c.contact_sub_type || []).join(', ')].filter(Boolean).join(' – ');
          $p.append('<label><input type="radio" name="personne_' + s.id + '" value="' + c.id + '"' +
            (String(choixPersonne) === String(c.id) ? ' checked' : '') + '> Mettre à jour <a href="' +
            c.url + '" target="_blank">' + esc(c.display_name) + ' (#' + c.id + ')</a>' +
            (info ? ' <small>' + esc(info) + '</small>' : '') + '</label>');
        });
      }
      $fs.append($p);

      s.champs.forEach(function (c) {
        var valeur = (saisies.valeurs && c.cle in saisies.valeurs) ? saisies.valeurs[c.cle] : c.valeur;
        var $l = $('<div class="ocr-champ">').toggleClass('ocr-incertain', c.incertain && s.presente);
        var id = 'ocr-' + c.cle.replace(/\W/g, '_');
        $l.append('<label for="' + id + '">' + esc(c.libelle) +
          (c.non_enregistre ? ' <span class="ocr-non-enreg" title="Cible à compléter dans mapping_ocr.json">non enregistré</span>' : '') +
          '</label>');
        var $in;
        if (c.options) {
          $in = $('<select>').append('<option value="">—</option>');
          c.options.forEach(function (o) { $in.append($('<option>').val(o.valeur).text(o.libelle)); });
        } else if (c.cible === 'adresse.street_address') {
          $in = $('<textarea rows="2">');
        } else {
          $in = $('<input type="text">');
          if (c.type === 'date') { $in.attr('placeholder', 'JJ/MM/AAAA'); }
        }
        $in.attr({id: id, 'data-cle': c.cle}).addClass('crm-form-text ocr-valeur').val(valeur);
        $in.on('focus', function () { montrer(c.zone); });
        $l.append($in);
        if (c.notes && c.notes.length) {
          $l.append('<ul class="ocr-notes">' + c.notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul>');
        }
        $fs.append($l);
      });
      $champs.append($fs);
    });

    // ---- pages du scan ----------------------------------------------------------
    var $onglets = $('#ocr-onglets');
    Object.keys(D.pages).forEach(function (n) {
      $('<button type="button" class="crm-button ocr-onglet">').text('Page ' + n).attr('data-page', n)
        .on('click', function () { afficherPage(n); $surl.empty(); }).appendTo($onglets);
    });

    function afficherPage(n, ensuite) {
      n = String(n);
      $onglets.find('.ocr-onglet').removeClass('actif').filter('[data-page="' + n + '"]').addClass('actif');
      if (pageCourante === n) { if (ensuite) { ensuite(); } return; }
      pageCourante = n;
      $img.off('load').on('load', function () { if (ensuite) { ensuite(); } }).attr('src', D.pages[n]);
    }

    function montrer(zone) {
      if (!zone || !D.pages[zone.page]) { $surl.empty(); return; }
      afficherPage(zone.page, function () {
        $surl.empty();
        var L = D.repere.largeur, H = D.repere.hauteur, haut = null;
        zone.boites.forEach(function (b) {
          $('<div class="ocr-boite">').css({
            left: (b[0] / L * 100) + '%', top: (b[1] / H * 100) + '%',
            width: ((b[2] - b[0]) / L * 100) + '%', height: ((b[3] - b[1]) / H * 100) + '%'
          }).appendTo($surl);
          haut = haut === null ? b[1] : Math.min(haut, b[1]);
        });
        // fait défiler le scan pour amener la zone au tiers supérieur
        var y = haut / H * $img.height();
        $cadre.stop().animate({scrollTop: Math.max(0, y - $cadre.height() / 3)}, 200);
      });
    }

    var premiere = Object.keys(D.pages)[1] || Object.keys(D.pages)[0];
    if (premiere) { afficherPage(premiere); }

    // ---- envoi ------------------------------------------------------------------
    $('#ocr-form').on('submit', function () {
      if ($('#ocr-action').val() !== 'valider') { return true; }
      var donnees = {valeurs: {}, personnes: {}};
      $('.ocr-valeur').each(function () { donnees.valeurs[$(this).data('cle')] = $(this).val(); });
      D.sections.forEach(function (s) {
        donnees.personnes[s.id] = $('input[name="personne_' + s.id + '"]:checked').val() || 'nouveau';
      });
      $('#ocr-donnees').val(JSON.stringify(donnees));
      $('#ocr-valider').prop('disabled', true);
      return true;
    });
    $('#ocr-rejeter').on('click', function () {
      CRM.confirm({message: 'Rejeter ce formulaire ? Le PDF et les valeurs lues seront supprimés.'})
        .on('crmConfirm:yes', function () { $('#ocr-action').val('rejeter'); $('#ocr-form').trigger('submit'); });
    });
    $('#ocr-relancer').on('click', function () {
      CRM.confirm({message: 'Relancer la lecture OCR ? Les corrections non enregistrées seront perdues.'})
        .on('crmConfirm:yes', function () { $('#ocr-action').val('relancer'); $('#ocr-form').trigger('submit'); });
    });
  });
})(CRM.$, CRM);
