<?php

declare(strict_types=1);

namespace Workflow\Core;

use Atro\Core\Exceptions\BadRequest;

final class StateMachine
{
    public function __construct(
        private readonly mixed $get,
        private readonly mixed $set,
        private readonly mixed $previous,
        private readonly ?string $userId = null
    ) {
    }

    /**
     * Runs rules directly, for same-stage transitions (e.g. "Complete review"), which apply() skips
     * because the stage does not change.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    public function runRules(array $rules): void
    {
        foreach ($rules as $rule) {
            $this->applyRule($rule);
        }
    }

    /** @param array<int, array<string, mixed>> $definitions */
    public function apply(array $definitions): void
    {
        foreach ($definitions as $definition) {
            $field = (string) $definition['stageField'];
            $resumeField = (string) ($definition['resumeStageField'] ?? '');
            $resumeField = $resumeField !== '' ? $resumeField : null;
            // stage roles are workflow settings (empty = role not used)
            $hold = (string) ($definition['holdStage'] ?? '');
            $restart = (string) ($definition['restartStage'] ?? '');
            $drop = (string) ($definition['dropStage'] ?? '');
            $from = $this->previous($field);
            $to = ($this->get)($field);

            if (($from === null || $from === '') && ($to === null || $to === '')) {
                continue; // record is not in this workflow (stage never set); nothing to enforce
            }

            if ($from === null || $from === '') {
                if ($to === $definition['initialStage']) {
                    continue;
                }
                throw new BadRequest(sprintf(
                    'New records must start in the initial stage (%s) of workflow %s.',
                    self::label($definition['initialStage']),
                    (string) $definition['name']
                ));
            }

            if ($from === $to) {
                continue;
            }

            $isHold = $hold !== '' && $from === $hold;
            $restartFromHold = $isHold && $restart !== '' && $to === $restart;
            $dropFromHold = $isHold && $drop !== '' && $to === $drop;
            if ($isHold && $resumeField !== null && !$restartFromHold && !$dropFromHold) {
                $resumeStage = ($this->get)($resumeField);
                if ($resumeStage === null || $resumeStage === '' || $to !== $resumeStage) {
                    $exits = array_filter([
                        $resumeStage ? 'return to its saved stage (' . self::label((string) $resumeStage) . ')' : null,
                        $restart !== '' ? 'restart at ' . self::label($restart) : null,
                        $drop !== '' ? 'be dropped' : null,
                    ]);
                    throw new BadRequest(sprintf('A record in %s can only %s.', self::label($hold), self::joinOr($exits)));
                }
                ($this->set)($resumeField, null);
                continue;
            }

            $transitions = $definition['transitions'];
            $allowed = false;
            foreach ($transitions as $transition) {
                $fromStage = $transition['fromStage'];
                $toStage = $transition['toStage'];
                if (!self::endpoint($fromStage) || !self::endpoint($toStage)) {
                    throw new BadRequest(sprintf(
                        'Workflow %s has a transition with unresolved stage references.',
                        (string) $definition['name']
                    ));
                }

                if (!$this->endpointMatches($fromStage, $from)
                    || !$this->endpointMatches($toStage, $to)) {
                    continue;
                }

                $allowed = true;
                foreach ($transition['rules'] as $rule) {
                    $this->applyRule($rule);
                }
                if ($resumeField !== null && $hold !== '' && $to === $hold) {
                    ($this->set)($resumeField, $from);
                }
                if ($restartFromHold && $resumeField !== null) {
                    ($this->set)($resumeField, null);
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

    /** @param array<int, string> $parts */
    private static function joinOr(array $parts): string
    {
        $parts = array_values($parts);
        if (count($parts) <= 1) {
            return $parts[0] ?? 'stay';
        }
        $last = array_pop($parts);

        return implode(', ', $parts) . ' or ' . $last;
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
        if ($value === '$now') {
            return gmdate('Y-m-d H:i:s');
        }
        if ($value === '$user') {
            return $this->userId;
        }

        $field = substr($value, 1);

        return str_starts_with($field, '@')
            ? $this->previous(substr($field, 1))
            : ($this->get)($field);
    }

    private function endpointMatches(mixed $expected, mixed $actual): bool
    {
        return is_array($expected)
            ? in_array($actual, $expected, true)
            : $expected === $actual;
    }

    private static function endpoint(mixed $value): bool
    {
        return is_array($value) ? $value !== [] : is_string($value) && $value !== '';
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
