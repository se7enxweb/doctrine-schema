<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Oracle;

/**
 * A statement in the SQL of Oracle.
 *
 * @internal
 */
final readonly class OracleSql
{
    /**
     * @param list<string|OracleSqlParameter> $parts
     * @param array<string, string> $columnNames name as written in the statement, per name Oracle reports
     * @param string|null $insertTable table of an INSERT, as Oracle stores its name
     * @param bool $readsDictionary whether it reads the views that describe the tables
     */
    public function __construct(
        private array $parts,
        public array $columnNames = [],
        public ?string $insertTable = null,
        public bool $readsDictionary = false,
    ) {}

    /**
     * @param array<int|string, true> $emptyTexts keys of the parameters that hold an empty text
     */
    public function toSql(array $emptyTexts = []): string
    {
        $sql = '';
        foreach ($this->parts as $part) {
            $sql .= is_string($part) ? $part : $part->toSql(isset($emptyTexts[$part->key]));
        }

        return $sql;
    }

    /**
     * @param array<int|string, true> $emptyTexts keys of the parameters that hold an empty text
     *
     * @return array<int|string, string> name in the statement per key of the parameter
     */
    public function getBindNames(array $emptyTexts = []): array
    {
        $names = [];
        foreach ($this->parts as $part) {
            // a comparison with an empty text has no parameter
            if (
                $part instanceof OracleSqlParameter
                && ($part->comparison === null || !isset($emptyTexts[$part->key]))
            ) {
                $names[$part->key] = $part->bindName;
            }
        }

        return $names;
    }
}
