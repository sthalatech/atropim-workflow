<?php

declare(strict_types=1);

namespace Workflow\Core;

use Atro\Core\Exceptions\BadRequest;

final class StateMachine
{
    public function __construct(
        private readonly mixed $get,
        private readonly mixed $set,
        private readonly mixed $previous
    ) {
    }

    /** @param array<int, array<string, mixed>> $definitions */
    public function apply(array $definitions): void
    {
        foreach ($definitions as $definition) {
            $field = (string) $definition['stageField'];
            $from = $this->previous($field);
            $to = ($this->get)($field);
            if ($from === $to) {
                continue;
            }

            $transitions = $definition['transitions'];
            $allowed = false;
            foreach ($transitions as $transition) {
                if (!$this->endpointMatches($transition['fromStage'], $from)
                    || !$this->endpointMatches($transition['toStage'], $to)) {
                    continue;
                }

                $allowed = true;
                foreach ($transition['rules'] as $rule) {
                    $this->applyRule($rule);
                }
            }

            if (!$allowed) {
                throw new BadRequest(sprintf(
                    'Stage transition from %s to %s is not allowed by workflow %s.',
                    self::label($from),
                    self::label($to),
                    (string) $definition['name']
                ));
            }
        }
    }

    private function applyRule(array $rule): void
    {
        if ($rule['type'] === 'requireFields') {
            foreach ($rule['fields'] as $name) {
                $value = ($this->get)($name);
                if ($value === null || $value === '' || $value === []) {
                    throw new BadRequest((string) ($rule['message'] ?: "Field {$name} is required."));
                }
            }
            return;
        }

        if ($rule['type'] === 'setFields') {
            foreach ($rule['fields'] as $name => $value) {
                ($this->set)($name, $this->resolve($value));
            }
        }
    }

    private function resolve(mixed $value): mixed
    {
        if (!is_string($value) || !str_starts_with($value, '$')) {
            return $value;
        }

        $field = substr($value, 1);

        return str_starts_with($field, '@')
            ? $this->previous(substr($field, 1))
            : ($this->get)($field);
    }

    private function endpointMatches(mixed $expected, mixed $actual): bool
    {
        if ($expected === null || $expected === '' || $expected === []) {
            return true;
        }

        return is_array($expected)
            ? in_array($actual, $expected, true)
            : $expected === $actual;
    }

    private function previous(string $field): mixed
    {
        return ($this->previous)($field);
    }

    private static function label(mixed $value): string
    {
        return $value === null || $value === '' ? '(empty)' : (string) $value;
    }
}
