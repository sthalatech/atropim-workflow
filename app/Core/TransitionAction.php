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
        if ((string) $entity->get('type') === self::TYPE || (string) $entity->getFetched('type') === self::TYPE) {
            throw new BadRequest('Reserved action type.');
        }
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

        $roles = self::stageRoles($pdo, $workflowId);
        foreach ($paths as $transitionId => $path) {
            $conditions = [['type' => 'equals', 'attribute' => $stageField, 'value' => $path['from']]];
            // leaving the hold stage: the "resume" button for stage X only shows when X is the saved pre-hold stage
            if ($roles['hold'] !== '' && $path['from'] === $roles['hold'] && $resumeField !== ''
                && !in_array($path['to'], array_filter([$roles['restart'], $roles['drop']]), true)) {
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

        $stageQuery = $pdo->prepare('SELECT id, code, name FROM workflow_stage WHERE workflow_id = :workflow AND deleted = false');
        $stageQuery->execute([':workflow' => $workflowId]);
        $stages = [];
        $names = [];
        foreach ($stageQuery->fetchAll(\PDO::FETCH_ASSOC) as $stage) {
            $stages[(string) $stage['id']] = (string) $stage['code'];
            $names[(string) $stage['code']] = (string) ($stage['name'] ?: $stage['code']);
        }
        $roles = self::stageRoles($pdo, $workflowId);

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
                $label = self::defaultLabel($from, $to, $roles, $names);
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

    /**
     * Hold / restart / drop stage codes of a workflow ('' = not used). Reads the columns only if they exist,
     * so migrations older than 1.1.21 (which seed before the columns are added) still work.
     *
     * @return array{hold:string,restart:string,drop:string}
     */
    public static function stageRoles(\PDO $pdo, string $workflowId): array
    {
        $roles = ['hold' => '', 'restart' => '', 'drop' => ''];
        $columnQuery = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_name = 'workflow' AND column_name IN ('hold_stage', 'restart_stage', 'drop_stage')");
        $columnQuery->execute();
        $columns = $columnQuery->fetchAll(\PDO::FETCH_COLUMN);
        if (count($columns) < 3) {
            return $roles;
        }
        $query = $pdo->prepare('SELECT hold_stage, restart_stage, drop_stage FROM workflow WHERE id = :id');
        $query->execute([':id' => $workflowId]);
        $row = $query->fetch(\PDO::FETCH_ASSOC) ?: [];

        return [
            'hold' => trim((string) ($row['hold_stage'] ?? '')),
            'restart' => trim((string) ($row['restart_stage'] ?? '')),
            'drop' => trim((string) ($row['drop_stage'] ?? '')),
        ];
    }

    /**
     * Label for a transition without a Button Label. Generic: uses the workflow's stage roles and stage names.
     *
     * @param array{hold:string,restart:string,drop:string} $roles
     * @param array<string, string> $names stage code => stage name
     */
    private static function defaultLabel(string $from, string $to, array $roles, array $names): string
    {
        $name = $names[$to] ?? $to;
        return match (true) {
            $from === $to => 'Complete ' . $name,
            $roles['hold'] !== '' && $to === $roles['hold'] => 'Put on hold',
            $roles['drop'] !== '' && $to === $roles['drop'] => 'Drop',
            $roles['hold'] !== '' && $from === $roles['hold'] && $to !== $roles['restart'] => 'Resume',
            $roles['restart'] !== '' && $to === $roles['restart'] && in_array($from, [$roles['hold'], $roles['drop']], true) => 'Restart at ' . $name,
            default => 'Move to ' . $name,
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

        $this->assertRequiredFields($entityType, $source, (string) ($data['transitionId'] ?? ''), $stageField, $toStage);

        if ((string) $source->get($stageField) === $toStage) {
            // same-stage transition: the save would change nothing and the state machine skips it,
            // so apply the transition's setFields rules (e.g. review completed on/by) here
            $this->applySameStage($entityType, $entityId, (string) ($data['transitionId'] ?? ''));
            return ['success' => true, 'message' => (string) $row['name']];
        }

        $input = (object) [$stageField => $toStage];
        $service = $this->container->get('serviceFactory')->create($entityType);
        try {
            $service->updateEntity($entityId, $input);
        } catch (\Atro\Core\Exceptions\NotModified $e) {
            // same-stage transitions (e.g. "Complete review") change nothing; their checks already passed above
            if ((string) $source->get($stageField) !== $toStage) {
                throw $e;
            }
        }

        return ['success' => true, 'message' => (string) $row['name']];
    }

    /**
     * Checks the transition's requireFields rules before saving, so the user gets the rule's message plus
     * every missing field by its label, instead of core's first raw "'npdOwnerId' is required".
     * The record save still enforces the same rules (StateMachine), this only improves the message.
     */
    private function applySameStage(string $entityType, string $entityId, string $transitionId): void
    {
        $em = $this->container->get('entityManager');
        $rules = [];
        foreach ($em->getRepository('WorkflowTransitionRule')
            ->where(['transitionId' => $transitionId, 'isActive' => true, 'type' => 'setFields'])
            ->order('sortOrder', 'ASC')->find() as $rule) {
            $rules[] = ['type' => 'setFields', 'fields' => self::decode($rule->get('fields'), true) ?: [], 'message' => ''];
        }
        if (empty($rules)) {
            return;
        }
        $entity = $em->getEntity($entityType, $entityId);
        $user = $this->container->get('user');
        (new StateMachine(
            fn (string $field): mixed => $entity->get($field),
            fn (string $field, mixed $value): mixed => $entity->set($field, $value),
            fn (string $field): mixed => $entity->getFetched($field),
            $user && !empty($user->id) ? (string) $user->id : null
        ))->runRules($rules);
        $em->saveEntity($entity);
    }

    private function assertRequiredFields(string $entityType, Entity $entity, string $transitionId, string $stageField, string $toStage): void
    {
        $em = $this->container->get('entityManager');
        if (method_exists($em, 'getAttributeFieldConverter')) {
            $em->getAttributeFieldConverter()->putAttributesToEntity($entity);
        }
        $isEmpty = fn ($value): bool => $value === null || $value === '' || $value === [];
        $valueOf = fn (string $name) => $entity->has($name) || $entity->hasAttribute($name) ? $entity->get($name) : null;

        $missing = []; // field name => true, in rule order
        if ($transitionId !== '') {
            $rules = $em->getRepository('WorkflowTransitionRule')
                ->where(['transitionId' => $transitionId, 'isActive' => true, 'type' => 'requireFields'])
                ->order('sortOrder', 'ASC')
                ->find();
            foreach ($rules as $rule) {
                foreach (self::decode($rule->get('fields'), true) ?: [] as $name) {
                    if ($isEmpty($valueOf((string) $name))) {
                        $missing[(string) $name] = true;
                    }
                }
            }
        }

        // Fields whose own conditional "required" becomes true in the target stage (core would otherwise reject
        // the save with a raw "'xId' is required"); evaluated on the entity as it will be after the transition.
        $previousStage = $entity->get($stageField);
        $entity->set($stageField, $toStage);
        try {
            $fieldDefs = array_merge($this->container->get('metadata')->get(['entityDefs', $entityType, 'fields'], []), $entity->entityDefs['fields'] ?? []);
            foreach ($fieldDefs as $field => $defs) {
                $group = $defs['conditionalProperties']['required']['conditionGroup'] ?? null;
                if (empty($group) || !empty($defs['required'])) {
                    continue;
                }
                $name = in_array($defs['type'] ?? '', ['link', 'file'], true) ? $field . 'Id' : $field;
                try {
                    $required = Condition::isCheck(Condition::prepare($entity, $group)) === true;
                } catch (\Throwable $e) {
                    continue;
                }
                if ($required && $isEmpty($valueOf($name))) {
                    $missing[$name] = true;
                }
            }
        } finally {
            $entity->set($stageField, $previousStage);
        }

        if (empty($missing)) {
            return;
        }

        // Group the missing fields by where the user finds them on the form: the detail-layout panel for
        // entity fields, "<attribute panel> section › <attribute group>" for attribute fields. Labels come from the same
        // metadata the form renders, so the message cannot drift from the form.
        $language = $this->container->get('language');
        $panels = $this->panelOfFields($entityType);
        // panel => [order, [group => [order, labels]]]; group '' = the panel's own fields
        $byPanel = [];
        foreach (array_keys($missing) as $name) {
            $field = preg_replace('/Id$/', '', $name);
            $defs = $entity->entityDefs['fields'][$name] ?? $entity->entityDefs['fields'][$field] ?? [];
            $label = $defs['label'] ?? null;
            if (empty($label)) {
                $translated = $language->translate($field, 'fields', $entityType);
                $label = $translated !== $field ? $translated : $name;
            }
            if (!empty($defs['attributeId'])) {
                // attribute panel (e.g. "NPD", shown merged with the NPD layout panel), then attribute group
                $panel = $this->attributePanelName($entity, $name, $defs);
                $panelOrder = $this->layoutPositionOfLabel($panels, $panel) ?? 1000;
                $group = (string) ($defs['attributeGroup']['name'] ?? 'Other');
                $groupOrder = 1 + (int) ($defs['attributeGroup']['sortOrder'] ?? 999999);
            } else {
                [$panel, $panelOrder] = $panels[$field] ?? $panels[$name] ?? ['Details', 999];
                $group = '';
                $groupOrder = 0;
            }
            $byPanel[$panel][0] = $panelOrder;
            $byPanel[$panel][1][$group][0] = $groupOrder;
            $byPanel[$panel][1][$group][1][] = (string) $label;
        }

        // same order as on the form: panels by position, the panel's own fields first, then groups by sort order
        uasort($byPanel, fn ($a, $b) => $a[0] <=> $b[0]);
        $sentences = [];
        foreach ($byPanel as $panel => [, $groups]) {
            uasort($groups, fn ($a, $b) => $a[0] <=> $b[0]);
            $parts = [];
            foreach ($groups as $group => [, $labels]) {
                $parts[] = ($group === '' ? '' : $group . ': ') . implode(', ', $labels);
            }
            $sentences[] = sprintf('Fill in the %s section — %s.', $panel, implode('; ', $parts));
        }
        $stageLabel = $language->translateOption($toStage, $stageField, $entityType) ?: $toStage;
        $verb = (string) $previousStage === $toStage ? 'Cannot complete' : 'Cannot move to';
        throw new BadRequest(sprintf('%s %s. %s', $verb, $stageLabel, implode(' ', $sentences)));
    }

    private function attributePanelName($entity, string $name, array $defs): string
    {
        $panelId = $defs['attributePanelId'] ?? null;
        if (empty($panelId) && !empty($defs['attributeId'])) {
            try {
                $attribute = $this->container->get('entityManager')->getEntity('Attribute', $defs['attributeId']);
                $panelId = $attribute ? $attribute->get('attributePanelId') : null;
            } catch (\Throwable $e) {
                $panelId = null;
            }
        }
        if (!empty($panelId)) {
            try {
                $panel = $this->container->get('entityManager')->getEntity('AttributePanel', $panelId);
                if ($panel && (string) $panel->get('name') !== '') {
                    return (string) $panel->get('name');
                }
            } catch (\Throwable $e) {
            }
        }
        return 'Attributes';
    }

    /** Position of the layout panel with this label, if any (an attribute panel merged into it shows there). */
    private function layoutPositionOfLabel(array $panels, string $label): ?int
    {
        foreach ($panels as [$panelLabel, $position]) {
            if ($panelLabel === $label) {
                return $position;
            }
        }
        return null;
    }

    /** @return array<string, array{0:string,1:int}> field name => [translated panel label, panel position] */
    private function panelOfFields(string $entityType): array
    {
        $result = [];
        try {
            $layout = $this->container->get('layoutManager')->get($entityType, 'detail')['layout'] ?? [];
        } catch (\Throwable $e) {
            return $result;
        }
        $language = $this->container->get('language');
        foreach (array_values($layout) as $position => $panel) {
            $label = (string) ($panel['label'] ?? '');
            $label = $label !== '' ? $language->translate($label, 'labels', $entityType) : 'Details';
            foreach ($panel['rows'] ?? [] as $row) {
                foreach ((array) $row as $cell) {
                    if (is_array($cell) && !empty($cell['name'])) {
                        $result[(string) $cell['name']] ??= [$label, $position];
                    }
                }
            }
        }
        return $result;
    }
}
