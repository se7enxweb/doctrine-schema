<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Oracle;

use Doctrine\DBAL\Schema\OracleSchemaManager as DoctrineOracleSchemaManager;

/**
 * The driver gives the names Oracle keeps in capitals back in lower case. Doctrine takes such a name for one that
 * has to be quoted, and would return a table as "ibexa_content", with the quotes.
 *
 * @internal
 */
final class OracleSchemaManager extends DoctrineOracleSchemaManager
{
    protected function _getPortableTableDefinition(array $table): string
    {
        $name = parent::_getPortableTableDefinition($table);
        $unquotedName = trim($name, '"');

        return $unquotedName === '' ? $name : $unquotedName;
    }
}
