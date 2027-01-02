<?php

/**
 * Page de gestion de l'abonnement iCalendar personnel.
 *
 * Permet à l'utilisateur connecté de :
 * - générer une URL iCalendar personnelle ;
 * - consulter l'existence d'un abonnement actif ;
 * - révoquer son abonnement.
 *
 * Chaque URL est associée au contact CiviCRM connecté et protégée
 * par un token aléatoire dont seul le hash SHA-256 est conservé en base.
 */
class CRM_DonCorps_Page_DonCorpsICalToken extends CRM_Core_Page {

  public function run() {
    $contactId = CRM_Core_Session::getLoggedInContactID();

    if (!$contactId) {
      CRM_Core_Error::statusBounce(
        ts('Vous devez être connecté pour gérer votre abonnement iCalendar.')
      );
    }

    $icalUrl = NULL;

    // Révocation du token actuel
    if (!empty($_POST['revoke_ical_token'])) {
      $this->revokeTokens($contactId);

      CRM_Core_Session::setStatus(
        'Votre abonnement iCalendar a été révoqué.',
        'Abonnement iCalendar',
        'success'
      );
    }

    // Génération d'un nouveau token
    if (!empty($_POST['generate_ical_token'])) {
      $token = bin2hex(random_bytes(32));

      // URL adaptée à la plateforme (WordPress ou Standalone)
      $icalUrl = \Civi\DonCorps\ICal\Calendar::feedUrl($token);

      // Le nouveau token remplace l'ancien
      $this->revokeTokens($contactId);

      CRM_Core_DAO::executeQuery(
        'INSERT INTO civicrm_don_corps_ical_token
            (contact_id, token_hash, created_date, is_active)
         VALUES
            (%1, %2, NOW(), 1)',
        [
          1 => [$contactId, 'Integer'],
          2 => [hash('sha256', $token), 'String'],
        ]
      );
    }

    // Vérifie s'il existe encore un abonnement actif
    $hasActiveToken = (bool) CRM_Core_DAO::singleValueQuery(
      'SELECT id
       FROM civicrm_don_corps_ical_token
       WHERE contact_id = %1
         AND is_active = 1
       LIMIT 1',
      [1 => [$contactId, 'Integer']]
    );

    $this->assign('icalUrl', $icalUrl);
    $this->assign('hasActiveToken', $hasActiveToken);

    parent::run();
  }

  /**
   * Désactive tous les tokens actifs du contact.
   */
  private function revokeTokens(int $contactId): void {
    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_don_corps_ical_token
       SET is_active = 0
       WHERE contact_id = %1
         AND is_active = 1',
      [1 => [$contactId, 'Integer']]
    );
  }

}
