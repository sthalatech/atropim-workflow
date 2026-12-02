<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Workflow\Core\TransitionAction;

/**
 * Stage roles become workflow settings instead of NPD stage codes in the engine:
 * Hold Stage / Restart Stage / Drop Stage. The NPD Product Flow gets onHold / idea / dropped (unless already set).
 */
class V1Dot1Dot21 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-02 12:00:00');
    }

    public function up(): void
    {
        $pdo = $this->getPDO();
        foreach (['hold_stage', 'restart_stage', 'drop_stage'] as $column) {
            $pdo->exec("ALTER TABLE workflow ADD COLUMN IF NOT EXISTS $column VARCHAR(255) DEFAULT NULL");
        }

        $workflow = $pdo->query("SELECT * FROM workflow WHERE name = 'NPD Product Flow' AND deleted = false LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if (!$workflow) {
            return;
        }
        $workflowId = (string) $workflow['id'];
        $pdo->prepare(
            "UPDATE workflow SET hold_stage = COALESCE(NULLIF(hold_stage, ''), 'onHold'),
                                 restart_stage = COALESCE(NULLIF(restart_stage, ''), 'idea'),
                                 drop_stage = COALESCE(NULLIF(drop_stage, ''), 'dropped')
             WHERE id = :id"
        )->execute([':id' => $workflowId]);

        $stageIds = [];
        $query = $pdo->prepare('SELECT id, code FROM workflow_stage WHERE workflow_id = :workflow AND deleted = false');
        $query->execute([':workflow' => $workflowId]);
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $stageIds[(string) $row['code']] = (string) $row['id'];
        }

        // regenerate the buttons from the active transitions
        $transitions = $pdo->prepare('SELECT id, from_stage_id, to_stage_id, button_label FROM workflow_transition WHERE workflow_id = :w AND deleted = false AND is_active = true ORDER BY sort_order');
        $transitions->execute([':w' => $workflowId]);
        $codeById = array_flip($stageIds);
        $paths = [];
        foreach ($transitions->fetchAll(\PDO::FETCH_ASSOC) as $t) {
            $from = $codeById[(string) $t['from_stage_id']] ?? '';
            $to = $codeById[(string) $t['to_stage_id']] ?? '';
            if ($from === '' || $to === '') {
                continue;
            }
            $label = trim((string) ($t['button_label'] ?? ''));
            $paths[(string) $t['id']] = ['from' => $from, 'to' => $to, 'label' => $label !== '' ? $label : 'Move to ' . $to];
        }
        TransitionAction::seed($pdo, $workflowId, (string) $workflow['entity_type'], (string) $workflow['stage_field'], (string) ($workflow['resume_stage_field'] ?? ''), $paths);

        $this->rebuild();
    }
}
