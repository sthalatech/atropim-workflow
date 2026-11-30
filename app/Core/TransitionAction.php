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
        /** @var Entity $entity */
        $entity = $event->getArgument('entity');
        if ($entity->getEntityType() !== 'Action') {
            return;
        }
        if ((string) $entity->get('type') === self::TYPE || self::isGeneratedAction($entity, true)) {
            throw new BadRequest('Reserved action type.');
        }
    }

    public function beforeRemove(Event $event): void
    {
        /** @var Entity $entity */
        $entity = $event->getArgument('entity');
        if ($entity->getEntityType() === 'Action' && self::isGeneratedAction($entity, true)) {
            throw new BadRequest('Reserved action type.');
        }
    }

    private static function isGeneratedAction(Entity $entity, bool $includeFetched): bool
    {
        if ((string) $entity->get('type') === self::TYPE) {
            return true;
        }
        if (!$includeFetched) {
            return false;
        }
        return (string) $entity->getFetched('type') === self::TYPE;
    }

    /**
     * Rebuilds actions for all workflows, including removal of actions whose workflow was deleted or disabled.
     */
    public function refreshAll(): void
    {
        $pdo = $this->container->get('pdo');
        $workflows = $pdo->query('SELECT id, is_active FROM workflow WHERE deleted = false')->fetchAll(\PDO::FETCH_ASSOC);
        $activeIds = [];
        foreach ($workflows as $workflow) {
            $id = (string) $workflow['id'];
            if (filter_var($workflow['is_active'], FILTER_VALIDATE_BOOL)) {
                $activeIds[] = $id;
                $this->syncWorkflow($id);
            } else {
                $this->disableWorkflowActions($id);
            }
        }

        // Read with a fresh PDO statement after syncWorkflow has replaced generated rows.
        $actions = $pdo->prepare('SELECT id, data FROM action WHERE type = :type AND is_active = true AND deleted = false');
        $actions->execute([':type' => self::TYPE]);
        foreach ($actions->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $data = self::decode($row['data'], true);
            if (!in_array((string) ($data['workflowId'] ?? ''), $activeIds, true)) {
                $this->deactivateAction((string) $row['id']);
            }
        }
        $this->container->get('dataManager')->clearCache(true);
    }

    /**
     * SQL-based seeding is deliberately independent of ORM listeners; migrations and normal
     * configuration edits both use this method, so generated records cannot be created by users.
     *
     * @param array<string, array{from:string,to:string,label:string}> $paths
     */
    public static function seed(\PDO $pdo, string $workflowId, string $entityType, string $stageField, string $resumeField, array $paths): void
    {
        $select = $pdo->prepare("SELECT id FROM action WHERE type = :type AND data LIKE :workflow");
        $select->execute([':type' => self::TYPE, ':workflow' => '%' . $workflowId . '%']);
        $disable = $pdo->prepare('UPDATE action SET is_active = false WHERE id = :id');
        foreach ($select->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $disable->execute([':id' => $id]);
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

    /**
     * Rebuilds generated actions from active transitions. Editing a workflow definition
     * calls this after the definition is saved, so labels and stage changes take effect.
     */
    public function syncWorkflow(string $workflowId): void
    {
        $pdo = $this->container->get('pdo');
        $dataManager = $this->container->get('dataManager');
        $workflow = $pdo->prepare('SELECT * FROM workflow WHERE id = :id AND deleted = false');
        $workflow->execute([':id' => $workflowId]);
        $row = $workflow->fetch(\PDO::FETCH_ASSOC);
        if (!$row || !filter_var($row['is_active'], FILTER_VALIDATE_BOOL)) {
            $this->disableWorkflowActions($workflowId);
            $dataManager->clearCache(true);
            return;
        }

        $entityType = (string) $row['entity_type'];
        $stageField = (string) $row['stage_field'];
        if ($entityType === '' || $stageField === '') {
            $this->disableWorkflowActions($workflowId);
            $dataManager->clearCache(true);
            return;
        }

        $stageQuery = $pdo->prepare('SELECT id, code FROM workflow_stage WHERE workflow_id = :workflow AND deleted = false');
        $stageQuery->execute([':workflow' => $workflowId]);
        $stages = [];
        foreach ($stageQuery->fetchAll(\PDO::FETCH_ASSOC) as $stage) {
            $stages[(string) $stage['id']] = (string) $stage['code'];
        }

        $transitionQuery = $pdo->prepare(
            'SELECT * FROM workflow_transition WHERE workflow_id = :workflow AND deleted = false AND is_active = true ORDER BY sort_order'
        );
        $transitionQuery->execute([':workflow' => $workflowId]);
        $paths = [];
        foreach ($transitionQuery->fetchAll(\PDO::FETCH_ASSOC) as $transition) {
            $from = $stages[(string) $transition['from_stage_id']] ?? '';
            $to = $stages[(string) $transition['to_stage_id']] ?? '';
            if ($from === '' || $to === '') {
                continue;
            }
            $label = trim((string) ($transition['button_label'] ?? ''));
            if ($label === '') {
                $label = self::defaultLabel($from, $to);
            }
            $paths[(string) $transition['id']] = ['from' => $from, 'to' => $to, 'label' => $label];
        }

        self::seed($pdo, $workflowId, $entityType, $stageField, (string) ($row['resume_stage_field'] ?? ''), $paths);
        $dataManager->clearCache(true);
    }

    private function disableWorkflowActions(string $workflowId): void
    {
        $pdo = $this->container->get('pdo');
        $statement = $pdo->prepare('UPDATE action SET is_active = false WHERE type = :type AND data LIKE :workflow');
        $statement->execute([':type' => self::TYPE, ':workflow' => '%' . $workflowId . '%']);
    }

    private function deactivateAction(string $id): void
    {
        $statement = $this->container->get('pdo')->prepare('UPDATE action SET is_active = false WHERE id = :id');
        $statement->execute([':id' => $id]);
    }

    private static function defaultLabel(string $from, string $to): string
    {
        return match ($to) {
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

    /** @return mixed */
    private static function decode(mixed $raw, bool $assoc)
    {
        return is_string($raw) ? json_decode($raw, $assoc) : json_decode(json_encode($raw), $assoc);
    }

    /**
     * Ensures a cached/stale action cannot be used after its transition or workflow is disabled.
     * The ordinary record save still rechecks all workflow guards.
     */
    /** @param array<string, mixed> $data */
    private function isTransitionEnabled(array $data): bool
    {
        $workflowId = (string) ($data['workflowId'] ?? '');
        $transitionId = (string) ($data['transitionId'] ?? '');
        if ($workflowId === '' || $transitionId === '') {
            return false;
        }

        $pdo = $this->container->get('pdo');
        $statement = $pdo->prepare(
            'SELECT 1 FROM workflow_transition t JOIN workflow w ON w.id = t.workflow_id '
            . 'WHERE t.id = :transition AND t.workflow_id = :workflow AND t.deleted = false AND t.is_active = true '
            . 'AND w.deleted = false AND w.is_active = true'
        );
        $statement->execute([':transition' => $transitionId, ':workflow' => $workflowId]);
        return $statement->fetchColumn() !== false;
    }


    /** @return array<string, mixed> */
    public function transition(string $id, string $entityId): array
    {
        $pdo = $this->container->get('pdo');
        $statement = $pdo->prepare(
            'SELECT * FROM action WHERE id = :id AND type = :type AND is_active = true AND deleted = false'
        );
        $statement->execute([':id' => $id, ':type' => self::TYPE]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \Atro\Core\Exceptions\NotFound();
        }
        $data = self::decode($row['data'], true);
        if (!is_array($data) || !$this->isTransitionEnabled($data)) {
            throw new \Atro\Core\Exceptions\NotFound();
        }

        $entityType = (string) $row['source_entity'];
        if (!$this->container->get('acl')->check($entityType, 'edit')) {
            throw new \Atro\Core\Exceptions\Forbidden();
        }

        $em = $this->container->get('entityManager');
        $source = $em->getRepository($entityType)->get($entityId);
        if ($source === null) {
            throw new \Atro\Core\Exceptions\NotFound();
        }

        $conditions = self::decode($row['conditions'], true);
        if (!is_array($conditions) || Condition::isCheck(Condition::prepare($source, $conditions)) !== true) {
            throw new BadRequest('This transition is not available for the current stage.');
        }

        $stageField = (string) ($data['stageField'] ?? '');
        $toStage = (string) ($data['toStage'] ?? '');
        if ($stageField === '' || $toStage === '') {
            throw new BadRequest('Invalid transition action.');
        }

        $input = (object) [$stageField => $toStage];
        $service = $this->container->get('serviceFactory')->create($entityType);
        $service->updateEntity($entityId, $input);

        return ['success' => true, 'message' => (string) $row['name']];
    }
}
