<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\DoctrineSchema\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Symfony's extension configuration definition for ibexa_doctrine_schema extension.
 */
class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(DoctrineSchemaExtension::EXTENSION_NAME);

        $rootNode = $treeBuilder->getRootNode();
        $rootNode
            ->children()
                ->arrayNode('tables')
                    ->children()
                        ->arrayNode('options')
                            ->scalarPrototype()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('connection')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('reconnect')
                            ->info('Open a lost connection again and repeat the read that failed, outside transactions.')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('deadlock_retries')
                            ->info('How often a single statement is sent again after a deadlock, outside transactions.')
                            ->min(0)
                            ->defaultValue(3)
                        ->end()
                        ->integerNode('deadlock_retry_wait')
                            ->info('Milliseconds between two tries.')
                            ->min(0)
                            ->defaultValue(50)
                        ->end()
                        ->integerNode('slow_query_threshold')
                            ->info('Log statements that take this many milliseconds or more, without their values. 0 logs none.')
                            ->min(0)
                            ->defaultValue(0)
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }
}
