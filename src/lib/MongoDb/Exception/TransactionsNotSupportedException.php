<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\MongoDb\Exception;

/**
 * The server is a single one without a replica set, so several changes cannot be stored as one step.
 */
final class TransactionsNotSupportedException extends MongoDbException
{
    public static function create(): self
    {
        return new self(
            'This MongoDB server has no transactions, so content cannot be saved safely: a save that fails half way ' .
            'would stay half saved. Reading works. Transactions need a replica set, one server is enough for it: ' .
            'set replication.replSetName in mongod.conf, restart the server and run rs.initiate() once.'
        );
    }
}
