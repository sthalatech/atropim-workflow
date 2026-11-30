<?php

declare(strict_types=1);

namespace Workflow\Migrations;

use Atro\Core\Migration\Base;

class V1Dot1Dot10 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-11-30 09:00:00');
    }

    public function up(): void
    {
        foreach (['npdOwner' => 'npdOwnerId', 'npdApprovedBy' => 'npdApprovedById', 'npdReviewer' => 'npdReviewerId'] as $from => $to) {
            $statement = $this->getPDO()->prepare(
                "UPDATE workflow_transition_rule SET fields = REPLACE(fields::text, :from, :to)::jsonb WHERE deleted = false AND fields::text LIKE :pattern"
            );
            $statement->bindValue(':from', '"' . $from . '"');
            $statement->bindValue(':to', '"' . $to . '"');
            $statement->bindValue(':pattern', '%"' . $from . '"%');
            $statement->execute();
        }
    }
}
