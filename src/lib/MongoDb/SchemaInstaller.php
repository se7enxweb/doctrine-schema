<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\Exception\MongoDbException;

/**
 * Creates the collections and indexes that are missing. Nothing that exists is changed or removed, so it can run on
 * the database of an Exponential installation.
 */
final class SchemaInstaller
{
    private const COLLECTION_EXISTS = 48;

    /** @var Connection */
    private $connection;

    /** @var CollectionDefinitions */
    private $definitions;

    public function __construct(
        Connection $connection,
        CollectionDefinitions $definitions
    ) {
        $this->connection = $connection;
        $this->definitions = $definitions;
    }

    /**
     * @return string[] what could not be created and why, empty when everything is in place
     */
    public function install(): array
    {
        $problems = [];
        $existing = array_flip($this->connection->listCollections());

        // The counters belong to nobody's list, but a first write must not have to create the collection
        foreach (array_merge($this->definitions->getNames(), ['ezsequence']) as $collection) {
            if (!isset($existing[$collection])) {
                $this->createCollection($collection);
            }
        }
        foreach ($this->definitions->getNames() as $collection) {
            foreach ($this->createMissingIndexes($collection) as $problem) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    private function createCollection(string $collection): void
    {
        try {
            $this->connection->runOutsideTransaction(['create' => $collection]);
        } catch (MongoDbException $e) {
            // Another process was faster
            if ($e->getCode() !== self::COLLECTION_EXISTS) {
                throw $e;
            }
        }
    }

    /**
     * @return string[]
     */
    private function createMissingIndexes(string $collection): array
    {
        $names = [];
        $keys = [];
        foreach ($this->connection->listIndexes($collection) as $index) {
            $names[$index['name']] = $index;
            $keys[implode(',', array_keys($index['key']))] = $index;
        }

        $problems = [];
        foreach ($this->definitions->getIndexes($collection) as $name => $definition) {
            list($fields, $unique) = $definition;
            $existing = $names[$name] ?? $keys[implode(',', $fields)] ?? null;
            if ($existing !== null) {
                if (array_keys($existing['key']) !== $fields || ($unique && empty($existing['unique']))) {
                    $problems[] = sprintf(
                        'The index "%s" of the collection "%s" exists in another form',
                        $existing['name'],
                        $collection
                    );
                }
                continue;
            }

            $index = ['key' => array_fill_keys($fields, 1), 'name' => $name];
            if ($unique) {
                $index['unique'] = true;
            }
            $filter = $this->definitions->getUniqueIndexFilter($collection, $name);
            if ($filter !== []) {
                $index['partialFilterExpression'] = $filter;
            }
            try {
                $this->connection->createIndexes($collection, [$index]);
            } catch (MongoDbException $e) {
                $problems[] = sprintf(
                    'The index "%s" of the collection "%s" could not be created: %s',
                    $name,
                    $collection,
                    $e->getMessage()
                );
            }
        }

        return $problems;
    }
}
