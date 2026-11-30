<?php

declare(strict_types=1);

namespace Workflow\ActionTypes;

use Atro\ActionTypes\AbstractAction;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Utils\Condition\Condition;
use Espo\ORM\Entity;

/**
 * Native action type behind workflow transition buttons. Conditions gate button visibility;
 * executing the action delegates to the ordinary record service so all guards still apply.
 */
final class Transition extends AbstractAction
{
    public static function getTypeLabel(): ?string
    {
        return 'Workflow Transition';
    }

    public function useMassActions(Entity $action, \stdClass $input): bool
    {
        return false;
    }

    public function executeNow(Entity $action, \stdClass $input): bool
    {
        $entityType = (string) $action->get('sourceEntity');
        $entityId = (string) ($input->entityId ?? '');
        if ($entityType === '' || $entityId === '') {
            throw new BadRequest('Missing transition target.');
        }

        $entity = $this->getEntityManager()->getRepository($entityType)->get($entityId);
        if ($entity === null) {
            throw new BadRequest('Transition target no longer exists.');
        }

        $rawConditions = $action->get('conditions');
        $conditions = is_string($rawConditions) ? json_decode($rawConditions, true) : json_decode(json_encode($rawConditions), true);
        if (!is_array($conditions) || Condition::isCheck(Condition::prepare($entity, $conditions)) !== true) {
            throw new BadRequest('This transition is not available for the current stage.');
        }

        $rawData = $action->get('data');
        $data = is_string($rawData) ? json_decode($rawData) : json_decode(json_encode($rawData));
        if (!is_object($data) || !isset($data->stageField, $data->toStage)) {
            throw new BadRequest('Invalid transition action.');
        }

        $this->getServiceFactory()->create($entityType)->updateEntity($entityId, (object) [
            (string) $data->stageField => (string) $data->toStage,
        ]);

        return true;
    }
}
