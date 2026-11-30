<?php

declare(strict_types=1);

namespace Workflow\Core;

use Atro\Core\Container;
use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Utils\Condition\Condition;
use Atro\Core\Utils\IdGenerator;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;

/**
 * Keeps one native AtroCore dynamic action per workflow transition.
 * The actions are ordinary data records; only their labels/conditions are managed here.
 */
final class TransitionAction
{
    private const TYPE = 'workflowTransition';

    public function __construct(private readonly Container $container)
    {
    }

    public static function type(): string
    {
        return self::TYPE;
    }

    public function beforeSave(Event $event): void
    {
        /** @var Entity $transition */
        $transition = $event->getArgument('entity');
        if ($transition->getEntityType() === 'Action' && (string) $transition->get('type') === self::TYPE) {
            throw new BadRequest('Reserved action type.');
        }
    }

    public function refreshAll(): void
    {
        $em = $this->container->get('entityManager');
        foreach ($em->getRepository('Workflow')->where(['isActive' => true])->find() as $workflow) {
            $this->syncWorkflow((string) $workflow->get('id'));
        }
    }

    /** @param array<string, array{from:string,to:string,label:string}> $paths */
    public static function seed(\PDO $pdo, string $workflowId, string $entityType, string $stageField, string $resumeField, array $paths): void
    {
        $select = $pdo->prepare("SELECT id FROM action WHERE type = :type AND data LIKE :workflow");
        $select->execute([':type' => self::TYPE, ':workflow' => '%' . $workflowId . '%']);
        foreach ($select->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $pdo->prepare('DELETE FROM action WHERE id = :id')->execute([':id' => $id]);
        }

        foreach ($paths as $transitionId => $path) {
            $conditions = [['type' => 'equals', 'attribute' => $stageField, 'value' => $path['from']]];
            if ($path['from'] === 'onHold' && $resumeField !== '' && $path['to'] !== 'dropped') {
                $conditions[] = ['type' => 'equals', 'attribute' => $resumeField, 'value' => $path['to']];
            }
            $data = [
                'workflowId' => $workflowId,
                'transitionId' => $transitionId,
                'stageField' => $stageField,
                'toStage' => $path['to'],
                'field' => ['updateType' => 'basic'],
                'fieldData' => (object) [$stageField => $path['to']],
                'fieldList' => [$stageField],
            ];
            $insert = $pdo->prepare(
                'INSERT INTO action (id, name, type, source_entity, target_entity, search_entity, conditions_type, conditions, data, usage, display, is_active, in_background, mass_action, hide_text_label, deleted) '
                . 'VALUES (:id, :name, :type, :source, :target, :search, :conditionsType, :conditions, :data, :usage, :display, :active, :background, :mass, :hide, false)'
            );
            foreach ([
                ':id' => IdGenerator::sortableId(),
                ':name' => $path['label'],
                ':type' => self::TYPE,
                ':source' => $entityType,
                ':target' => $entityType,
                ':search' => $entityType,
                ':conditionsType' => 'basic',
                ':conditions' => json_encode($conditions, JSON_THROW_ON_ERROR),
                ':data' => json_encode($data, JSON_THROW_ON_ERROR),
                ':usage' => 'record',
                ':display' => 'single',
                ':active' => true,
                ':background' => false,
                ':mass' => false,
                ':hide' => false,
            ] as $param => $value) {
                $insert->bindValue($param, $value, is_bool($value) ? ParameterType::BOOLEAN : \PDO::PARAM_STR);
            }
            $insert->execute();
        }
    }

    public function syncWorkflow(string $workflowId): void
    {
        $em = $this->container->get('entityManager');
        $workflow = $em->getRepository('Workflow')->get($workflowId);
        if ($workflow === null || !$workflow->get('isActive')) {
            return;
        }

        $entityType = (string) $workflow->get('entityType');
        $stageField = (string) $workflow->get('stageField');
        if ($entityType === '' || $stageField === '') {
            return;
        }

        $stages = [];
        foreach ($em->getRepository('WorkflowStage')->where(['workflowId' => $workflowId])->find() as $stage) {
            $stages[(string) $stage->get('id')] = (string) $stage->get('code');
        }

        $seen = [];
        $repository = $em->getRepository('WorkflowTransition');
        foreach ($repository->where(['workflowId' => $workflowId, 'isActive' => true])->order('sortOrder', 'ASC')->find() as $transition) {
            $from = $stages[(string) $transition->get('fromStageId')] ?? null;
            $to = $stages[(string) $transition->get('toStageId')] ?? null;
            if ($from === null || $to === null || $from === '') {
                continue;
            }

            $label = trim((string) ($transition->get('buttonLabel') ?? ''));
            if ($label === '') {
                $label = match ($to) {
                    'shortlisted' => 'Shortlist',
                    'inDevelopment' => 'Start development',
                    'specsFrozen' => 'Freeze specs',
                    'launchApproved' => 'Approve launch',
                    'handedOver' => 'Hand over',
                    'postLaunchReview' => $from === 'postLaunchReview' ? 'Complete review' : 'Start review',
                    'onHold' => 'Put on hold',
                    'dropped' => 'Drop',
                    default => 'Move to ' . $to,
                };
            }

            $conditions = [['type' => 'equals', 'attribute' => $stageField, 'value' => $from]];
            $resumeField = (string) ($workflow->get('resumeStageField') ?? '');
            if ($from === 'onHold' && $resumeField !== '' && $to !== 'dropped') {
                $conditions[] = ['type' => 'equals', 'attribute' => $resumeField, 'value' => $to];
            }

            $data = [
                'workflowId' => $workflowId,
                'transitionId' => (string) $transition->get('id'),
                'stageField' => $stageField,
                'toStage' => $to,
                'field' => ['updateType' => 'basic'],
                'fieldData' => (object) [$stageField => $to],
                'fieldList' => [$stageField],
            ];

            $action = null;
            foreach ($em->getRepository('Action')->where(['type' => self::TYPE])->find() as $candidate) {
                $candidateData = json_decode((string) $candidate->get('data'), true);
                if (($candidateData['transitionId'] ?? null) === (string) $transition->get('id')) {
                    $action = $candidate;
                    break;
                }
            }
            if ($action === null) {
                $action = $em->getRepository('Action')->get();
                $action->set('id', IdGenerator::sortableId());
            }

            $action->set([
                'name' => $label,
                'type' => self::TYPE,
                'sourceEntity' => $entityType,
                'targetEntity' => $entityType,
                'searchEntity' => $entityType,
                'conditionsType' => 'basic',
                'conditions' => json_encode($conditions, JSON_THROW_ON_ERROR),
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
                'usage' => 'record',
                'display' => 'single',
                'isActive' => true,
                'inBackground' => false,
                'massAction' => false,
                'hideTextLabel' => false,
            ]);
            $em->saveEntity($action);
            $seen[] = (string) $transition->get('id');
        }

        foreach ($em->getRepository('Action')->where(['type' => self::TYPE])->find() as $action) {
            $data = json_decode((string) $action->get('data'), true);
            if (($data['workflowId'] ?? null) !== $workflowId || !in_array((string) ($data['transitionId'] ?? ''), $seen, true)) {
                $em->removeEntity($action);
            }
        }

        $this->container->get('dataManager')->clearCache();
    }

    /** @return array<string, mixed> */
    public function transition(string $id, string $entityId): array
    {
        $em = $this->container->get('entityManager');
        $action = $em->getRepository('Action')->get($id);
        if ($action === null || $action->get('type') !== self::TYPE || !$action->get('isActive')) {
            throw new \Atro\Core\Exceptions\NotFound();
        }

        $entityType = (string) $action->get('sourceEntity');
        if (!$this->container->get('acl')->check($entityType, 'edit')) {
            throw new \Atro\Core\Exceptions\Forbidden();
        }

        $source = $em->getRepository($entityType)->get($entityId);
        if ($source === null) {
            throw new \Atro\Core\Exceptions\NotFound();
        }

        $rawConditions = $action->get('conditions');
        $conditions = is_string($rawConditions) ? json_decode($rawConditions, true) : json_decode(json_encode($rawConditions), true);
        if (!is_array($conditions) || Condition::isCheck(Condition::prepare($source, $conditions)) !== true) {
            throw new BadRequest('This transition is not available for the current stage.');
        }

        $rawData = $action->get('data');
        $data = is_string($rawData) ? json_decode($rawData) : json_decode(json_encode($rawData));
        if (!is_object($data) || !isset($data->stageField, $data->toStage)) {
            throw new BadRequest('Invalid transition action.');
        }

        $stageField = (string) $data->stageField;
        $input = (object) [$stageField => (string) $data->toStage];
        $service = $this->container->get('serviceFactory')->create($entityType);
        $service->updateEntity($entityId, $input);

        return ['success' => true, 'message' => (string) $action->get('name')];
    }
}
