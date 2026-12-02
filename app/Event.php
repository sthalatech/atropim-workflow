<?php

declare(strict_types=1);

namespace Workflow;

use Atro\Core\ModuleManager\AfterInstallAfterDelete;

/**
 * Core runs module migrations only on updates, never on the first install. The bundled NPD Product Flow
 * (stages, transitions, rules, buttons) is created by migrations, so on first install run them all, in order.
 * Every migration is idempotent (creates/updates only what is missing).
 */
class Event extends AfterInstallAfterDelete
{
    public function afterInstall(): void
    {
        $container = $this->getContainer();
        $files = glob(__DIR__ . '/Migrations/V*Dot*Dot*.php') ?: [];
        $classes = array_map(fn (string $f): string => basename($f, '.php'), $files);
        natsort($classes);
        foreach ($classes as $class) {
            $fqcn = '\\Workflow\\Migrations\\' . $class;
            $migration = new $fqcn($container->get('pdo'), $container->get('config'), $container->get('schema'));
            $migration->up();
        }
    }
}
