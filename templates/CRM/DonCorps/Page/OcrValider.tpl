{* Validation d'un formulaire lu par OCR *}
<div class="crm-container don-corps-ocr-valider">
  <p><a href="{$urlRetour}"><i class="crm-i fa-arrow-left"></i> {ts}Retour à la liste{/ts}</a>
     — {ts}Statut :{/ts} <strong>{$statut}</strong>
     {if $ins.modele} — {ts}Version :{/ts} {$ins.modele|escape}{/if}</p>

  {if $ins.statut eq 'a_valider'}
    <form method="post" action="{$urlAction}" id="ocr-form">
      <input type="hidden" name="qfKey" value="{$qfKey}">
      <input type="hidden" name="action_ocr" value="valider" id="ocr-action">
      <input type="hidden" name="donnees" id="ocr-donnees">
      <div class="ocr-colonnes">
        <div class="ocr-champs" id="ocr-champs"></div>
        <div class="ocr-scan">
          <div class="ocr-onglets" id="ocr-onglets"></div>
          <div class="ocr-image-cadre" id="ocr-cadre">
            {* le calque de surlignage a exactement la taille de l'image (et non du cadre qui défile) *}
            <div class="ocr-page">
              <img id="ocr-image" alt="page scannée">
              <div id="ocr-surlignage"></div>
            </div>
          </div>
        </div>
      </div>
      <div class="ocr-boutons">
        <button type="submit" class="crm-button" id="ocr-valider"><i class="crm-i fa-check"></i> {ts}Valider et créer les contacts{/ts}</button>
        <button type="button" class="crm-button cancel" id="ocr-rejeter"><i class="crm-i fa-trash"></i> {ts}Rejeter le formulaire{/ts}</button>
        <button type="button" class="crm-button" id="ocr-relancer"><i class="crm-i fa-refresh"></i> {ts}Relire (OCR){/ts}</button>
      </div>
    </form>
  {elseif $ins.statut eq 'erreur'}
    <div class="messages error no-popup">{$ins.erreur|escape}</div>
    <form method="post" action="{$urlAction}">
      <input type="hidden" name="qfKey" value="{$qfKey}">
      <button type="submit" name="action_ocr" value="relancer" class="crm-button">{ts}Relancer la lecture{/ts}</button>
      <button type="submit" name="action_ocr" value="rejeter" class="crm-button cancel">{ts}Supprimer{/ts}</button>
    </form>
  {else}
    <div class="messages status no-popup">{ts}Ce formulaire n'est pas en attente de validation.{/ts}</div>
  {/if}
</div>
