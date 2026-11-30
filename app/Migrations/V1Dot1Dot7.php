<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;
use Atro\Core\Utils\IdGenerator;

class V1Dot1Dot7 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-30 05:00:00');
    }

    public function up(): void
    {
        $pdo = $this->getPDO();
        $workflow = $pdo->query("SELECT id FROM workflow WHERE name = 'NPD Product Flow' AND deleted = false LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if (!$workflow) {
            return;
        }
        $workflowId = (string) $workflow['id'];

        $id = $pdo->quote($workflowId);
        $pdo->exec("UPDATE workflow_transition_rule SET deleted = true WHERE transition_id IN (SELECT id FROM workflow_transition WHERE workflow_id = {$id}) AND deleted = false");
        $pdo->exec("UPDATE workflow_transition SET deleted = true WHERE workflow_id = {$id} AND deleted = false");

        $stages = [];
        foreach ($pdo->query("SELECT id, code, name FROM workflow_stage WHERE workflow_id = " . $pdo->quote($workflowId) . " AND deleted = false") as $row) {
            $stages[(string) $row['code']] = ['id' => (string) $row['id'], 'name' => (string) $row['name']];
        }

        $paths = [
            ['idea', 'shortlisted', ['npdYear', 'npdOwnerId', 'npdTargetMrp', 'npdTargetCost', 'npdRevenueEstimate'], 'Complete the business case before shortlisting.'],
            ['shortlisted', 'inDevelopment', [], ''],
            ['inDevelopment', 'specsFrozen', ['npdFinalCost', 'npdFinalMrp', 'npdFinalMargin', 'npdMoq', 'npdLeadTimeDays', 'npdApprovedById', 'npdApprovedAt'], 'Freeze specifications, costing and category-head approval before setting Specs frozen.'],
            ['specsFrozen', 'launchApproved', ['npdDescription', 'npdClaims', 'npdFirstBuyQuantity', 'npdAnnualProjection', 'npdApprovedById', 'npdApprovedAt'], 'Complete the signed launch template and Business GC approval before Launch approved.'],
            ['launchApproved', 'handedOver', ['npdSku', 'npdBarcode', 'npdOdooItemCreated', 'npdHandoverDate'], 'Complete procurement and inventory handover fields.'],
            ['handedOver', 'postLaunchReview', [], ''],
        ];

        foreach (['idea', 'shortlisted', 'inDevelopment', 'specsFrozen', 'launchApproved', 'handedOver', 'postLaunchReview'] as $from) {
            $paths[] = [$from, 'onHold', ['npdReason'], 'Give a reason before placing the product on hold.'];
            $paths[] = [$from, 'dropped', ['npdReason'], 'Give a reason before dropping the product.'];
        }
        $paths[] = ['onHold', 'dropped', ['npdReason'], 'Give a reason before dropping the product.'];
        $paths[] = ['onHold', 'idea', [], ''];
        $paths[] = ['dropped', 'idea', [], ''];
        $paths[] = ['postLaunchReview', 'postLaunchReview', ['npdActualSales', 'npdActualMargin', 'npdReturns', 'npdReviewDecision', 'npdReviewerId'], 'Record actuals, returns, review decision and reviewer.'];

        $sort = 0;
        foreach ($paths as [$from, $to, $required, $message]) {
            if (!isset($stages[$from], $stages[$to])) {
                continue;
            }
            $transitionId = IdGenerator::sortableId();
            $this->insert('workflow_transition', [
                'id' => $transitionId,
                'name' => $stages[$from]['name'] . ' → ' . $stages[$to]['name'],
                'workflow_id' => $workflowId,
                'from_stage_id' => $stages[$from]['id'],
                'to_stage_id' => $stages[$to]['id'],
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
