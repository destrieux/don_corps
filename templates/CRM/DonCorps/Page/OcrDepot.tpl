{* Dépôt des formulaires scannés et suivi du traitement *}
<div class="crm-container don-corps-ocr">
  {if !$configure}
    <div class="messages status no-popup">
      {ts}Le service OCR n'est pas configuré.{/ts}
      <a href="{$urlReglages}">{ts}Indiquer son adresse et son jeton{/ts}</a>
    </div>
  {/if}

  <form method="post" action="{$urlDepot}" enctype="multipart/form-data" class="crm-block crm-form-block">
    <input type="hidden" name="qfKey" value="{$qfKey}">
    <h3>{ts}Déposer des formulaires scannés{/ts}</h3>
    <p>{ts}Un PDF par donneur (toutes les pages du dossier dans le même fichier, dans n'importe quel ordre).{/ts}</p>
    <input type="file" name="fichiers[]" accept="application/pdf" multiple required>
    <button type="submit" class="crm-button"><i class="crm-i fa-upload"></i> {ts}Envoyer à la lecture{/ts}</button>
  </form>

  <h3>{ts}Formulaires{/ts} {if $nbAValider}<span class="crm-ocr-badge">{$nbAValider} {ts}à valider{/ts}</span>{/if}
    <a class="button" href="{$urlActualiser}" style="float:right"><i class="crm-i fa-refresh"></i> {ts}Actualiser{/ts}</a></h3>
  <p class="description">{ts 1=$joursConservation}Chaque formulaire est effacé automatiquement %1 jours après son dépôt, même s'il n'est pas validé. Les contacts créés et le PDF joint à leur fiche sont conservés.{/ts}</p>
  {if $enCours}
    <p class="description"><i class="crm-i fa-spinner fa-spin"></i>
      {ts 1=$enCours}%1 formulaire(s) en cours de lecture : la liste se met à jour toute seule.{/ts}</p>
    {literal}<script>setTimeout(function () { window.location.href = {/literal}{$urlAutoJson}{literal}; }, 20000);</script>{/literal}
  {/if}
  <table class="display">
    <thead>
      <tr>
        <th>#</th><th>{ts}Fichier{/ts}</th><th>{ts}Déposé le{/ts}</th><th>{ts}Statut{/ts}</th>
        <th>{ts}Version{/ts}</th><th>{ts}À vérifier{/ts}</th><th>{ts}Donneur{/ts}</th><th></th>
      </tr>
    </thead>
    <tbody>
    {foreach from=$liste item=l}
      <tr class="crm-ocr-{$l.statut}">
        <td>{$l.id}</td>
        <td>{$l.nom_fichier|escape}</td>
        <td>{$l.created_date|crmDate}</td>
        <td>{$statuts[$l.statut]}{if $l.erreur}<br><small class="crm-error">{$l.erreur|escape}</small>{/if}</td>
        <td>{$l.modele|escape}</td>
        <td>{if $l.statut eq 'a_valider'}{$l.nb_incertains}{/if}</td>
        <td>{if $l.url_contact}<a href="{$l.url_contact}">{$l['contact_id.display_name']|escape}</a>{/if}</td>
        <td>
          {if $l.statut eq 'a_valider'}
            <a class="button" href="{$l.url_valider}"><i class="crm-i fa-check"></i> {ts}Valider{/ts}</a>
          {elseif $l.statut eq 'erreur'}
            <a href="{$l.url_valider}">{ts}Détails{/ts}</a>
          {/if}
          {if $l.statut neq 'valide' and $l.statut neq 'rejete'}
            <form method="post" action="{$urlDepot}" class="crm-ocr-supprimer" data-nom="{$l.nom_fichier|escape}">
              <input type="hidden" name="qfKey" value="{$qfKey}">
              <button type="submit" name="supprimer" value="{$l.id}" class="crm-button"><i class="crm-i fa-trash"></i> {ts}Supprimer{/ts}</button>
            </form>
          {/if}
        </td>
      </tr>
    {foreachelse}
      <tr><td colspan="8">{ts}Aucun formulaire.{/ts}</td></tr>
    {/foreach}
    </tbody>
  </table>
</div>
{literal}
<script>
  document.querySelectorAll('.crm-ocr-supprimer').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (!window.confirm('Supprimer définitivement le formulaire « ' + f.dataset.nom + ' » et sa lecture ?')) {
        e.preventDefault();
      }
    });
  });
</script>
<style>
  .don-corps-ocr td .button, .don-corps-ocr td .crm-button { float: none; display: inline-block; vertical-align: middle; margin: 0; }
  .don-corps-ocr .crm-ocr-supprimer { display: inline-block; vertical-align: middle; margin: 0; }
  .don-corps-ocr .crm-ocr-badge { background: #c0392b; color: #fff; border-radius: 10px; padding: 1px 8px; font-size: .8em; }
  .don-corps-ocr tr.crm-ocr-a_valider td { font-weight: bold; }
  .don-corps-ocr tr.crm-ocr-erreur td { color: #a94442; }
</style>
{/literal}
