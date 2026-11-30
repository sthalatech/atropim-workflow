<?php

declare(strict_types=1);

namespace Workflow\ActionTypes;

use Atro\ActionTypes\AbstractAction;
use Atro\Core\Container;
use Espo\ORM\Entity;

/**
 * Native action type behind workflow transition buttons. Conditions gate button visibility;
 * executing the action delegates to the ordinary record service so all guards still apply.
 */
final class Transition extends AbstractAction
{
    /** @var Container */
    protected Container $container;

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
        (new \Workflow\Core\TransitionAction($this->container))->transition((string) $action->get('id'), (string) ($input->entityId ?? ''));
        return true;
    }
}
