<?php

declare(strict_types=1);

namespace Workflow\Core;

use Atro\Core\Exceptions\BadRequest;

final class RuleEngine
{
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
        foreach ($rules as $rule) {
            if (($rule['event'] ?? 'beforeSave') !== $event || !$this->matches($rule['when'] ?? [])) {
                continue;
            }

            foreach ($rule['guards'] ?? [] as $message => $condition) {
                if ($this->matches($condition)) {
                    throw new BadRequest($message);
                }
            }

            foreach ($rule['changes'] ?? [] as $field => $value) {
                ($this->set)($field, $this->value($value));
            }
        }
    }

    private function matches(array $condition): bool
    {
        if ($condition === []) {
            return true;
        }

        if (isset($condition['all'])) {
            foreach ($condition['all'] as $item) {
                if (!$this->matches($item)) {
                    return false;
                }
            }
            return true;
        }

        if (isset($condition['any'])) {
            foreach ($condition['any'] as $item) {
                if ($this->matches($item)) {
                    return true;
                }
            }
            return false;
        }

        if (isset($condition['not'])) {
            return !$this->matches($condition['not']);
        }

        $field = $condition['field'] ?? null;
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
                && (is_array($expected) ? in_array(($this->get)($field . 'Was'), $expected['from'] ?? [], true) : true)
                && (is_array($expected) ? in_array($actual, $expected['to'] ?? [], true) : true),
            default => throw new BadRequest("Unsupported workflow operator: {$operator}"),
        };
    }

    private function value(mixed $value): mixed
    {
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
}
