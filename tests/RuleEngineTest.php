<?php

declare(strict_types=1);

namespace Workflow\Tests;

use Atro\Core\Exceptions\BadRequest;
use PHPUnit\Framework\TestCase;
use Workflow\Core\RuleEngine;

final class RuleEngineTest extends TestCase
{
    public function testTransitionGuardBlocksInvalidChange(): void
    {
        $engine = new RuleEngine(
            fn (): mixed => 'new',
            fn (): mixed => 'done',
            fn (): bool => true
        );
        $rule = ['event' => 'beforeSave', 'when' => [
            'op' => 'transition', 'field' => 'stage', 'value' => ['from' => 'new', 'to' => 'done'],
        ], 'guards' => ['Blocked' => []]];

        $this->expectException(BadRequest::class);
        $engine->apply('beforeSave', [$rule]);
    }

    public function testChangeIsResolvedAndApplied(): void
    {
        $values = ['stage' => 'new', 'owner' => null];
        $engine = new RuleEngine(
            fn (string $field): mixed => $values[$field] ?? null,
            fn (string $field, mixed $value): mixed => $values[$field] = $value,
            fn (string $field): bool => $values[$field] !== 'new'
        );
        $rule = ['event' => 'beforeSave', 'when' => [
            'op' => 'equals', 'field' => 'stage', 'value' => 'new',
        ], 'changes' => ['owner' => '$stage']];

        $engine->apply('beforeSave', [$rule]);
        self::assertSame('new', $values['owner']);
    }
}
