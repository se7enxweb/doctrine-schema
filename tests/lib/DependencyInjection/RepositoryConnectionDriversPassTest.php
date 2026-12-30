<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\MiddlewaresPass;
use Doctrine\DBAL\Configuration;
use Ibexa\Bundle\DoctrineSchema\DependencyInjection\Compiler\RepositoryConnectionDriversPass;
use Ibexa\Bundle\DoctrineSchema\DependencyInjection\DoctrineSchemaExtension;
use Ibexa\Bundle\DoctrineSchema\DoctrineSchemaBundle;
use Ibexa\DoctrineSchema\Database\Oracle\OracleMiddleware;
use Ibexa\DoctrineSchema\Database\Resilience\ResilienceMiddleware;
use Ibexa\DoctrineSchema\Database\SqlServer\SqlServerMiddleware;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * @covers \Ibexa\Bundle\DoctrineSchema\DependencyInjection\Compiler\RepositoryConnectionDriversPass
 * @covers \Ibexa\Bundle\DoctrineSchema\DoctrineSchemaBundle
 */
final class RepositoryConnectionDriversPassTest extends TestCase
{
    /**
     * @dataProvider provideConfigurations
     *
     * @param array<string, mixed>|null $repositories
     * @param list<string> $furtherConnections
     * @param list<string> $expected
     */
    public function testOnlyConnectionsOfTheRepositoriesGetTheDrivers(
        ?array $repositories,
        array $furtherConnections,
        array $expected
    ): void {
        $container = $this->createContainer($repositories, $furtherConnections);

        foreach ([OracleMiddleware::class, SqlServerMiddleware::class] as $middleware) {
            self::assertSame($expected, $this->getConnectionsWith($middleware, $container));
        }
        // it works with every driver, and does nothing unless a setting switches it on
        self::assertSame(['default', 'erp', 'cluster'], $this->getConnectionsWith(ResilienceMiddleware::class, $container));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, list<string>, list<string>}>
     */
    public static function provideConfigurations(): iterable
    {
        yield 'no repositories known' => [null, [], ['default']];
        yield 'no repository configured' => [[], [], ['default']];
        yield 'repository on the default connection' => [['main' => ['storage' => ['connection' => null]]], [], ['default']];
        yield 'repository on another connection' => [['main' => ['storage' => ['connection' => 'erp']]], [], ['erp']];
        yield 'two repositories' => [
            ['main' => ['storage' => []], 'second' => ['storage' => ['connection' => 'erp']]],
            [],
            ['default', 'erp'],
        ];
        yield 'file cluster' => [['main' => ['storage' => []]], ['cluster'], ['default', 'cluster']];
    }

    public function testUnknownConnectionIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no Doctrine connection "missing"');

        $this->createContainer([], ['missing']);
    }

    /**
     * @param array<string, mixed>|null $repositories
     * @param list<string> $furtherConnections
     */
    private function createContainer(
        ?array $repositories,
        array $furtherConnections
    ): ContainerBuilder {
        $container = new ContainerBuilder();
        $connections = [];
        foreach (['default', 'erp', 'cluster'] as $name) {
            $connections[$name] = "doctrine.dbal.{$name}_connection";
            $container->register("doctrine.dbal.{$name}_connection.configuration", Configuration::class);
        }
        $container->setParameter('doctrine.connections', $connections);
        $container->setParameter('doctrine.default_connection', 'default');
        if ($repositories !== null) {
            $container->setParameter('ibexa.repositories', $repositories);
        }
        (new DoctrineSchemaExtension())->load([['driver_connections' => $furtherConnections]], $container);

        // the bundles can be registered in any order
        $container->addCompilerPass(new MiddlewaresPass());
        (new DoctrineSchemaBundle())->build($container);
        foreach ($container->getCompilerPassConfig()->getBeforeOptimizationPasses() as $pass) {
            if ($pass instanceof MiddlewaresPass || $pass instanceof RepositoryConnectionDriversPass) {
                $pass->process($container);
            }
        }

        return $container;
    }

    /**
     * @return list<string>
     */
    private function getConnectionsWith(
        string $middleware,
        ContainerBuilder $container
    ): array {
        return array_values(array_filter(
            ['default', 'erp', 'cluster'],
            static fn (string $name): bool => $container->hasDefinition("$middleware.$name")
        ));
    }
}
