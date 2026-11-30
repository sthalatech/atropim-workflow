<?php

declare(strict_types=1);

namespace Workflow\Listeners;

use Atro\Core\EventManager\Event;
use Atro\Listeners\AbstractListener;
use Workflow\Core\StateMachine;
use Workflow\Core\TransitionAction;

class Entity extends AbstractListener
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $definitions = [];

    public function beforeSave(Event $event): void
    {
        $entity = $event->getArgument('entity');
        $entityType = $entity->getEntityType();

        if ($entityType === 'Action') {
            (new TransitionAction($this->getContainer()))->beforeSave($event);
            return;
        }

        if (in_array($entityType, ['Workflow', 'WorkflowStage', 'WorkflowTransition', 'WorkflowTransitionRule'], true)) {
            $this->definitions = [];
            return;
        }

        $engine = new StateMachine(
            fn (string $field): mixed => $entity->get($field),
            fn (string $field, mixed $value): mixed => $entity->set($field, $value),
            fn (string $field): mixed => $entity->getFetched($field)
        );
        foreach ($this->loadDefinitions($entityType) as $definition) {
            $engine->apply([$definition]);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function loadDefinitions(string $entityType): array
    {
        if (isset($this->definitions[$entityType])) {
            return $this->definitions[$entityType];
        }

        $em = $this->getEntityManager();
        $workflows = $em->getRepository('Workflow')
            ->where(['isActive' => true, 'entityType' => $entityType])
            ->order('sortOrder', 'ASC')
            ->find();

        $result = [];
        foreach ($workflows as $workflow) {
            $transitions = [];
            $transitionRows = $em->getRepository('WorkflowTransition')
                ->where(['workflowId' => $workflow->get('id'), 'isActive' => true])
                ->order('sortOrder', 'ASC')
                ->find();

            foreach ($transitionRows as $transition) {
                $rules = [];
                $ruleRows = $em->getRepository('WorkflowTransitionRule')
                    ->where(['transitionId' => $transition->get('id'), 'isActive' => true])
                    ->order('sortOrder', 'ASC')
                    ->find();

                foreach ($ruleRows as $rule) {
                    $rules[] = [
                        'type' => (string) $rule->get('type'),
                        'fields' => $this->array($rule->get('fields')),
                        'message' => (string) ($rule->get('message') ?? ''),
                    ];
                }

                $transitions[] = [
                    'fromStage' => $em->getRepository('WorkflowStage')->get($transition->get('fromStageId'))?->get('code'),
                    'toStage' => $em->getRepository('WorkflowStage')->get($transition->get('toStageId'))?->get('code'),
                    'rules' => $rules,
                ];
            }

            $initialStage = null;
            $initialRows = $em->getRepository('WorkflowStage')
                ->where(['workflowId' => $workflow->get('id'), 'isInitial' => true])
                ->order('sortOrder', 'ASC')
                ->find();
            foreach ($initialRows as $stage) {
                $initialStage = $stage->get('code');
                break;
            }

            $result[] = [
                'name' => (string) $workflow->get('name'),
                'stageField' => (string) $workflow->get('stageField'),
                'resumeStageField' => (string) ($workflow->get('resumeStageField') ?? ''),
                'initialStage' => $initialStage,
                'transitions' => $transitions,
            ];
        }

        return $this->definitions[$entityType] = $result;
    }

    private function array(mixed $value): array
    {
        return match (true) {
            $value instanceof \stdClass => (array) $value,
            is_array($value) => $value,
            is_string($value) && $value !== '' => (array) json_decode($value, true),
            default => [],
        };
    }
}
