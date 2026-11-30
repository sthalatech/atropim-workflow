<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Atro\Core\Utils\IdGenerator;
use Doctrine\DBAL\Schema\Schema as DoctrineSchema;

class V1Dot1Dot0 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-30 02:30:00');
    }

    public function up(): void
    {
        $from = $this->getCurrentSchema();
        $to = clone $from;
        if (!$to->hasTable('workflow')) {
            $this->table($to, 'workflow')->setPrimaryKey(['id']);
        }
        if (!$to->hasTable('workflow_stage')) {
            $this->table($to, 'workflow_stage')->setPrimaryKey(['id']);
        }
        if (!$to->hasTable('workflow_transition')) {
            $this->table($to, 'workflow_transition')->setPrimaryKey(['id']);
        }
        if (!$to->hasTable('workflow_transition_rule')) {
            $this->table($to, 'workflow_transition_rule')->setPrimaryKey(['id']);
        }
        foreach ($this->schemasDiffToSql($from, $to) as $sql) {
            $this->getPDO()->exec($sql);
        }

        $this->seedNpdWorkflow();
    }

    private function table(DoctrineSchema $schema, string $name): \Doctrine\DBAL\Schema\Table
    {
        $table = $schema->createTable($name);
        $table->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);
        $table->addColumn('name', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('description', 'text', ['notnull' => false, 'default' => null]);
        $table->addColumn('deleted', 'boolean', ['notnull' => false, 'default' => false]);
        $table->addColumn('created_at', 'datetime', ['notnull' => false, 'default' => null]);
        $table->addColumn('modified_at', 'datetime', ['notnull' => false, 'default' => null]);
        $table->addColumn('created_by_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addColumn('modified_by_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);

        match ($name) {
            'workflow' => $this->workflowColumns($table),
            'workflow_stage' => $this->stageColumns($table),
            'workflow_transition' => $this->transitionColumns($table),
            'workflow_transition_rule' => $this->ruleColumns($table),
        };

        return $table;
    }

    private function workflowColumns(\Doctrine\DBAL\Schema\Table $table): void
    {
        $table->addColumn('entity_type', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('stage_field', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('is_active', 'boolean', ['notnull' => false, 'default' => true]);
        $table->addColumn('sort_order', 'integer', ['notnull' => false, 'default' => 0]);
        $table->addIndex(['deleted', 'entity_type', 'is_active'], 'IDX_WORKFLOW_ENTITY');
    }

    private function stageColumns(\Doctrine\DBAL\Schema\Table $table): void
    {
        $table->addColumn('code', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('workflow_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addColumn('sort_order', 'integer', ['notnull' => false, 'default' => 0]);
        $table->addColumn('is_initial', 'boolean', ['notnull' => false, 'default' => false]);
        $table->addColumn('is_final', 'boolean', ['notnull' => false, 'default' => false]);
        $table->addIndex(['deleted', 'workflow_id', 'code'], 'IDX_WORKFLOW_STAGE_CODE');
    }

    private function transitionColumns(\Doctrine\DBAL\Schema\Table $table): void
    {
        $table->addColumn('workflow_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addColumn('from_stage_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addColumn('to_stage_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addColumn('is_active', 'boolean', ['notnull' => false, 'default' => true]);
        $table->addColumn('sort_order', 'integer', ['notnull' => false, 'default' => 0]);
        $table->addIndex(['deleted', 'workflow_id', 'is_active'], 'IDX_WORKFLOW_TRANSITION');
    }

    private function ruleColumns(\Doctrine\DBAL\Schema\Table $table): void
    {
        $table->addColumn('transition_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addColumn('type', 'string', ['length' => 32, 'notnull' => false, 'default' => null]);
        $table->addColumn('fields', 'text', ['notnull' => false, 'default' => null]);
        $table->addColumn('message', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('is_active', 'boolean', ['notnull' => false, 'default' => true]);
        $table->addColumn('sort_order', 'integer', ['notnull' => false, 'default' => 0]);
        $table->addIndex(['deleted', 'transition_id', 'is_active'], 'IDX_WORKFLOW_RULE_TRANSITION');
    }

    private function seedNpdWorkflow(): void
    {
        $pdo = $this->getPDO();
        $count = (int) $pdo->query("SELECT COUNT(*) FROM workflow WHERE name = 'NPD Product Flow' AND deleted = false")->fetchColumn();
        if ($count > 0) {
            return;
        }

        $workflowId = IdGenerator::sortableId();
        $this->insert('workflow', [
            'id' => $workflowId,
            'name' => 'NPD Product Flow',
            'description' => 'Standard NPD stage flow for Product.',
            'entity_type' => 'Product',
            'stage_field' => 'npdStage',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $stages = [
            'idea' => ['Idea', true, false],
            'shortlisted' => ['Shortlisted', false, false],
            'inDevelopment' => ['In development', false, false],
            'specsFrozen' => ['Specs frozen', false, false],
            'launchApproved' => ['Launch approved', false, false],
            'handedOver' => ['Handed over', false, false],
            'postLaunchReview' => ['Post-launch review', false, false],
            'onHold' => ['On hold', false, false],
            'dropped' => ['Dropped', false, true],
        ];
        $stageIds = [];
        $sort = 0;
        foreach ($stages as $code => [$name, $initial, $final]) {
            $stageIds[$code] = IdGenerator::sortableId();
            $this->insert('workflow_stage', [
                'id' => $stageIds[$code],
                'name' => $name,
                'code' => $code,
                'workflow_id' => $workflowId,
                'sort_order' => $sort++,
                'is_initial' => $initial,
                'is_final' => $final,
            ]);
        }

        $paths = [
            // Common seven-stage flow. Gates apply to the stage being entered.
            ['idea', 'shortlisted', ['npdYear', 'npdOwner', 'npdTargetMrp', 'npdTargetCost', 'npdRevenueEstimate'], 'Complete the business case before shortlisting.'],
            ['shortlisted', 'inDevelopment', [], ''],
            ['inDevelopment', 'specsFrozen', ['npdFinalCost', 'npdFinalMrp', 'npdFinalMargin', 'npdMoq', 'npdLeadTimeDays', 'npdApprovedBy', 'npdApprovedAt'], 'Freeze specifications, costing and category-head approval before setting Specs frozen.'],
            ['specsFrozen', 'launchApproved', ['npdDescription', 'npdClaims', 'npdFirstBuyQuantity', 'npdAnnualProjection', 'npdApprovedBy', 'npdApprovedAt'], 'Complete the signed launch template and Business GC approval before Launch approved.'],
            ['launchApproved', 'handedOver', ['npdSku', 'npdBarcode', 'npdOdooItemCreated', 'npdHandoverDate'], 'Complete procurement and inventory handover fields.'],
            ['handedOver', 'postLaunchReview', [], ''],

            // The document permits on hold or dropped from any stage, with a reason.
            ['idea', 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'],
            ['shortlisted', 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'],
            ['inDevelopment', 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'],
            ['specsFrozen', 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'],
            ['launchApproved', 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'],
            ['handedOver', 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'],
            ['postLaunchReview', 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'],
            ['idea', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],
            ['shortlisted', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],
            ['inDevelopment', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],
            ['specsFrozen', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],
            ['launchApproved', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],
            ['handedOver', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],
            ['postLaunchReview', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],
            ['onHold', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'],

            // Completing the 90-day review requires actuals, a decision and a reviewer.
            ['postLaunchReview', 'postLaunchReview', ['npdActualSales', 'npdActualMargin', 'npdReturns', 'npdReviewDecision', 'npdReviewer'], 'Record actuals, returns, review decision and reviewer.'],
        ];

        $sort = 0;
        foreach ($paths as [$from, $to, $required, $message]) {
            $transitionId = IdGenerator::sortableId();
            $this->insert('workflow_transition', [
                'id' => $transitionId,
                'name' => $stages[$from][0] . ' → ' . $stages[$to][0],
                'workflow_id' => $workflowId,
                'from_stage_id' => $stageIds[$from],
                'to_stage_id' => $stageIds[$to],
                'is_active' => true,
                'sort_order' => $sort++,
            ]);
            if ($required === []) {
                continue;
            }
            $this->insert('workflow_transition_rule', [
                'id' => IdGenerator::sortableId(),
                'name' => 'Required fields',
                'transition_id' => $transitionId,
                'type' => 'requireFields',
                'fields' => json_encode($required, JSON_THROW_ON_ERROR),
                'message' => $message,
                'is_active' => true,
                'sort_order' => 0,
            ]);
        }
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): void
    {
        $columns = array_keys($values);
        $quoted = array_map(fn (string $c): string => $this->getDbal()->quoteIdentifier($c), $columns);
        $statement = $this->getPDO()->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->getDbal()->quoteIdentifier($table),
            implode(', ', $quoted),
            implode(', ', array_map(fn (string $c): string => ':' . $c, $columns))
        ));
        foreach ($values as $column => $value) {
            $statement->bindValue(':' . $column, $value, is_bool($value) ? \PDO::PARAM_BOOL : \PDO::PARAM_STR);
        }
        $statement->execute();
    }
}
