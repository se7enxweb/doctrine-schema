<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Bundle\Core\DependencyInjection\Compiler\HidePlatformTablesPass;
use Ibexa\Bundle\Core\Doctrine\PlatformTablesFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(HidePlatformTablesPass::class)]
final class HidePlatformTablesPassTest extends TestCase
{
    /**
     * @param array<string, mixed> $parameters
     * @param array<array<string, string>> $expectedTags
     */
    #[DataProvider('provideParameters')]
    public function testEveryConnectionGetsTheFilter(array $parameters, array $expectedTags): void
    {
        $container = new ContainerBuilder();
        $container->getParameterBag()->add($parameters);
        $filter = $container->register(PlatformTablesFilter::class);

        (new HidePlatformTablesPass())->process($container);

        self::assertSame($expectedTags, $filter->getTag('doctrine.dbal.schema_filter'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<array<string, string>>}>
     */
    public static function provideParameters(): iterable
    {
        $connections = ['doctrine.connections' => ['default' => 'service_1', 'second' => 'service_2']];

        yield 'on' => [
            ['ibexa.orm.hide_platform_tables' => true] + $connections,
            [['connection' => 'default'], ['connection' => 'second']],
        ];
        yield 'off' => [['ibexa.orm.hide_platform_tables' => false] + $connections, []];
        yield 'unknown' => [$connections, []];
        yield 'without Doctrine' => [['ibexa.orm.hide_platform_tables' => true], []];
    }
}
