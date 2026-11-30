<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Workflow\Core\TransitionAction;

class V1Dot1Dot11 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-30 10:00:00');
    }

    public function up(): void
    {
        $pdo = $this->getPDO();
        $schema = $this->getCurrentSchema();
        if (!$schema->hasTable('workflow_transition') || !$schema->hasTable('action')) {
            return;
        }

        $table = $schema->getTable('workflow_transition');
        if (!$table->hasColumn('button_label')) {
            $pdo->exec('ALTER TABLE workflow_transition ADD COLUMN button_label VARCHAR(255) DEFAULT NULL');
        }

        $workflow = $pdo->query("SELECT * FROM workflow WHERE name = 'NPD Product Flow' AND deleted = false LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if (!$workflow) {
            return;
        }

        $workflowId = (string) $workflow['id'];
        $defaultLabels = [
            'shortlisted' => 'Shortlist',
            'inDevelopment' => 'Start development',
            'specsFrozen' => 'Freeze specs',
            'launchApproved' => 'Approve launch',
            'handedOver' => 'Hand over',
            'postLaunchReview' => 'Start review',
            'onHold' => 'Put on hold',
            'dropped' => 'Drop',
            'idea' => 'Restart idea',
        ];

        $paths = [];
        $query = $pdo->prepare(
            'SELECT t.id, f.code AS from_code, s.code AS to_code FROM workflow_transition t '
            . 'JOIN workflow_stage f ON f.id = t.from_stage_id AND f.deleted = false '
            . 'JOIN workflow_stage s ON s.id = t.to_stage_id AND s.deleted = false '
            . 'WHERE t.workflow_id = :workflow AND t.deleted = false AND t.is_active = true ORDER BY t.sort_order'
        );
        $query->execute([':workflow' => $workflowId]);
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $from = (string) $row['from_code'];
            $to = (string) $row['to_code'];
            $label = $to === 'postLaunchReview' && $from === $to ? 'Complete review' : ($defaultLabels[$to] ?? 'Move to ' . $to);
            $paths[(string) $row['id']] = ['from' => $from, 'to' => $to, 'label' => $label];

            $update = $pdo->prepare('UPDATE workflow_transition SET button_label = :label WHERE id = :id AND button_label IS NULL');
            $update->execute([':label' => $label, ':id' => (string) $row['id']]);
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
