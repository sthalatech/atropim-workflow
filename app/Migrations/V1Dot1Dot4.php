<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;

class V1Dot1Dot4 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-30 04:55:00');
    }

    public function up(): void
    {
        $schema = $this->getCurrentSchema();
        if (!$schema->hasTable('workflow')) {
            return;
        }

        $table = $schema->getTable('workflow');
        if (!$table->hasColumn('resume_stage_field')) {
            $this->getPDO()->exec('ALTER TABLE workflow ADD COLUMN resume_stage_field VARCHAR(255) DEFAULT NULL');
        }
        $this->getPDO()->exec("UPDATE workflow SET resume_stage_field = 'npdStageBeforeHold' WHERE name = 'NPD Product Flow' AND deleted = false");
    }
}
