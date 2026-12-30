<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\SqlServer;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\SQLServerSchemaManager as DoctrineSqlServerSchemaManager;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqlServerDbPlatform;
use Ibexa\DoctrineSchema\Database\WantedTableComparator;

/**
 * Returns a table with the types it was made of. Doctrine returns a long text, which is NVARCHAR(MAX) here, as a
 * short one with the length -1.
 *
 * @internal
 */
final class SqlServerSchemaManager extends DoctrineSqlServerSchemaManager
{
    /** @see SqlServerDbPlatform */
    private const int INDEXED_TEXT_LENGTH = 840;

    public function createComparator(): Comparator
    {
        return new WantedTableComparator(
            $this->_platform,
            parent::createComparator(),
            WantedTableComparator::removeUpdateRules(...)
        );
    }

    /**
     * @param array<string, mixed> $tableColumn
     */
    protected function _getPortableTableColumnDefinition($tableColumn): Column
    {
        $column = parent::_getPortableTableColumnDefinition($tableColumn);
        if (
            $column->getType() instanceof StringType
            && in_array($column->getLength(), [-1, self::INDEXED_TEXT_LENGTH], true)
        ) {
            $column->setType(Type::getType(Types::TEXT))->setLength(null);
        }

        return $column;
    }

    /**
     * @param list<array<string, mixed>> $tableIndexes
     * @param string|null $tableName
     */
    protected function _getPortableTableIndexesList(
        $tableIndexes,
        $tableName = null
    ): array {
        foreach ($tableIndexes as $key => $row) {
            // what every index is unless it belongs to the primary key
            if (!$row['primary'] && $row['flags'] === 'nonclustered') {
                $tableIndexes[$key]['flags'] = null;
            }
        }

        return parent::_getPortableTableIndexesList($tableIndexes, $tableName);
    }

    /**
     * @param array<string, mixed> $tableForeignKey
     */
    protected function _getPortableTableForeignKeyDefinition($tableForeignKey): ForeignKeyConstraint
    {
        // in the order the other databases have
        ksort($tableForeignKey['options']);

        return parent::_getPortableTableForeignKeyDefinition($tableForeignKey);
    }
}
