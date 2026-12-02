<?php

declare(strict_types=1);

namespace Workflow\Tests;

use Atro\Core\Exceptions\BadRequest;
use PHPUnit\Framework\TestCase;
use Workflow\Core\StateMachine;

final class StateMachineTest extends TestCase
{
    public function testAllowedTransitionRunsRules(): void
    {
        $values = ['stage' => 'shortlisted', 'owner' => 'alice'];
        $machine = $this->machine($values, 'idea');
        $machine->apply([$this->definition([[
            'fromStage' => 'idea',
            'toStage' => 'shortlisted',
            'rules' => [
                ['type' => 'requireFields', 'fields' => ['owner'], 'message' => 'Owner required'],
                ['type' => 'setFields', 'fields' => ['approved' => '$owner']],
            ],
        ]])]);
        self::assertSame('alice', $values['approved']);
    }

    public function testUndefinedTransitionIsBlocked(): void
    {
        $values = ['stage' => 'handedOver'];
        $this->expectException(BadRequest::class);
        $this->machine($values, 'idea')->apply([$this->definition([[
            'fromStage' => 'idea', 'toStage' => 'shortlisted', 'rules' => [],
        ]])]);
    }

    public function testRequiredFieldGuardIsAtomic(): void
    {
        $values = ['stage' => 'shortlisted', 'owner' => null];
        $this->expectException(BadRequest::class);
        $this->machine($values, 'idea')->apply([$this->definition([[
            'fromStage' => 'idea',
            'toStage' => 'shortlisted',
            'rules' => [['type' => 'requireFields', 'fields' => ['owner'], 'message' => 'Owner required']],
        ]])]);
    }

    public function testUnchangedStageDoesNotRequireTransition(): void
    {
        $values = ['stage' => 'idea'];
        $this->machine($values, 'idea')->apply([$this->definition([])]);
        self::assertTrue(true);
    }

    public function testCreationAtInitialStageIsAllowed(): void
    {
        $values = ['stage' => 'idea'];
        $this->machine($values, null)->apply([$this->definition([])]);
        self::assertTrue(true);
    }

    public function testRecordWithoutStageIsNotInWorkflow(): void
    {
        $values = [];
        $this->machine($values, null)->apply([$this->definition([])]);
        $values = ['stage' => ''];
        $this->machine($values, '')->apply([$this->definition([])]);
        self::assertTrue(true);
    }

    public function testEnteringWorkflowOutsideInitialStageIsBlocked(): void
    {
        $values = ['stage' => 'shortlisted'];
        $this->expectException(BadRequest::class);
        $this->machine($values, null)->apply([$this->definition([])]);
    }

    public function testUnresolvedStageReferenceFailsClosed(): void
    {
        $values = ['stage' => 'shortlisted'];
        $this->expectException(BadRequest::class);
        $this->machine($values, 'idea')->apply([$this->definition([[
            'fromStage' => null, 'toStage' => 'shortlisted', 'rules' => [],
        ]])]);
    }

    public function testOnHoldStoresAndRestoresPreviousStage(): void
    {
        $values = ['stage' => 'onHold', 'resume' => null];
        $definition = $this->definition([[
            'fromStage' => 'shortlisted', 'toStage' => 'onHold', 'rules' => [],
        ]]);
        $definition['resumeStageField'] = 'resume';
        $this->machine($values, 'shortlisted')->apply([$definition]);
        self::assertSame('shortlisted', $values['resume']);

        $values['stage'] = 'shortlisted';
        $this->machine($values, 'onHold')->apply([$definition]);
        self::assertNull($values['resume']);
    }

    public function testOnHoldCanRestartAtIdea(): void
    {
        $values = ['stage' => 'idea', 'resume' => 'shortlisted'];
        $definition = $this->definition([[
            'fromStage' => 'onHold', 'toStage' => 'idea', 'rules' => [],
        ]]);
        $definition['resumeStageField'] = 'resume';
        $this->machine($values, 'onHold')->apply([$definition]);
        self::assertNull($values['resume']);
    }

    public function testDroppedCanRestartAtIdea(): void
    {
        $values = ['stage' => 'idea', 'resume' => null];
        $definition = $this->definition([[
            'fromStage' => 'dropped', 'toStage' => 'idea', 'rules' => [],
        ]]);
        $definition['resumeStageField'] = 'resume';
        $this->machine($values, 'dropped')->apply([$definition]);
        self::assertSame('idea', $values['stage']);
    }

    public function testOnHoldCannotSkipToAnotherActiveStage(): void
    {
        $values = ['stage' => 'launchApproved', 'resume' => 'shortlisted'];
        $definition = $this->definition([]);
        $definition['resumeStageField'] = 'resume';
        $this->expectException(BadRequest::class);
        $this->machine($values, 'onHold')->apply([$definition]);
    }

    /** @param array<string, mixed> $values */
    public function testRunRulesStampsNowAndUser(): void
    {
        $values = ['npdStage' => 'postLaunchReview'];
        $machine = new StateMachine(
            fn (string $field): mixed => $values[$field] ?? null,
            function (string $field, mixed $value) use (&$values): void { $values[$field] = $value; },
            fn (): mixed => 'postLaunchReview',
            'user-1'
        );
        $machine->runRules([['type' => 'setFields', 'fields' => ['completedAt' => '$now', 'completedById' => '$user', 'note' => 'done'], 'message' => '']]);

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $values['completedAt']);
        self::assertSame('user-1', $values['completedById']);
        self::assertSame('done', $values['note']);
    }

    private function machine(array &$values, mixed $previousStage): StateMachine
    {
        return new StateMachine(
            fn (string $field): mixed => $values[$field] ?? null,
            function (string $field, mixed $value) use (&$values): void { $values[$field] = $value; },
            fn (): mixed => $previousStage
        );
    }

    /** @return array<string, mixed> */
    private function definition(array $transitions): array
    {
        return [
            'name' => 'NPD',
            'stageField' => 'stage',
            'resumeStageField' => null,
            'initialStage' => 'idea',
            'transitions' => $transitions,
        ];
    }
}
