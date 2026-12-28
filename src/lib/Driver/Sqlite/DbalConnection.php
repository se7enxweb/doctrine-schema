<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Driver\Sqlite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception;

/**
 * Doctrine's connection, for a driver whose transactions can fail to start.
 *
 * Doctrine 2 counts a transaction before the driver has begun it, and does not take it back when that fails: the next
 * transaction would only be a savepoint of one that does not exist.
 *
 * @internal
 */
final class DbalConnection extends Connection
{
    /**
     * @return bool
     *
     * @throws \Doctrine\DBAL\Exception a LockWaitTimeoutException when other writers were busy all the time
     */
    public function beginTransaction()
    {
        $level = $this->getTransactionNestingLevel();
        try {
            return parent::beginTransaction();
        } catch (DriverException $e) {
            if ($level === 0 && $this->getTransactionNestingLevel() === 1) {
                parent::rollBack();
            }

            throw Exception::driverException($this->_driver, $e);
        }
    }

    /**
     * @return bool
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function commit()
    {
        try {
            return parent::commit();
        } catch (DriverException $e) {
            throw Exception::driverException($this->_driver, $e);
        }
    }
}
