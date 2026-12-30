<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\DoctrineSchema\DependencyInjection\Compiler;

use Ibexa\Bundle\DoctrineSchema\DependencyInjection\DoctrineSchemaExtension;
use Ibexa\DoctrineSchema\Database\Oracle\OracleMiddleware;
use Ibexa\DoctrineSchema\Database\SqlServer\SqlServerMiddleware;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Limits the drivers for Oracle and SQL Server to the connections of the repositories.
 *
 * They change SQL and values so that the repository gets what it gets from every other database. Another connection of
 * the project, to a database that has nothing to do with the repository, keeps the driver of Doctrine.
 *
 * It has to run before the Doctrine bundle hands the middlewares out.
 *
 * @internal
 */
final class RepositoryConnectionDriversPass implements CompilerPassInterface
{
    public const int PRIORITY = 100;

    private const string TAG = 'doctrine.middleware';

    private const array PRIORITIES = [
        OracleMiddleware::class => OracleMiddleware::PRIORITY,
        SqlServerMiddleware::class => SqlServerMiddleware::PRIORITY,
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('doctrine.connections')) {
            return;
        }

        $names = $this->getConnectionNames($container);
        foreach (self::PRIORITIES as $id => $priority) {
            if (!$container->hasDefinition($id)) {
                continue;
            }

            $definition = $container->getDefinition($id);
            $definition->clearTag(self::TAG);
            foreach ($names as $name) {
                $definition->addTag(self::TAG, ['connection' => $name, 'priority' => $priority]);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function getConnectionNames(ContainerBuilder $container): array
    {
        /** @var array<string, string> $connections */
        $connections = $container->getParameter('doctrine.connections');
        /** @var list<string> $names */
        $names = $container->hasParameter(DoctrineSchemaExtension::DRIVER_CONNECTIONS_PARAMETER)
            ? $container->getParameter(DoctrineSchemaExtension::DRIVER_CONNECTIONS_PARAMETER)
            : [];
        foreach ($names as $name) {
            if (!isset($connections[$name])) {
                throw new InvalidArgumentException(sprintf(
                    'There is no Doctrine connection "%s", which "%s.driver_connections" names.',
                    $name,
                    DoctrineSchemaExtension::EXTENSION_NAME
                ));
            }
        }

        $default = $container->hasParameter('doctrine.default_connection')
            ? $container->getParameter('doctrine.default_connection')
            : null;
        /** @var array<string, array{storage?: array{connection?: string|null}}> $repositories */
        $repositories = $container->hasParameter('ibexa.repositories') ? $container->getParameter('ibexa.repositories') : [];
        // a repository without a connection of its own uses the default one, and so does a project without the setting
        foreach ($repositories === [] ? [[]] : $repositories as $repository) {
            $names[] = $repository['storage']['connection'] ?? $default;
        }

        return array_values(array_unique(array_filter($names, is_string(...))));
    }
}
