<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\SqlServer;

use Doctrine\DBAL\Driver\AbstractException;

/**
 * @internal
 */
final class SqlServerException extends AbstractException
{
    public static function fromLastError(): self
    {
        $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS) ?? [];
        if ($errors === []) {
            return new self('SQL Server reported an error without a message.');
        }

        // the first one is the cause, the others follow from it ("the statement has been terminated")
        return new self(
            implode("\n", array_column($errors, 'message')),
            (string)$errors[0]['SQLSTATE'],
            (int)$errors[0]['code']
        );
    }
}
