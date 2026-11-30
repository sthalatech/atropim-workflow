<?php

declare(strict_types=1);

namespace Workflow\Tests;

use PHPUnit\Framework\TestCase;
use Workflow\Core\TransitionAction;

final class TransitionActionTest extends TestCase
{
    public function testSeedCreatesOneActionPerTransition(): void
    {
        $pdo = new FakePdo();
        TransitionAction::seed($pdo, 'flow1', 'Product', 'npdStage', 'npdStageBeforeHold', [
            't1' => ['from' => 'idea', 'to' => 'shortlisted', 'label' => 'Shortlist'],
            't2' => ['from' => 'shortlisted', 'to' => 'onHold', 'label' => 'Put on hold'],
        ]);

        self::assertCount(2, array_filter($pdo->actions, fn (array $a): bool => (bool) $a[':active']));
        $conditions = json_decode($pdo->actions[0]['conditions'], true);
        self::assertSame('npdStage', $conditions[0]['attribute']);
        self::assertSame('idea', $conditions[0]['value']);
        $data = json_decode($pdo->actions[0]['data'], true);
        self::assertSame('t1', $data['transitionId']);
        self::assertSame('shortlisted', $data['toStage']);
    }

    public function testSeedReplacesActionsForSameWorkflowOnly(): void
    {
        $pdo = new FakePdo();
        TransitionAction::seed($pdo, 'flow1', 'Product', 'npdStage', '', [
            't1' => ['from' => 'idea', 'to' => 'shortlisted', 'label' => 'Shortlist'],
        ]);
        TransitionAction::seed($pdo, 'flow2', 'Product', 'npdStage', '', [
            't2' => ['from' => 'idea', 'to' => 'shortlisted', 'label' => 'Shortlist'],
        ]);
        $active = fn (): array => array_values(array_filter($pdo->actions, fn (array $a): bool => (bool) $a[':active']));
        self::assertCount(2, $active());

        TransitionAction::seed($pdo, 'flow1', 'Product', 'npdStage', '', [
            't3' => ['from' => 'idea', 'to' => 'shortlisted', 'label' => 'Shortlist'],
        ]);
        self::assertCount(2, $active());
        $transitionIds = array_column(array_map(fn (array $a): array => json_decode($a['data'], true), $active()), 'transitionId');
        self::assertContains('t2', $transitionIds);
        self::assertContains('t3', $transitionIds);
    }

    public function testResumeActionRequiresSavedPreHoldStage(): void
    {
        $pdo = new FakePdo();
        TransitionAction::seed($pdo, 'flow1', 'Product', 'npdStage', 'npdStageBeforeHold', [
            't1' => ['from' => 'onHold', 'to' => 'shortlisted', 'label' => 'Resume'],
            't2' => ['from' => 'onHold', 'to' => 'dropped', 'label' => 'Drop'],
        ]);
        $resume = json_decode($pdo->actions[0]['conditions'], true);
        $drop = json_decode($pdo->actions[1]['conditions'], true);
        self::assertCount(2, $resume);
        self::assertSame('npdStageBeforeHold', $resume[1]['attribute']);
        self::assertSame('shortlisted', $resume[1]['value']);
        self::assertCount(1, $drop);
    }

    public function testRestartButtonsDoNotRequireSavedPreHoldStage(): void
    {
        $pdo = new FakePdo();
        TransitionAction::seed($pdo, 'flow1', 'Product', 'npdStage', 'npdStageBeforeHold', [
            't1' => ['from' => 'onHold', 'to' => 'idea', 'label' => 'Restart idea'],
            't2' => ['from' => 'dropped', 'to' => 'idea', 'label' => 'Restart idea'],
        ]);
        foreach ($pdo->actions as $action) {
            $conditions = json_decode($action['conditions'], true);
            self::assertCount(1, $conditions);
            self::assertSame('idea', $conditions[0]['value']);
        }
    }
}

final class FakePdo extends \PDO
{
    /** @var array<int, array<string, mixed>> */
    public array $actions = [];
    private mixed $statement = null;
    /** @var array<string, mixed> */
    private array $params = [];
    /** @var array<int, string> */
    private array $deleteIds = [];

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->statement = $query;
        $this->params = [];
        return new FakeStatement($this, $query);
    }

    /** @param array<string, mixed> $params */
    public function setParams(array $params): void
    {
        $this->params = $params;
    }

    /** @param array<string, mixed> $value */
    public function bind(string|int $param, mixed $value): void
    {
        $this->params[$param] = $value;
    }

    public function run(): void
    {
        $query = (string) $this->statement;
        if (str_starts_with($query, 'SELECT id FROM action')) {
            $needle = str_replace('%', '', (string) ($this->params[':workflow'] ?? ''));
            $this->deleteIds = array_column(array_filter($this->actions, fn (array $a): bool => str_contains((string) $a['data'], $needle)), 'id');
            return;
        }
        if (str_starts_with($query, 'UPDATE action SET is_active = false WHERE id')) {
            $id = (string) ($this->params[':id'] ?? '');
            foreach ($this->actions as &$action) {
                if ($action[':id'] === $id) {
                    $action[':active'] = false;
                }
            }
            return;
        }
        if (str_starts_with($query, 'INSERT INTO action')) {
            $this->actions[] = $this->params;
        }
    }

    /** @return array<int, string> */
    public function selectedIds(): array
    {
        return $this->deleteIds;
    }
}

final class FakeStatement extends \PDOStatement
{
    /** @var array<string, mixed> */
    private array $params = [];

    public function __construct(private FakePdo $db, private string $query)
    {
    }

    public function execute(?array $params = null): bool
    {
        if ($params !== null) {
            $this->db->setParams($params);
        }
        if (str_starts_with($this->query, 'SELECT id FROM action')) {
            $this->db->run();
            return true;
        }
        foreach ($this->params as $key => $value) {
            $this->db->bind($key, $value);
        }
        $this->db->run();
        return true;
    }

    public function bindValue(string|int $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        $this->params[$param] = $value;
        return true;
    }

    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->db->selectedIds();
    }
}
