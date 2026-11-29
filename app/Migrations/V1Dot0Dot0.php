<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Doctrine\DBAL\Schema\Schema as DoctrineSchema;

class V1Dot0Dot0 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-29 16:00:00');
    }

    public function up(): void
    {
        $from = $this->getCurrentSchema();
        $to = clone $from;
        if ($to->hasTable('workflow_rule')) {
            return;
        }

        $this->table($to)->setPrimaryKey(['id']);

        foreach ($this->schemasDiffToSql($from, $to) as $sql) {
            $this->getPDO()->exec($sql);
        }
    }

    private function table(DoctrineSchema $schema): \Doctrine\DBAL\Schema\Table
    {
        $table = $schema->createTable('workflow_rule');
        $table->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);
        $table->addColumn('name', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('description', 'text', ['notnull' => false, 'default' => null]);
        $table->addColumn('is_active', 'boolean', ['notnull' => false, 'default' => false]);
        $table->addColumn('entity_type', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('event', 'string', ['length' => 32, 'notnull' => false, 'default' => null]);
        $table->addColumn('when', 'text', ['notnull' => false, 'default' => null]);
        $table->addColumn('guards', 'text', ['notnull' => false, 'default' => null]);
        $table->addColumn('changes', 'text', ['notnull' => false, 'default' => null]);
        $table->addColumn('sort_order', 'integer', ['notnull' => false, 'default' => null]);
        $table->addColumn('deleted', 'boolean', ['notnull' => false, 'default' => false]);
        $table->addColumn('created_at', 'datetime', ['notnull' => false, 'default' => null]);
        $table->addColumn('modified_at', 'datetime', ['notnull' => false, 'default' => null]);
        $table->addColumn('created_by_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addColumn('modified_by_id', 'string', ['length' => 36, 'notnull' => false, 'default' => null]);
        $table->addIndex(['deleted', 'entity_type', 'is_active'], 'IDX_WORKFLOW_RULE_ENTITY');

        return $table;
    }
}
