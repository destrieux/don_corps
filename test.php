<?php
eval(`cv php:boot --cwd=/Applications/MAMP/htdocs/dev`);
use CRM_DonCorps_ExtensionUtil as E;
use Civi\DonCorps\Install\Dedupe;

//InstallEntities::installFile("Entities_to_create_types_evenements.php");

    $msg="*** Reglage des règles de dédoublonage";
      \Civi::log()->info("don_corps : ".$msg);
      Dedupe::install();