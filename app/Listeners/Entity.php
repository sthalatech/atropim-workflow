<?php

declare(strict_types=1);

namespace Workflow\Listeners;

use Atro\Core\EventManager\Event;
use Atro\Listeners\AbstractListener;
use Espo\ORM\Entity as OrmEntity;
use Workflow\Core\RuleEngine;

class Entity extends AbstractListener
{
    public function beforeSave(Event $event): void
    {
        $this->apply($event, 'beforeSave');
    }

    public function afterSave(Event $event): void
    {
        $this->apply($event, 'afterSave');
    }

    private function apply(Event $event, string $type): void
    {
        $entity = $event->getArgument('entity');
        $rules = $this->getEntityManager()->getRepository('WorkflowRule')
            ->where(['isActive' => true, 'entityType' => $entity->getEntityType()])
            ->order('sortOrder', 'ASC')
            ->find();

        if ($rules === []) {
            return;
        }

        $definitions = [];
        foreach ($rules as $rule) {
            $definitions[] = [
                'event' => $rule->get('event'),
                'when' => $rule->get('when') ?? [],
                'guards' => $rule->get('guards') ?? [],
                'changes' => $rule->get('changes') ?? [],
            ];
        }

        $engine = new RuleEngine(
            fn (string $field): mixed => $this->read($entity, $field),
            fn (string $field, mixed $value): mixed => $entity->set($field, $value),
            fn (string $field): bool => $entity->isAttributeChanged($field)
        );
        $engine->apply($type, $definitions);
    }

    private function read(OrmEntity $entity, string $field): mixed
    {
        if (str_ends_with($field, 'Was')) {
            return $entity->getFetched(substr($field, 0, -3));
        }

        return $entity->get($field);
    }
}
