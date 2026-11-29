<?php

declare(strict_types=1);

namespace Workflow\Listeners;

use Atro\Core\EventManager\Event;
use Atro\Listeners\AbstractListener;
use Espo\ORM\Entity as OrmEntity;
use Workflow\Core\RuleEngine;

class Entity extends AbstractListener
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private static array $rules = [];

    public function beforeSave(Event $event): void
    {
        $this->apply($event, 'beforeSave');
    }

    public function afterSave(Event $event): void
    {
        // Rules are intentionally beforeSave-only: afterSave guards cannot prevent
        // a committed save and afterSave changes would not persist.
        $entity = $event->getArgument('entity');
        if ($entity->getEntityType() === 'WorkflowRule') {
            self::$rules = [];
        }
    }

    private function apply(Event $event, string $type): void
    {
        $entity = $event->getArgument('entity');
        $entityType = $entity->getEntityType();
        if ($entityType === 'WorkflowRule') {
            return;
        }

        $rules = self::$rules[$entityType] ??= $this->loadRules($entityType);
        if (count($rules) === 0) {
            return;
        }

        $engine = new RuleEngine(
            fn (string $field): mixed => $this->read($entity, $field),
            fn (string $field, mixed $value): mixed => $entity->set($field, $value),
            fn (string $field): bool => $entity->isAttributeChanged($field)
        );
        $engine->apply($type, $rules);
    }

    /** @return array<int, array<string, mixed>> */
    private function loadRules(string $entityType): array
    {
        $rules = $this->getEntityManager()->getRepository('WorkflowRule')
            ->where(['isActive' => true, 'entityType' => $entityType, 'event' => 'beforeSave'])
            ->order('sortOrder', 'ASC')
            ->find();

        $definitions = [];
        foreach ($rules as $rule) {
            $definitions[] = [
                'event' => 'beforeSave',
                'conditionJson' => $this->array($rule->get('conditionJson')),
                'guards' => $this->array($rule->get('guards')),
                'changes' => $this->array($rule->get('changes')),
            ];
        }

        return $definitions;
    }

    private function array(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            return (array) $value;
        }

        return is_array($value) ? $value : [];
    }

    private function read(OrmEntity $entity, string $field): mixed
    {
        if (str_starts_with($field, '@')) {
            return $entity->getFetched(substr($field, 1));
        }

        return $entity->get($field);
    }
}
