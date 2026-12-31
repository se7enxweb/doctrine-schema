<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\DoctrineSchema\Database;

/**
 * Options of every table that is created from the Yaml schema definitions, if the project configures none.
 *
 * Only MySQL and MariaDB read them. Tables that exist already stay as they are.
 *
 * Doctrine DBAL 2 reads the collation from "collate" only.
 */
final class DefaultTableOptions
{
    public const CHARSET = 'utf8mb4';

    public const COLLATION = 'utf8mb4_unicode_520_ci';

    public const ENGINE = 'InnoDB';

    /**
     * @var array{charset: string, collate: string, engine: string}
     */
    public const AS_ARRAY = [
        'charset' => self::CHARSET,
        'collate' => self::COLLATION,
        'engine' => self::ENGINE,
    ];

    private function __construct() {}
}
