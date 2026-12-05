/**
 * Schéma du corps : colore chaque zone du SVG selon le champ qui lui correspond.
 *
 * Dans Form Builder :
 *  - un bloc "Contenu enrichi" contenant :  <div class="dc-schema"></div>
 *  - sur CHAQUE champ de zone, la classe CSS :  dc-zone-<id de la zone>
 *      ex. champ "Bras droit"      -> dc-zone-bras_d
 *          champ "Coude gauche"    -> dc-zone-coude_g
 *          champ "Thorax"          -> dc-zone-thorax
 *
 * Les zones disponibles (id du SVG) sont listées en bas de ce fichier.
 */
(function ($) {
  'use strict';

  /* ===== Correspondance valeur de l'option -> état du dessin =====
   * Les clés sont comparées en minuscules, sans accents ni espaces superflus.
   * Si vos options ont des valeurs numériques (1, 2, 3), ajoutez-les ici,
   * par ex. '1': 'exploitee', '2': null, '3': 'non_exploitable'
   */
  var ETATS = {
    'exploite':        'exploitee',        // rouge
    'pas exploite':    null,               // aspect normal
    'inexploitable':   'non_exploitable',  // gris clair (ou masqué)
    'reserve':         'reserve'           // orange
  };

  // URL du dessin, déduite de l'emplacement de ce script (…/js/schema-corps.js -> …/images/bonhomme.svg)
  var src = (document.currentScript && document.currentScript.src) || '';
  var SVG_URL = src
    ? src.replace(/js\/schema-corps\.js.*$/, 'images/bonhomme.svg')
    : (CRM.resourceUrls && CRM.resourceUrls['don_corps'] || '') + '/images/bonhomme.svg';

  // Témoin de chargement (à vérifier dans la console : window.donCorpsSchema)
  window.donCorpsSchema = { charge: true, svg: SVG_URL };
  if (window.console) console.log('[don_corps] schéma chargé, SVG :', SVG_URL);
  var svgCache = null;

  function normaliser(v) {
    return String(v || '')
      .normalize('NFD').replace(/[̀-ͯ]/g, '')
      .replace(/[_\s]+/g, ' ')
      .trim().toLowerCase();
  }

  // Valeur ET libellé choisis dans un conteneur de champ
  // (liste déroulante, select2 ou boutons radio)
  function lireChamp($champ) {
    var res = { valeur: null, libelle: null };
    $champ.find('input, select').each(function () {
      var $el = $(this);
      if ($el.is(':checkbox, :radio')) {
        if ($el.is(':checked')) {
          res.valeur = $el.val();
          var $lab = $el.attr('id') ? $('label[for="' + $el.attr('id') + '"]') : $();
          res.libelle = ($lab.length ? $lab : $el.parent('label')).text();
        }
      }
      else if ($el.is('select')) {
        if ($el.val()) {
          res.valeur = $el.val();
          res.libelle = $el.find('option:selected').first().text();
        }
      }
      else if ($el.val() && !$el.is(':button, :submit')) {
        res.valeur = $el.val();
      }
    });
    if (Array.isArray(res.valeur)) res.valeur = res.valeur[0];
    // select2 : le libellé est affiché dans un span
    if (res.valeur && !res.libelle) {
      res.libelle = $champ.find('.select2-chosen, .select2-selection__rendered').first().text();
    }
    return res;
  }

  // Cherche l'état d'abord par la valeur, puis par le libellé de l'option
  function etatDe(lecture) {
    var k1 = normaliser(lecture.valeur), k2 = normaliser(lecture.libelle);
    if (k1 in ETATS) return ETATS[k1];
    if (k2 in ETATS) return ETATS[k2];
    return undefined;
  }

  function champsZones() {
    var liste = [];
    $('[class*="dc-zone-"]').each(function () {
      var m = (this.getAttribute('class') || '').match(/(?:^|\s)dc-zone-([\w-]+)/);
      if (m) liste.push({ el: this, zone: m[1] });
    });
    return liste;
  }

  function appliquer() {
    var $svgs = $('.dc-schema svg');
    if (!$svgs.length) return;

    // Remise à zéro
    $svgs.find('.exploitee, .non_exploitable, .reserve').each(function () {
      this.classList.remove('exploitee', 'non_exploitable', 'reserve');
    });

    champsZones().forEach(function (c) {
      var etat = etatDe(lireChamp($(c.el)));
      if (!etat) return;
      $svgs.each(function () {
        var el = this.querySelector('#' + c.zone);
        if (el) el.classList.add(etat);
      });
    });
  }

  // Diagnostic : dans la console, taper  donCorpsSchema.diagnostic()
  window.donCorpsSchema.diagnostic = function () {
    var svg = document.querySelector('.dc-schema svg');
    var lignes = champsZones().map(function (c) {
      var l = lireChamp($(c.el));
      return {
        zone: c.zone,
        'zone trouvée dans le dessin': !!(svg && svg.querySelector('#' + c.zone)),
        valeur: l.valeur,
        libelle: l.libelle && $.trim(l.libelle),
        'état reconnu': etatDe(l) === undefined ? 'NON RECONNU' : String(etatDe(l))
      };
    });
    console.log('Dessin présent :', !!svg, '— champs dc-zone-* trouvés :', lignes.length);
    if (console.table) console.table(lignes); else console.log(lignes);
    return lignes.length;
  };

  // Repère le marqueur texte [schema-corps] (ou le texte "<div class="dc-schema"></div>"
  // saisi en mode texte) et le remplace par le conteneur du dessin
  function convertirMarqueurs() {
    $('p, div, span').filter(function () {
      if ($(this).children().length || $(this).closest('.dc-schema').length) return false;
      var t = $.trim($(this).text());
      return t === '[schema-corps]' || t === '<div class="dc-schema"></div>';
    }).each(function () {
      $(this).replaceWith('<div class="dc-schema"></div>');
    });
  }

  // Insère le SVG dans chaque <div class="dc-schema"> vide
  function inserer() {
    convertirMarqueurs();
    var $vides = $('.dc-schema').filter(function () { return !$(this).find('svg').length; });
    if (!$vides.length) return;
    var poser = function (txt) { $vides.html(txt); appliquer(); };
    if (svgCache) poser(svgCache);
    else $.get(SVG_URL, null, null, 'text').done(function (txt) { svgCache = txt; poser(txt); });
  }

  // Mise à jour à chaque modification d'un champ de zone
  $(document).on('change input', '[class*="dc-zone-"] :input', appliquer);

  // Form Builder (Angular) construit la page après le chargement : on surveille le DOM
  var timer;
  new MutationObserver(function () {
    clearTimeout(timer);
    timer = setTimeout(function () { inserer(); appliquer(); }, 150);
  }).observe(document.documentElement, { childList: true, subtree: true });

})(CRM.$);

/* Zones disponibles (côté = côté du PATIENT) :
 *  Tête / tronc : crane, face, oeil_d, oeil_g, os_petreux_d, os_petreux_g, cou,
 *                 thorax, abdomen_pelvis, dos
 *  Membres sup. : epaule_d, bras_d, coude_d, avantbras_d, main_poignet_d,
 *                 epaule_g, bras_g, coude_g, avantbras_g, main_poignet_g,
 *                 membre_sup_d, membre_sup_g   (membre entier)
 *  Membres inf. : hanche_d, cuisse_d, genou_d, jambe_d, pied_cheville_d,
 *                 hanche_g, cuisse_g, genou_g, jambe_g, pied_cheville_g,
 *                 membre_inf_d, membre_inf_g   (membre entier)
 */
