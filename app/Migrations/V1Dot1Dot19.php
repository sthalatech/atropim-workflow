<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Atro\Core\Utils\IdGenerator;

/**
 * NPD Product Flow: rule messages name the form sections where the fields are (NPD section and the
 * NPD attribute groups from atropim-catalog), instead of process wording such as "Freeze specifications".
 * Only messages still equal to the seeded text are changed; admin-edited messages are left alone.
 * Also adds the Reviewer requirement to Handed over → Post-launch review (atropim-catalog requires a
 * reviewer in that stage, so the transition has to ask for it).
 */
class V1Dot1Dot19 extends Base
{
    public const MESSAGES = [
        'Complete the business case before shortlisting.'
            => 'Before Shortlisted, fill in NPD section: Owner; Attributes › NPD Identity: NPD Year; Attributes › NPD Business Case: Target MRP, Target Cost, Year-1 Revenue Estimate.',
        'Freeze specifications, costing and category-head approval before setting Specs frozen.'
            => 'Before Specs frozen, fill in NPD section: Approved By, Approved On; Attributes › NPD Commercials: Final Cost, Final MRP, Final Margin, Minimum Order Quantity, Lead Time (days).',
        'Complete the signed launch template and Business GC approval before Launch approved.'
            => 'Before Launch approved, fill in NPD section: Approved By, Approved On; Attributes › NPD Commercials: First Buy Quantity; Attributes › NPD Launch: Description, Claims, Annual Projection.',
        'Complete procurement and inventory handover fields.'
            => 'Before Handed over, fill in Attributes › NPD Handover: SKU, Barcode, Odoo Item Created, Handover Date.',
        'Record actuals, returns, review decision and reviewer.'
            => 'To complete the review, fill in NPD section: Reviewer; Attributes › NPD Post-launch Review: Actual Sales, Actual Margin, Returns, Review Decision.',
        'Give a reason before placing the product on hold.'
            => 'Before On hold, fill in NPD section: Reason.',
        'Give a reason before dropping the product.'
            => 'Before Dropped, fill in NPD section: Reason.',
    ];

    public const START_REVIEW_MESSAGE = 'Before Post-launch review, fill in NPD section: Reviewer.';

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-02 10:00:00');
    }

    public function up(): void
    {
        $pdo = $this->getPDO();
        $workflow = $pdo->query("SELECT id FROM workflow WHERE name = 'NPD Product Flow' AND deleted = false LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if (!$workflow) {
            return;
        }
        $workflowId = (string) $workflow['id'];
        $inWorkflow = 'transition_id IN (SELECT id FROM workflow_transition WHERE workflow_id = :wf AND deleted = false)';

        $update = $pdo->prepare("UPDATE workflow_transition_rule SET message = :new WHERE message = :old AND deleted = false AND $inWorkflow");
        foreach (self::MESSAGES as $old => $new) {
            $update->execute([':new' => $new, ':old' => $old, ':wf' => $workflowId]);
        }

        $transition = $pdo->prepare(
            "SELECT t.id FROM workflow_transition t
             JOIN workflow_stage f ON f.id = t.from_stage_id JOIN workflow_stage s ON s.id = t.to_stage_id
             WHERE t.workflow_id = :wf AND t.deleted = false AND f.code = 'handedOver' AND s.code = 'postLaunchReview' LIMIT 1"
        );
        $transition->execute([':wf' => $workflowId]);
        $transitionId = $transition->fetchColumn();
        if ($transitionId === false) {
            return;
        }
        $existing = $pdo->prepare("SELECT COUNT(*) FROM workflow_transition_rule WHERE transition_id = :t AND deleted = false AND type = 'requireFields'");
        $existing->execute([':t' => $transitionId]);
        if ((int) $existing->fetchColumn() === 0) {
            $insert = $pdo->prepare(
                "INSERT INTO workflow_transition_rule (id, name, transition_id, type, fields, message, is_active, sort_order, deleted)
                 VALUES (:id, 'Required fields', :t, 'requireFields', :fields, :message, true, 0, false)"
            );
            $insert->execute([':id' => IdGenerator::sortableId(), ':t' => $transitionId, ':fields' => '["npdReviewerId"]', ':message' => self::START_REVIEW_MESSAGE]);
        }
    }
}
