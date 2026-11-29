<?php

declare(strict_types=1);

namespace Workflow\Core;

use Atro\Core\Exceptions\BadRequest;

final class RuleEngine
{
    public const OPERATORS = [
        'equals', 'notEquals', 'in', 'notIn', 'isEmpty', 'isNotEmpty', 'changed', 'transition',
    ];

    /**
     * @param callable(string): mixed $get
     * @param callable(string, mixed): mixed $set
     * @param callable(string): bool $changed
     */
    public function __construct(
        private readonly mixed $get,
        private readonly mixed $set,
        private readonly mixed $changed
    ) {
    }

    public function apply(string $event, array $rules): void
    {
        if ($event !== 'beforeSave') {
            return;
        }

        foreach ($rules as $rule) {
            $rule = $this->array($rule);
            if (($rule['event'] ?? 'beforeSave') !== 'beforeSave') {
                continue;
            }

            $when = $this->array($rule['conditionJson'] ?? []);
            $this->validate($when);
            if (!$this->matches($when)) {
                continue;
            }

            foreach ($this->array($rule['guards'] ?? []) as $message => $condition) {
                $condition = $this->array($condition);
                $this->validate($condition);
                if ($this->matches($condition)) {
                    throw new BadRequest((string) $message);
                }
            }

            foreach ($this->array($rule['changes'] ?? []) as $field => $value) {
                if (!is_string($field) || $field === '') {
                    throw new BadRequest('Workflow change field must be a non-empty string.');
                }
                ($this->set)($field, $this->value($value));
            }
        }
    }

    private function validate(array $condition): void
    {
        if ($condition === []) {
            return;
        }

        foreach (['all', 'any'] as $group) {
            if (array_key_exists($group, $condition)) {
                $items = $condition[$group];
                if (!is_array($items) || !array_is_list($items)) {
                    throw new BadRequest("Workflow '{$group}' must be a list of conditions.");
                }
                foreach ($items as $item) {
                    $this->validate($this->array($item));
                }
                return;
            }
        }

        if (array_key_exists('not', $condition)) {
            $this->validate($this->array($condition['not']));
            return;
        }

        if (!is_string($condition['field'] ?? null) || ($condition['field'] ?? '') === '') {
            throw new BadRequest('Workflow condition field must be a non-empty string.');
        }

        $operator = $condition['op'] ?? 'equals';
        if (!is_string($operator) || !in_array($operator, self::OPERATORS, true)) {
            throw new BadRequest("Unsupported workflow operator: {$operator}");
        }
    }

    private function matches(array $condition): bool
    {
        if ($condition === []) {
            return true;
        }

        if (isset($condition['all'])) {
            foreach ($this->array($condition['all']) as $item) {
                if (!$this->matches($this->array($item))) {
                    return false;
                }
            }
            return true;
        }

        if (isset($condition['any'])) {
            foreach ($this->array($condition['any']) as $item) {
                if ($this->matches($this->array($item))) {
                    return true;
                }
            }
            return false;
        }

        if (isset($condition['not'])) {
            return !$this->matches($this->array($condition['not']));
        }

        $field = (string) ($condition['field'] ?? '');
        $operator = $condition['op'] ?? 'equals';
        $expected = $this->value($condition['value'] ?? null);
        $actual = ($this->get)($field);

        if (in_array($operator, ['in', 'notIn'], true)) {
            $expected = is_array($expected) ? $expected : [$expected];
        }

        return match ($operator) {
            'equals' => $actual === $expected,
            'notEquals' => $actual !== $expected,
            'in' => in_array($actual, $expected, true),
            'notIn' => !in_array($actual, $expected, true),
            'isEmpty' => $actual === null || $actual === '' || $actual === [],
            'isNotEmpty' => $actual !== null && $actual !== '' && $actual !== [],
            'changed' => ($this->changed)($field),
            'transition' => ($this->changed)($field)
                && $this->matchesEndpoint(($this->get)('@' . $field), $expected['from'] ?? null)
                && $this->matchesEndpoint($actual, $expected['to'] ?? null),
            default => false,
        };
    }

    private function matchesEndpoint(mixed $actual, mixed $expected): bool
    {
        if ($expected === null) {
            return true;
        }

        return is_array($expected)
            ? in_array($actual, $expected, true)
            : $actual === $expected;
    }

    private function value(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        if (is_string($value) && str_starts_with($value, '$')) {
            return ($this->get)(substr($value, 1));
        }

        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->value($item);
        }

        return $value;
    }

    private function array(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            return (array) $value;
        }

        return is_array($value) ? $value : [];
    }
}
