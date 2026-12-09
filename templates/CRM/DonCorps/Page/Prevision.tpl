<div class="crm-block crm-content-block don-corps-prevision">

  <form method="get" action="{$actionFormulaire|escape}" class="crm-form-block">
    {foreach from=$champsCaches key=nom item=val}<input type="hidden" name="{$nom|escape}" value="{$val|escape}">{/foreach}
    <label>Corps reçus visés par an
      <input type="number" name="cible" value="{$options.cible}" min="1" style="width:6em">
    </label>
    &nbsp;<label>à partir de
      <input type="number" name="debut_cible" value="{$options.debut_cible|default:''}" placeholder="{$defautDebutCible}" style="width:6em">
    </label>
    &nbsp;<label title="Nombre d'années complètes sur lesquelles les probabilités sont mesurées">période de mesure (ans)
      <input type="number" name="annees_calage" value="{$options.annees_calage|default:''}" placeholder="8" min="4" max="30" style="width:5em">
    </label>
    &nbsp;<button type="submit" class="crm-button">Recalculer</button>
  </form>

  {if $peutRegler && $centres}
  <form method="post" action="{$urlPage|escape}" class="crm-form-block" style="margin-top:.5em">
    <input type="hidden" name="cle" value="{$cleFormulaire|escape}">
    <label>Centre du labo de cette base
      <select name="centre_labo">
        <option value=""{if !$centreLaboRegle} selected{/if}>Automatique (centre qui compte le plus de donateurs)</option>
        {foreach from=$centres key=nom item=libelle}
          <option value="{$nom|escape}"{if $nom == $centreLaboRegle} selected{/if}>{$libelle|escape}</option>
        {/foreach}
      </select>
    </label>
    &nbsp;<button type="submit" class="crm-button">Enregistrer</button>
  </form>
  {/if}

  {if $erreur}
  <div class="messages status crm-error no-popup">
    <p><strong>Calcul impossible.</strong></p>
    <p>{$erreur|escape}</p>
  </div>
  {else}

  <h3>En bref</h3>
  <ul>
    <li>Rythme durable pour {$r.cible} corps reçus par an : <strong>{$r.rythme_durable|string_format:"%.0f"} inscriptions par an</strong>
      (dont {$r.autres_centres_par_an|string_format:"%.0f"} corps/an d'inscrits d'autres centres).</li>
    <li>Un nouvel inscrit est reçu au labo dans {$pct.vie} % des cas :
      {$pct.a10} % dans les 10 ans,
      {$pct.a20} % dans les 20 ans
      (inscrits {$r.nouveaux_inscrits.periode.0}-{$r.nouveaux_inscrits.periode.1} : {$r.nouveaux_inscrits.nombre},
      âge médian {$r.nouveaux_inscrits.age_median} ans, {$pct.femmes} % de femmes).</li>
    <li>Corps reçus prévus en {$r.annee_en_cours.annee} : {$r.annee_en_cours.prevu|string_format:"%.0f"}.</li>
    <li>Taux mesurés sur {$r.periode_calage.0}-{$r.periode_calage.1}. Test (calage sur la 1re moitié, prédiction de la 2de) :
      écart de {$ecartPct} %{if $ecartPct < -10 || $ecartPct > 10} <strong>— à lire avec prudence</strong>{/if}.</li>
  </ul>

  <h3>Corps reçus prévus par an</h3>
  <p class="description">Survolez une année pour lire les valeurs. La courbe « Avec le calendrier » suppose que les inscriptions du tableau ci-dessous sont réalisées.</p>
  {$graphCorps nofilter}

  <h3>Inscriptions à réaliser chaque année</h3>
  {$graphInscriptions nofilter}

  <h3>Calendrier d'inscriptions pour rester à {$r.cible}</h3>
  <table class="display">
    <thead><tr><th>Année</th><th>Inscriptions à réaliser</th><th>Corps reçus prévus</th><th>Dont inscrits actuels et autres centres</th></tr></thead>
    <tbody>
    {foreach from=$r.calendrier item=c}
      <tr><td>{$c.annee}</td><td>{$c.inscriptions}</td><td>{$c.deces_prevus}</td><td>{$c.deces_sans_nouveaux}</td></tr>
    {/foreach}
    </tbody>
  </table>

  <h3>Corps reçus prévus selon un nombre fixe d'inscriptions par an</h3>
  <table class="display">
    <thead><tr><th>Inscriptions/an</th>{foreach from=$r.scenarios.annees item=a}<th>{$a}</th>{/foreach}</tr></thead>
    <tbody>
    {foreach from=$r.scenarios.lignes item=l}
      <tr><td>{$l.inscriptions_par_an}</td>{foreach from=$r.scenarios.annees item=a}<td>{$l.$a}</td>{/foreach}</tr>
    {/foreach}
    </tbody>
  </table>

  <h3>Test du modèle</h3>
  <table class="display">
    <thead><tr><th>Année</th><th>Prévu</th><th>Observé</th></tr></thead>
    <tbody>
    {foreach from=$r.test.lignes item=t}
      <tr><td>{$t.annee}</td><td>{$t.prevu}</td><td>{$t.observe}</td></tr>
    {/foreach}
    </tbody>
  </table>

  <h3>Contrôle des données</h3>
  <ul>
    <li>Lignes lues : {$r.controle_donnees.lignes}</li>
    <li>Sans année d'inscription : {$r.controle_donnees.sans_annee_inscription} (dont {$r.controle_donnees.dont_autres_centres} d'autres centres, dont les corps reçus sont comptés à part)</li>
    <li>Âge absent ou hors 15-110 ans : {$r.controle_donnees.age_absent_ou_hors_plage} (exclus)</li>
    <li>Décédés non reçus sans année : {$r.controle_donnees.decede_non_recu_sans_annee} (exclus)</li>
    <li>Annulation ou décès avant inscription : {$r.controle_donnees.sortie_avant_inscription} (exclus)</li>
  </ul>
  {/if}
</div>
