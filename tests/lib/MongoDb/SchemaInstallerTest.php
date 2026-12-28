<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SchemaInstaller::class)]
final class SchemaInstallerTest extends BaseMongoDbTestCase
{
    public function testInstallCreatesEverythingOnce(): void
    {
        $definitions = new CollectionDefinitions();
        $installer = new SchemaInstaller($this->connection, $definitions);

        self::assertSame([], $installer->install());
        self::assertSame([], array_diff($definitions->getNames(), $this->connection->listCollections()));
        self::assertCount(
            count($definitions->getIndexes('ezcontentobject_tree')) + 1,
            $this->connection->listIndexes('ezcontentobject_tree')
        );

        self::assertSame([], $installer->install(), 'A second run finds everything in place');
    }

    public function testExistingIndexesAreKeptAndDifferencesReported(): void
    {
        // as bin/mongodb/create_indexes.js of Exponential made them
        $this->connection->createIndexes('ezurlalias_ml', [['key' => ['link' => 1], 'name' => 'link_1']]);
        $this->connection->createIndexes('ezsection', [['key' => ['id' => 1], 'name' => 'id_1']]);

        $problems = (new SchemaInstaller($this->connection, new CollectionDefinitions()))->install();

        self::assertCount(1, $problems);
        self::assertStringContainsString('"id_1" of the collection "ezsection"', $problems[0]);
        $names = array_column($this->connection->listIndexes('ezurlalias_ml'), 'name');
        self::assertContains('link_1', $names);
        self::assertNotContains('ibexa_url_alias_ml_link', $names);
    }
}
