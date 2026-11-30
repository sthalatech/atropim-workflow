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
        $machine = new StateMachine(
            fn (string $field): mixed => $values[$field] ?? null,
            function (string $field, mixed $value) use (&$values): void { $values[$field] = $value; },
            fn (string $field): mixed => $field === 'stage' ? 'idea' : null
        );
        $machine->apply([[
            'name' => 'NPD',
            'stageField' => 'stage',
            'transitions' => [[
                'fromStage' => 'idea',
                'toStage' => 'shortlisted',
                'rules' => [
                    ['type' => 'requireFields', 'fields' => ['owner'], 'message' => 'Owner required'],
                    ['type' => 'setFields', 'fields' => ['approved' => '$owner']],
                ],
            ]],
        ]]);
        self::assertSame('alice', $values['approved']);
    }

    public function testUndefinedTransitionIsBlocked(): void
    {
        $machine = new StateMachine(
            fn (string $field): mixed => 'handedOver',
            fn (): mixed => null,
            fn (string $field): mixed => 'idea'
        );
        $this->expectException(BadRequest::class);
        $machine->apply([[
            'name' => 'NPD',
            'stageField' => 'stage',
            'transitions' => [['fromStage' => 'idea', 'toStage' => 'shortlisted', 'rules' => []]],
        ]]);
    }

    public function testRequiredFieldGuardIsAtomic(): void
    {
        $machine = new StateMachine(
            fn (string $field): mixed => $field === 'stage' ? 'shortlisted' : null,
            fn (): mixed => null,
            fn (string $field): mixed => 'idea'
        );
        $this->expectException(BadRequest::class);
        $machine->apply([[
            'name' => 'NPD',
            'stageField' => 'stage',
            'transitions' => [[
                'fromStage' => 'idea',
                'toStage' => 'shortlisted',
                'rules' => [['type' => 'requireFields', 'fields' => ['owner'], 'message' => 'Owner required']],
            ]],
        ]]);
    }

    public function testUnchangedStageDoesNotRequireTransition(): void
    {
        $machine = new StateMachine(
            fn (string $field): mixed => 'idea',
            fn (): mixed => null,
            fn (string $field): mixed => 'idea'
        );
        $machine->apply([['name' => 'NPD', 'stageField' => 'stage', 'transitions' => []]]);
        self::assertTrue(true);
    }
}
