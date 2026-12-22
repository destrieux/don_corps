<?php
eval(`cv php:boot --cwd=/Applications/MAMP/htdocs/dev`);
use CRM_DonCorps_ExtensionUtil as E;
use Civi\DonCorps\Entities\InstallEntities;
use Civi\DonCorps\Export\CleanManagedFiles;

//InstallEntities::installFile("Entities_to_create_types_evenements.php");

CleanManagedFiles::cleanMgd();