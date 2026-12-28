<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Driver\Sqlite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Doctrine's connection, for a driver whose transactions can fail to start.
 *
 * A nested transaction is a savepoint. When that is the first statement, the outer transaction starts with it, and can
 * fail to. Doctrine has counted the nested one by then and does not take it back; its owner, who never got it, would not
 * roll it back either.
 *
 * @internal
 */
final class DbalConnection extends Connection
{
    /**
     * @throws Exception a LockWaitTimeoutException when a savepoint had to start the transaction and could not
     */
    public function beginTransaction(): void
    {
        $level = $this->getTransactionNestingLevel();
        try {
            parent::beginTransaction();
        } catch (DriverException $e) {
            if ($this->getTransactionNestingLevel() > $level) {
                parent::rollBack();
            }

            throw $e;
        }
    }
}
