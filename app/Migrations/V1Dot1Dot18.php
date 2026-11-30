<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Workflow\Core\TransitionAction;

class V1Dot1Dot18 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-30 13:10:00');
    }

    public function up(): void
    {
        $pdo = $this->getPDO();
        $workflow = $pdo->query("SELECT * FROM workflow WHERE name = 'NPD Product Flow' AND deleted = false LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if (!$workflow) {
            return;
        }
        $workflowId = (string) $workflow['id'];

        $stageIds = [];
        $query = $pdo->prepare("SELECT id, code FROM workflow_stage WHERE workflow_id = :workflow AND deleted = false");
        $query->execute([':workflow' => $workflowId]);
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $stageIds[(string) $row['code']] = (string) $row['id'];
        }
        if (!isset($stageIds['idea'], $stageIds['onHold'], $stageIds['dropped'])) {
            return;
        }

        $sort = (int) $pdo->query(
            'SELECT COALESCE(MAX(sort_order), -1) + 1 FROM workflow_transition WHERE workflow_id = ' . $pdo->quote($workflowId)
        )->fetchColumn();

        $transitionIds = [];
        foreach (['onHold', 'dropped'] as $from) {
            $existing = $pdo->prepare(
                'SELECT id FROM workflow_transition WHERE workflow_id = :workflow AND from_stage_id = :from AND to_stage_id = :to AND deleted = false LIMIT 1'
            );
            $existing->execute([
                ':workflow' => $workflowId,
                ':from' => $stageIds[$from],
                ':to' => $stageIds['idea'],
            ]);
            $id = $existing->fetchColumn();
            if ($id !== false) {
                $transitionIds[$from] = (string) $id;
                continue;
            }

            $id = \Atro\Core\Utils\IdGenerator::sortableId();
            $insert = $pdo->prepare(
                'INSERT INTO workflow_transition (id, name, workflow_id, from_stage_id, to_stage_id, button_label, is_active, sort_order, deleted) '
                . 'VALUES (:id, :name, :workflow, :from, :to, :label, true, :sort, false)'
            );
            $insert->execute([
                ':id' => $id,
                ':name' => ucfirst($from) . ' → Idea',
                ':workflow' => $workflowId,
                ':from' => $stageIds[$from],
                ':to' => $stageIds['idea'],
                ':label' => 'Restart idea',
                ':sort' => $sort++,
            ]);
            $transitionIds[$from] = $id;
        }

        $transitionQuery = $pdo->prepare(
            'SELECT id, from_stage_id, to_stage_id, button_label '
            . 'FROM workflow_transition WHERE workflow_id = :workflow AND deleted = false AND is_active = true '
            . 'ORDER BY sort_order'
        );
        $transitionQuery->execute([':workflow' => $workflowId]);
        $codeById = array_flip($stageIds);
        $paths = [];
        foreach ($transitionQuery->fetchAll(\PDO::FETCH_ASSOC) as $transition) {
            $from = $codeById[(string) $transition['from_stage_id']] ?? '';
            $to = $codeById[(string) $transition['to_stage_id']] ?? '';
            if ($from === '' || $to === '') {
                continue;
            }
            $paths[(string) $transition['id']] = [
                'from' => $from,
                'to' => $to,
                'label' => trim((string) ($transition['button_label'] ?? '')) !== ''
                    ? (string) $transition['button_label']
                    : 'Move to ' . $to,
            ];
        }

        TransitionAction::seed(
            $pdo,
            $workflowId,
            (string) $workflow['entity_type'],
            (string) $workflow['stage_field'],
            (string) ($workflow['resume_stage_field'] ?? ''),
            $paths
        );

        $this->rebuild();
    }
}
