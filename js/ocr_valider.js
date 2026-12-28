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
      // valeurs lues toutes vides : « ne pas créer de contact » proposé par défaut
      var vide = !s.presente || s.champs.every(function (c) { return !c.valeur; });
      var ignorable = s.id !== 'donneur';      // le donneur est indispensable (sinon : Rejeter)
      if (vide) {
        $fs.addClass('ocr-vide').append('<p class="description">Non rempli sur le formulaire.</p>');
      }
      // contacts déjà présents
      var doublons = D.doublons[s.id] || [];
      var choixPersonne = (saisies.personnes || {})[s.id] || (vide && ignorable ? 'ignorer' : 'nouveau');
      var $p = $('<div class="ocr-doublons">');
      $p.append('<label><input type="radio" name="personne_' + s.id + '" value="nouveau"' +
        (choixPersonne === 'nouveau' ? ' checked' : '') + '> Créer un nouveau contact</label>');
      if (ignorable) {
        $p.append('<label class="ocr-ignorer"><input type="radio" name="personne_' + s.id + '" value="ignorer"' +
          (choixPersonne === 'ignorer' ? ' checked' : '') + '> Ne pas créer de contact</label>');
      }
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
        $in.attr({id: id, 'data-cle': c.cle, 'data-cible': c.cible, 'data-section': s.id})
          .addClass('crm-form-text ocr-valeur').val(valeur);
        $in.on('focus', function () { montrer(c.zone); });
        if (c.type === 'date') {
          $in.on('change', function () { verifierDate($(this)); });
        }
        $l.append($in);
        $l.append('<ul class="ocr-notes ocr-notes-auto"></ul>');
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

    // ---- dates : format JJ/MM/AAAA (même règle que le service OCR) ------------------
    function normaliserDate(v) {
      v = $.trim(v || '');
      var m = v.match(/^(\d{1,2})\s*[\/.\- ]\s*(\d{1,2})\s*[\/.\- ]\s*(\d{4}|\d{2})$/) ||
              v.match(/^(\d{2})(\d{2})(\d{4}|\d{2})$/);
      if (!m) { return {date: v, notes: v ? ['date non reconnue (attendu JJ/MM/AAAA)'] : [], ok: !v}; }
      var j = +m[1], mo = +m[2], a = m[3], notes = [];
      if (a.length === 2) {
        var siecle = (2000 + (+a)) <= new Date().getFullYear() ? 2000 : 1900;
        notes.push('année complétée : ' + a + ' → ' + (siecle + (+a)) + ', à vérifier');
        a = String(siecle + (+a));
      }
      var date = (j < 10 ? '0' : '') + j + '/' + (mo < 10 ? '0' : '') + mo + '/' + a;
      var d = new Date(+a, mo - 1, j);
      var ok = d.getFullYear() === +a && d.getMonth() === mo - 1 && d.getDate() === j;
      if (!ok) { notes.push('date impossible : ' + date); }
      return {date: date, notes: notes, ok: ok};
    }
    function verifierDate($in) {
      var r = normaliserDate($in.val());
      $in.val(r.date);
      var $n = $in.siblings('.ocr-notes-auto').empty();
      r.notes.forEach(function (t) { $n.append($('<li>').text(t)); });
      $in.closest('.ocr-champ').toggleClass('ocr-incertain', r.notes.length > 0);
      return r.ok;
    }

    // ---- adresses corrigées : nouvelle vérification (Base Adresse Nationale) -------
    var etatAdresse = {};          // section -> null (pas modifiée) | résultat de la vérification
    function champSection(sid, cible) {
      return $('.ocr-valeur[data-section="' + sid + '"][data-cible="' + cible + '"]');
    }
    function verifierAdresse(sid) {
      var $rue = champSection(sid, 'adresse.street_address');
      var $cp = champSection(sid, 'adresse.postal_code');
      var $ville = champSection(sid, 'adresse.city');
      var $zone = $ville.closest('.ocr-champ').find('.ocr-verif-adresse');
      if (!$zone.length) {
        $zone = $('<div class="ocr-verif-adresse">').appendTo($ville.closest('.ocr-champ'));
      }
      var rue = ($rue.val() || '').split(/\n/)[0];
      if (!rue && !$cp.val() && !$ville.val()) { $zone.empty(); etatAdresse[sid] = null; return; }
      $zone.html('<i class="crm-i fa-spinner fa-spin"></i> vérification de l\'adresse…');
      etatAdresse[sid] = {enCours: true};
      var sep = D.url_adresse.indexOf('?') >= 0 ? '&' : '?';
      $.getJSON(D.url_adresse + sep + $.param({rue: rue, cp: $cp.val(), ville: $ville.val()}))
        .done(function (r) {
          etatAdresse[sid] = r;
          $zone.empty();
          if (r.erreur && !r.propose) {
            $zone.append($('<div class="ocr-alerte">').text('Vérification impossible : ' + r.erreur));
            return;
          }
          if (r.sur && !r.ecarts.length) {
            $zone.append($('<div class="ocr-ok">').text('✓ Adresse reconnue : ' + r.propose.libelle));
            return;
          }
          $zone.append($('<div class="ocr-alerte">').text(r.sur ? 'Adresse reconnue avec corrections :' : 'Adresse non reconnue avec certitude :'));
          var $ul = $('<ul class="ocr-notes">').appendTo($zone);
          r.ecarts.forEach(function (t) { $ul.append($('<li>').text(t)); });
          if (r.propose && r.propose.libelle) {
            $('<button type="button" class="crm-button">')
              .text('Utiliser : ' + r.propose.libelle)
              .on('click', function () {
                var lignes = ($rue.val() || '').split(/\n/);
                if (r.propose.rue) { lignes[0] = r.propose.rue; $rue.val(lignes.join('\n')); }
                $cp.val(r.propose.code_postal || $cp.val());
                $ville.val((r.propose.ville || $ville.val()).toUpperCase());
                verifierAdresse(sid);
              }).appendTo($zone);
          }
        })
        .fail(function () {
          etatAdresse[sid] = {erreur: 'service injoignable'};
          $zone.html('<div class="ocr-alerte">Vérification de l\'adresse impossible (réseau).</div>');
        });
    }
    var minuteries = {};
    $('.ocr-valeur[data-cible^="adresse."]').on('change', function () {
      var sid = $(this).data('section');
      clearTimeout(minuteries[sid]);
      minuteries[sid] = setTimeout(function () { verifierAdresse(sid); }, 300);
    });

    // ---- doublons trouvés à l'enregistrement (valeurs corrigées) : choix obligatoire ----
    function proposerDoublons(sid, liste) {
      var $p = $('.ocr-section[data-section="' + sid + '"] .ocr-doublons');
      $p.find('input[value="nouveau"]').closest('label').remove();
      $p.find('.ocr-alerte').remove();
      $p.prepend('<div class="ocr-alerte">Contact(s) existant(s) trouvé(s) par la règle de dédoublonnage : choisissez.</div>');
      liste.forEach(function (c) {
        if ($p.find('input[value="' + c.id + '"]').length) { return; }
        var info = [c.birth_date ? 'né(e) le ' + c.birth_date : '', c['address_primary.city'] || '',
          (c.contact_sub_type || []).join(', ')].filter(Boolean).join(' – ');
        $p.append('<label><input type="radio" name="personne_' + sid + '" value="' + c.id + '"> Mettre à jour <a href="' +
          c.url + '" target="_blank">' + esc(c.display_name) + ' (#' + c.id + ')</a>' +
          (info ? ' <small>' + esc(info) + '</small>' : '') + '</label>');
      });
      if (!$p.find('input[value="nouveau_force"]').length) {
        $p.append('<label><input type="radio" name="personne_' + sid + '" value="nouveau_force"> Créer quand même un nouveau contact</label>');
      }
      $p.find('input[type="radio"]').prop('checked', false);
      $p.addClass('ocr-a-choisir');
      $p.closest('.ocr-section')[0].scrollIntoView({behavior: 'smooth'});
    }

    // ---- contact existant : comparaison des valeurs lues avec celles de la base ---------
    var bases = {};              // section -> {cle: valeur de la base}
    function normComp(v, cible) {
      v = String(v || '');
      if (/^telephone\./.test(cible || '')) { return v.replace(/\D/g, ''); }
      return v.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9@]/g, '');
    }
    function texteValeur($in, v) {
      if ($in.is('select')) { var t = $in.find('option').filter(function () { return this.value === v; }).text(); return t || v; }
      return v;
    }
    function chargerBase(sid) {
      var choix = $('input[name="personne_' + sid + '"]:checked').val();
      $('.ocr-section[data-section="' + sid + '"] .ocr-comparaison').remove();
      delete bases[sid];
      if (!/^\d+$/.test(choix || '')) { return; }
      var sep = D.url_contact.indexOf('?') >= 0 ? '&' : '?';
      $.getJSON(D.url_contact + sep + $.param({cid: choix, section: sid})).done(function (b) {
        bases[sid] = b;
        comparer(sid);
      });
    }
    // libellés courts, toujours dans le même ordre : Ajouter, Remplacer, Garder
    var OPTIONS_COORD = [['ajout', 'Ajouter', 'Ajouter la valeur lue en plus de celle de la base'],
                         ['lu', 'Remplacer', 'Remplacer la valeur de la base par la valeur lue'],
                         ['base', 'Garder', 'Garder la valeur de la base, ignorer la valeur lue']];
    var OPTIONS_CHAMP = OPTIONS_COORD.slice(1);
    function bloc(titre, valeurBase, nomChoix, options, defaut) {
      // un bouton par choix, avec son texte : le choix actif est mis en évidence
      var $b = $('<div class="ocr-comparaison">');
      $b.append($('<div>').append('<span class="ocr-base-titre">' + esc(titre) + '</span> ')
        .append($('<span class="ocr-base">').text(valeurBase)));
      var $g = $('<div class="ocr-choix" role="radiogroup">').appendTo($b);
      options.forEach(function (o) {
        $('<button type="button" class="ocr-choix-btn" role="radio">').attr({'data-valeur': o[0], title: o[2] || ''}).text(o[1])
          .toggleClass('actif', o[0] === defaut).attr('aria-checked', o[0] === defaut ? 'true' : 'false')
          .on('click', function () {
            $g.find('.ocr-choix-btn').removeClass('actif').attr('aria-checked', 'false');
            $(this).addClass('actif').attr('aria-checked', 'true');
          }).appendTo($g);
      });
      return $b;
    }
    function comparer(sid) {
      var b = bases[sid];
      var $sec = $('.ocr-section[data-section="' + sid + '"]');
      $sec.find('.ocr-comparaison').remove();
      if (!b) { return; }
      // adresse : comparée comme un tout (rue + code postal + ville)
      var $adr = $sec.find('.ocr-valeur[data-cible^="adresse."]');
      var adrDiff = false, adrBase = [];
      $adr.each(function () {
        var cle = $(this).data('cle'), vb = b[cle] || '';
        if (vb) { adrBase.push(vb.replace(/\n/g, ', ')); }
        if (vb && $(this).val() && normComp(vb) !== normComp($(this).val())) { adrDiff = true; }
      });
      if (adrDiff) {
        var $ville = $sec.find('.ocr-valeur[data-cible="adresse.city"]');
        $ville.closest('.ocr-champ').append(bloc('Adresse dans la base :', adrBase.join(' – '), 'choix_adresse_' + sid,
          OPTIONS_COORD, 'ajout').attr('data-groupe', 'adresse'));
      }
      // autres champs : un par un
      $sec.find('.ocr-valeur').not('[data-cible^="adresse."]').each(function () {
        var $in = $(this), cle = $in.data('cle'), cible = $in.data('cible'), vb = b[cle];
        if (vb === undefined || vb === '' || !$in.val() || normComp(vb, cible) === normComp($in.val(), cible)) { return; }
        var coord = /^(telephone|courriel)\./.test(cible);
        var opts = coord
          ? OPTIONS_COORD
          : OPTIONS_CHAMP;
        $in.closest('.ocr-champ').append(bloc('Dans la base :', texteValeur($in, vb), 'choix_' + cle, opts, coord ? 'ajout' : 'lu')
          .attr('data-cle', cle));
      });
    }
    function majIgnore(sid) {
      var $sec = $('.ocr-section[data-section="' + sid + '"]');
      $sec.toggleClass('ocr-ignoree', $sec.find('input[name="personne_' + sid + '"]:checked').val() === 'ignorer');
    }
    $(document).on('change', '.ocr-doublons input[type="radio"]', function () {
      var sid = $(this).closest('.ocr-section').data('section');
      majIgnore(sid);
      chargerBase(sid);
    });
    D.sections.forEach(function (s) { majIgnore(s.id); });
    $('.ocr-valeur').on('change', function () {
      var sid = $(this).data('section');
      var $ign = $('input[name="personne_' + sid + '"][value="ignorer"]');
      if ($ign.prop('checked') && $(this).val()) {
        $('input[name="personne_' + sid + '"][value="nouveau"]').prop('checked', true);
        majIgnore(sid);
      }
      if (bases[sid]) { setTimeout(function () { comparer(sid); }, 0); }
    });
    D.sections.forEach(function (s) { chargerBase(s.id); });   // contact déjà choisi (réaffichage)
    function choixChamps() {
      var choix = {};
      $('.ocr-comparaison').each(function () {
        var v = $(this).find('.ocr-choix-btn.actif').data('valeur');
        if (!v) { return; }
        if ($(this).data('groupe') === 'adresse') {
          $(this).closest('.ocr-section').find('.ocr-valeur[data-cible^="adresse."]').each(function () { choix[$(this).data('cle')] = v; });
        } else {
          choix[$(this).data('cle')] = v;
        }
      });
      return choix;
    }

    // ---- envoi : enregistrement, fiche du donneur dans un nouvel onglet, retour à la liste
    function afficherPdf(url, nom, suite) {
      var h = Math.round($(window).height() * 0.9);
      var $d = $('<div class="ocr-pdf-final">').append(
        $('<iframe>').attr({src: url, title: 'PDF enregistré'}).css({width: '100%', height: '100%', border: 0}));
      $d.dialog({
        title: 'PDF enregistré' + (nom ? ' : ' + nom : ''),
        modal: true,
        width: Math.min($(window).width() * 0.9, 1000),
        height: h,
        buttons: [
          {text: 'Ouvrir dans un onglet', icons: {primary: 'fa-external-link'}, click: function () { window.open(url, '_blank'); }},
          {text: 'Retour à la liste', icons: {primary: 'fa-check'}, click: function () { $d.dialog('close'); }}
        ],
        close: function () { window.location.href = suite; }
      });
    }

    function envoyer() {
      var donnees = {valeurs: {}, personnes: {}, choix: choixChamps()};
      $('.ocr-valeur').each(function () { donnees.valeurs[$(this).data('cle')] = $(this).val(); });
      D.sections.forEach(function (s) {
        donnees.personnes[s.id] = $('input[name="personne_' + s.id + '"]:checked').val() || 'nouveau';
      });
      // l'onglet est ouvert tout de suite (au clic), sinon le navigateur le bloquerait
      var onglet = window.open('', '_blank');
      if (onglet) { onglet.document.write('<p style="font-family:sans-serif">Enregistrement du donneur…</p>'); }
      $('#ocr-valider').prop('disabled', true);
      $.post(D.url_action, {
        qfKey: $('input[name="qfKey"]').val(), action_ocr: 'valider', ajax: 1,
        donnees: JSON.stringify(donnees)
      }, null, 'json')
        .done(function (r) {
          if (r.ok) {
            if (onglet) { onglet.location.href = r.url_contact; }
            if (r.url_pdf) {
              // PDF final (allégé, valeurs ajoutées) affiché pour contrôle, puis retour à la liste
              afficherPdf(r.url_pdf, r.nom_pdf, onglet ? r.url_liste : r.url_contact);
            }
            else if (onglet) { window.location.href = r.url_liste; }
            else { window.location.href = r.url_contact; }   // fenêtres bloquées : on ouvre ici
            return;
          }
          if (onglet) { onglet.close(); }
          $('#ocr-valider').prop('disabled', false);
          if (r.doublons) { Object.keys(r.doublons).forEach(function (sid) { proposerDoublons(sid, r.doublons[sid]); }); }
          CRM.alert(r.erreur, r.doublons ? 'Contacts existants' : 'Enregistrement impossible', r.doublons ? 'alert' : 'error');
        })
        .fail(function (x) {
          if (onglet) { onglet.close(); }
          $('#ocr-valider').prop('disabled', false);
          CRM.alert('Erreur du serveur (' + x.status + ')', 'Enregistrement impossible', 'error');
        });
    }

    $('#ocr-form').on('submit', function (e) {
      if ($('#ocr-action').val() !== 'valider') { return true; }
      e.preventDefault();
      var datesOk = true;
      $('input[placeholder="JJ/MM/AAAA"]').each(function () { if ($(this).val() && !verifierDate($(this))) { datesOk = false; } });
      if (!datesOk) {
        CRM.alert('Une date est invalide : corrigez-la (format JJ/MM/AAAA).', 'Date', 'error');
        return false;
      }
      var sansChoix = $('.ocr-doublons.ocr-a-choisir').filter(function () {
        return !$(this).find('input[type="radio"]:checked').length;
      });
      if (sansChoix.length) {
        CRM.alert('Choisissez, pour chaque personne signalée, le contact à mettre à jour ou la création d\'un nouveau contact.', 'Contacts existants', 'alert');
        return false;
      }
      var douteuses = D.sections.filter(function (s) {
        if ($('input[name="personne_' + s.id + '"]:checked').val() === 'ignorer') { return false; }
        var r = etatAdresse[s.id];
        return r && (r.enCours || !r.sur);
      }).map(function (s) { return s.libelle; });
      if (douteuses.length) {
        CRM.confirm({message: 'Adresse non confirmée pour : ' + douteuses.join(', ') +
          '. Enregistrer quand même ?'}).on('crmConfirm:yes', envoyer);
      } else {
        envoyer();
      }
      return false;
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
