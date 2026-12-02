<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Atro\Core\Utils\IdGenerator;
use Workflow\Core\TransitionAction;

/**
 * NPD Product Flow:
 *  - "Resume" from On hold back to the stage saved before the hold (the state machine already supported it;
 *    the button is only shown for the saved stage, via the resume-field condition added by seed()).
 *  - "Complete review" stamps who completed the review and when (NPD fields of atropim-catalog).
 *  - NPD attributes moved to the "NPD" attribute panel (shown in the NPD section): rule messages say
 *    "fill in the NPD section — Owner; NPD Identity: NPD Year" (section named once).
 */
class V1Dot1Dot20 extends Base
{
    private const RESUMABLE = ['shortlisted', 'inDevelopment', 'specsFrozen', 'launchApproved', 'handedOver', 'postLaunchReview'];

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-02 11:00:00');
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
        $query = $pdo->prepare('SELECT id, code FROM workflow_stage WHERE workflow_id = :workflow AND deleted = false');
        $query->execute([':workflow' => $workflowId]);
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $stageIds[(string) $row['code']] = (string) $row['id'];
        }
        if (!isset($stageIds['onHold'])) {
            return;
        }

        $find = $pdo->prepare('SELECT id FROM workflow_transition WHERE workflow_id = :w AND from_stage_id = :f AND to_stage_id = :t AND deleted = false LIMIT 1');
        $insert = $pdo->prepare(
            'INSERT INTO workflow_transition (id, name, workflow_id, from_stage_id, to_stage_id, button_label, is_active, sort_order, deleted) '
            . 'VALUES (:id, :name, :w, :f, :t, :label, true, :sort, false)'
        );
        $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM workflow_transition WHERE workflow_id = ' . $pdo->quote($workflowId))->fetchColumn();
        foreach (self::RESUMABLE as $to) {
            if (!isset($stageIds[$to])) {
                continue;
            }
            $find->execute([':w' => $workflowId, ':f' => $stageIds['onHold'], ':t' => $stageIds[$to]]);
            if ($find->fetchColumn() !== false) {
                continue;
            }
            $insert->execute([
                ':id' => IdGenerator::sortableId(), ':name' => 'On hold → ' . $to . ' (resume)', ':w' => $workflowId,
                ':f' => $stageIds['onHold'], ':t' => $stageIds[$to], ':label' => 'Resume', ':sort' => $sort++,
            ]);
        }

        // Complete review = Post-launch review → Post-launch review
        if (isset($stageIds['postLaunchReview'])) {
            $find->execute([':w' => $workflowId, ':f' => $stageIds['postLaunchReview'], ':t' => $stageIds['postLaunchReview']]);
            $reviewId = $find->fetchColumn();
            if ($reviewId !== false) {
                $has = $pdo->prepare("SELECT COUNT(*) FROM workflow_transition_rule WHERE transition_id = :t AND type = 'setFields' AND deleted = false");
                $has->execute([':t' => $reviewId]);
                if ((int) $has->fetchColumn() === 0) {
                    $pdo->prepare(
                        "INSERT INTO workflow_transition_rule (id, name, transition_id, type, fields, message, is_active, sort_order, deleted)
                         VALUES (:id, 'Record review completion', :t, 'setFields', :fields, '', true, 10, false)"
                    )->execute([
                        ':id' => IdGenerator::sortableId(), ':t' => $reviewId,
                        ':fields' => json_encode(['npdReviewCompletedAt' => '$now', 'npdReviewCompletedById' => '$user']),
                    ]);
                }
            }
        }

        // NPD attributes now sit in the NPD section: name the section once, then its groups
        $rules = $pdo->query("SELECT id, message FROM workflow_transition_rule WHERE deleted = false AND message LIKE '%NPD%'")->fetchAll(\PDO::FETCH_ASSOC);
        $update = $pdo->prepare('UPDATE workflow_transition_rule SET message = :m WHERE id = :id');
        foreach ($rules as $rule) {
            $message = str_replace(
                ['fill in Attributes › NPD ', 'fill in NPD section › NPD ', 'fill in NPD section: ', '; Attributes › NPD ', '; NPD section › NPD '],
                ['fill in the NPD section — NPD ', 'fill in the NPD section — NPD ', 'fill in the NPD section — ', '; NPD ', '; NPD '],
                (string) $rule['message']
            );
            if ($message !== $rule['message']) {
                $update->execute([':m' => $message, ':id' => $rule['id']]);
            }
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
