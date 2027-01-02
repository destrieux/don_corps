<?php

/**
 * Point d'entrée public du flux iCalendar (civicrm/doncorps/ical-feed).
 *
 * La route est accessible sans connexion : c'est Calendar::serve() qui
 * vérifie le token avant de renvoyer le calendrier.
 */
class CRM_DonCorps_Page_DonCorpsICalFeed extends CRM_Core_Page {

  public function run() {
    \Civi\DonCorps\ICal\Calendar::serve();
  }

}
