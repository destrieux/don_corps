<?php
namespace Civi\DonCorps;

use Civi\Api4\Service\Spec\Provider\Generic\SpecProviderInterface;
use Civi\Api4\Service\Spec\RequestSpec;
use Civi\Core\Service\AutoService;

/**
 * Numérotation automatique active : une création par l'API, un import ou Form Builder peut
 * omettre le numéro, même si le champ est obligatoire, puisqu'il est attribué à l'enregistrement.
 *
 * @service
 * @internal
 */
class NumerotationApi extends AutoService implements SpecProviderInterface {

  public function modifySpec(RequestSpec $spec) {
    foreach ([Numerotation::CHAMP, Numerotation::GROUPE . '.' . Numerotation::CHAMP] as $nom) {
      $champ = $spec->getFieldByName($nom);
      if ($champ) {
        $champ->setRequired(FALSE);
      }
    }
  }

  public function applies($entity, $action) {
    return $action === 'create' && Numerotation::active();
  }

}
