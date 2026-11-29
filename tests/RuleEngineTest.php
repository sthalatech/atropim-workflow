<?php

declare(strict_types=1);

namespace Workflow\Tests;

use Atro\Core\Exceptions\BadRequest;
use PHPUnit\Framework\TestCase;
use Workflow\Core\RuleEngine;

final class RuleEngineTest extends TestCase
{
    public function testScalarTransitionGuardBlocksInvalidChange(): void
    {
        $values = ['stage' => 'handedOver'];
        $engine = new RuleEngine(
            function (string $field) use ($values): mixed {
                return $field === '@stage' ? 'idea' : ($values[$field] ?? null);
            },
            fn (): mixed => null,
            fn (): bool => true
        );
        $rule = ['event' => 'beforeSave', 'conditionJson' => [
            'op' => 'transition', 'field' => 'stage', 'value' => ['from' => 'idea', 'to' => 'handedOver'],
        ], 'guards' => ['Blocked' => []]];

        $this->expectException(BadRequest::class);
        $engine->apply('beforeSave', [$rule]);
    }

    public function testArrayTransitionMatches(): void
    {
        $engine = new RuleEngine(
            fn (string $field): mixed => $field === '@stage' ? 'idea' : 'shortlisted',
            fn (): mixed => null,
            fn (): bool => true
        );
        $rule = ['event' => 'beforeSave', 'conditionJson' => [
            'op' => 'transition', 'field' => 'stage',
            'value' => ['from' => ['idea', 'shortlisted'], 'to' => ['shortlisted', 'inDevelopment']],
        ]];

        $engine->apply('beforeSave', [$rule]);
        self::assertTrue(true);
    }

    public function testChangeIsResolvedAndApplied(): void
    {
        $values = ['stage' => 'new', 'owner' => null];
        $engine = new RuleEngine(
            fn (string $field): mixed => $values[$field] ?? null,
            function (string $field, mixed $value) use (&$values): void {
                $values[$field] = $value;
            },
            fn (): bool => true
        );
        $rule = ['event' => 'beforeSave', 'conditionJson' => [
            'op' => 'equals', 'field' => 'stage', 'value' => 'new',
        ], 'changes' => ['owner' => '$stage']];

        $engine->apply('beforeSave', [$rule]);
        self::assertSame('new', $values['owner']);
    }

    public function testObjectConditionsAreNormalized(): void
    {
        $engine = new RuleEngine(
            fn (string $field): mixed => $field === 'stage' ? 'new' : null,
            fn (): mixed => null,
            fn (): bool => true
        );
        $rule = [
            'event' => 'beforeSave',
            'conditionJson' => json_decode('{"op":"equals","field":"stage","value":"new"}'),
            'guards' => json_decode('{"Blocked":{"op":"equals","field":"stage","value":"new"}}'),
        ];

        $this->expectException(BadRequest::class);
        $engine->apply('beforeSave', [$rule]);
    }

    public function testAfterSaveRulesAreIgnored(): void
    {
        $engine = new RuleEngine(
            fn (): mixed => null,
            fn (): mixed => null,
            fn (): bool => false
        );
        $rule = [
            'event' => 'afterSave',
            'conditionJson' => [],
            'guards' => ['Blocked' => []],
        ];

        $engine->apply('afterSave', [$rule]);
        self::assertTrue(true);
    }

    public function testMalformedConditionGroupIsRejected(): void
    {
        $engine = new RuleEngine(
            fn (): mixed => null,
            fn (): mixed => null,
            fn (): bool => false
        );

        $this->expectException(BadRequest::class);
        $engine->apply('beforeSave', [[
            'event' => 'beforeSave',
            'conditionJson' => ['all' => 'invalid'],
        ]]);
    }

    public function testInvalidConditionFieldFailsClearly(): void
    {
        $engine = new RuleEngine(
            fn (): mixed => null,
            fn (): mixed => null,
            fn (): bool => false
        );

        $this->expectException(BadRequest::class);
        $engine->apply('beforeSave', [['event' => 'beforeSave', 'conditionJson' => ['op' => 'equals']]]);
    }
}
