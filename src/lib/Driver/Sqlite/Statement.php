<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Driver\Sqlite;

use Doctrine\DBAL\Driver\PDO\Statement as DoctrineStatement;
use Ibexa\DoctrineSchema\Database\Sqlite\StatementKind;
use ReturnTypeWillChange;
use WeakReference;

/**
 * A prepared statement that queues for the write lock when it writes outside a transaction.
 *
 * @internal
 */
final class Statement extends DoctrineStatement
{
    /** @var \WeakReference<\Ibexa\DoctrineSchema\Driver\Sqlite\Connection> weak, or neither would ever be freed */
    private $connection;

    /** @var string|null */
    private $kind;

    /**
     * @param \WeakReference<\Ibexa\DoctrineSchema\Driver\Sqlite\Connection> $connection
     */
    protected function __construct(WeakReference $connection)
    {
        $this->connection = $connection;
    }

    /**
     * @param mixed[]|null $params
     *
     * @return bool
     */
    #[ReturnTypeWillChange]
    public function execute($params = null)
    {
        $connection = $this->connection->get();
        if ($connection === null) {
            return parent::execute($params);
        }

        if ($this->kind === null) {
            $this->kind = StatementKind::of($this->queryString);
        }

        return (bool)$connection->run($this->kind, function () use ($params): bool {
            return parent::execute($params);
        }, $this->queryString);
    }
}
