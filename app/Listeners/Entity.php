<?php

declare(strict_types=1);

namespace Workflow\Listeners;

use Atro\Core\EventManager\Event;
use Atro\Listeners\AbstractListener;
use Espo\ORM\Entity as OrmEntity;
use Workflow\Core\StateMachine;
use Workflow\Core\TransitionAction;

class Entity extends AbstractListener
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $definitions = [];

    private const PENDING_SYNC_KEY = 'workflow.pendingActionSync';

    private const DEFINITION_SCOPES = ['Workflow', 'WorkflowStage', 'WorkflowTransition', 'WorkflowTransitionRule'];

    public function beforeSave(Event $event): void
    {
        $entity = $event->getArgument('entity');
        $entityType = $entity->getEntityType();

        if ($entityType === 'Action') {
            (new TransitionAction($this->getContainer()))->beforeSave($event);
            return;
        }

        if (in_array($entityType, self::DEFINITION_SCOPES, true)) {
            $this->definitions = [];
            if ($entityType === 'WorkflowStage' || ($entityType === 'Workflow' && !$entity->isNew())
                || ($entityType === 'WorkflowTransition' && (string) $entity->getFetched('workflowId') !== (string) $entity->get('workflowId'))) {
                $this->getContainer()->get('memoryStorage')->set(self::PENDING_SYNC_KEY, ['all' => true]);
            } else {
                $this->queueWorkflowSync($entityType, $entity);
            }
            return;
        }

        $engine = new StateMachine(
            fn (string $field): mixed => $entity->get($field),
            fn (string $field, mixed $value): mixed => $entity->set($field, $value),
            fn (string $field): mixed => $entity->getFetched($field),
            $this->currentUserId()
        );
        foreach ($this->loadDefinitions($entityType) as $definition) {
            $engine->apply([$definition]);
        }
    }

    private function currentUserId(): ?string
    {
        try {
            $user = $this->getContainer()->get('user');
        } catch (\Throwable $e) {
            return null;
        }
        return $user && !empty($user->id) ? (string) $user->id : null;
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
                'holdStage' => (string) ($workflow->get('holdStage') ?? ''),
                'restartStage' => (string) ($workflow->get('restartStage') ?? ''),
                'dropStage' => (string) ($workflow->get('dropStage') ?? ''),
                'initialStage' => $initialStage,
                'transitions' => $transitions,
            ];
        }

        return $this->definitions[$entityType] = $result;
    }

    public function afterSave(Event $event): void
    {
        $storage = $this->getContainer()->get('memoryStorage');
        $pending = $storage->get(self::PENDING_SYNC_KEY);
        if (!is_array($pending) || $pending === []) {
            return;
        }
        $storage->delete(self::PENDING_SYNC_KEY);

        $actions = new TransitionAction($this->getContainer());
        $refreshAll = isset($pending['all']);
        unset($pending['all']);
        foreach (array_keys($pending) as $workflowId) {
            $actions->syncWorkflow((string) $workflowId);
        }
        if ($refreshAll) {
            $actions->refreshAll();
        }
    }

    public function afterRemove(Event $event): void
    {
        $entity = $event->getArgument('entity');
        if (!in_array($entity->getEntityType(), self::DEFINITION_SCOPES, true)) {
            return;
        }
        $storage = $this->getContainer()->get('memoryStorage');
        $storage->set(self::PENDING_SYNC_KEY, ['all' => true]);
        $this->afterSave($event);
    }

    private function queueWorkflowSync(string $entityType, OrmEntity $entity): void
    {
        $workflowId = $entityType === 'Workflow' ? (string) $entity->get('id') : (string) $entity->get('workflowId');
        if ($workflowId === '' && $entityType === 'WorkflowTransitionRule') {
            $transition = $this->getEntityManager()->getRepository('WorkflowTransition')->get($entity->get('transitionId'));
            $workflowId = $transition === null ? '' : (string) $transition->get('workflowId');
        }
        if ($workflowId === '') {
            return;
        }

        $storage = $this->getContainer()->get('memoryStorage');
        $pending = $storage->get(self::PENDING_SYNC_KEY);
        if (!is_array($pending)) {
            $pending = [];
        }
        $pending[$workflowId] = true;
        $storage->set(self::PENDING_SYNC_KEY, $pending);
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
