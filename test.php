<?php
use CRM_DonCorps_ExtensionUtil as E;
use Civi\DonCorps\Install\InstallProfile;       ## installation des profils depuis managed/UFGroup...mgd.php.disable
InstallProfile::install ('Inscription_donateur','ContactsDDC','New DonateurDDC');