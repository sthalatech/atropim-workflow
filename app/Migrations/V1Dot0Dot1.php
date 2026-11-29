<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;

class V1Dot0Dot1 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-29 18:30:00');
    }

    public function up(): void
    {
        $schema = $this->getCurrentSchema();
        if (!$schema->hasTable('workflow_rule')) {
            return;
        }

        $table = $schema->getTable('workflow_rule');

        $hasCondition = $table->hasColumn('condition_json');
        $hasWhen = $table->hasColumn('when');

        if (!$hasCondition && $hasWhen) {
            $tableName = $this->getDbal()->quoteIdentifier('workflow_rule');
            $from = $this->getDbal()->quoteIdentifier('when');
            $to = $this->getDbal()->quoteIdentifier('condition_json');
            $this->getPDO()->exec("ALTER TABLE {$tableName} RENAME COLUMN {$from} TO {$to}");
            $hasCondition = true;
        }

        if (!$hasCondition) {
            $this->getPDO()->exec('ALTER TABLE workflow_rule ADD COLUMN condition_json TEXT DEFAULT NULL');
        }
    }
}
