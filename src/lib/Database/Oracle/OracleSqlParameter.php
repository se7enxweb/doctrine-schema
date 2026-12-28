<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Oracle;

/**
 * Place of a parameter in a statement, with the comparison in front of it when there is one.
 *
 * @internal
 */
final readonly class OracleSqlParameter
{
    public function __construct(
        public int|string $key,
        public string $bindName,
        public ?string $comparison = null,
    ) {}

    /**
     * An empty text is NULL for Oracle, and nothing equals NULL.
     */
    public function toSql(bool $isEmptyText): string
    {
        if ($this->comparison === null) {
            return ':' . $this->bindName;
        }

        if (!$isEmptyText) {
            return $this->comparison . ' :' . $this->bindName;
        }

        return self::compareWithEmptyText($this->comparison);
    }

    public static function compareWithEmptyText(string $comparison): string
    {
        return $comparison === '=' ? ' IS NULL' : ' IS NOT NULL';
    }
}
