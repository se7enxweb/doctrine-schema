<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\SqlServer;

use Doctrine\DBAL\Driver\AbstractSQLServerDriver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\ServerVersionProvider;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqlServerDbPlatform;
use SensitiveParameter;

/**
 * Connects with the PHP extension sqlsrv: sqlsrv://user:password@host:1433/database.
 *
 * Every option of the extension can be set with "driverOptions", e.g. Encrypt, TrustServerCertificate and
 * ApplicationIntent.
 *
 * @internal
 */
final class SqlServerDriver extends AbstractSQLServerDriver
{
    public function connect(
        #[SensitiveParameter]
        array $params,
    ): SqlServerConnection {
        $server = (string)($params['host'] ?? 'localhost');
        if (isset($params['port'])) {
            $server .= ',' . $params['port'];
        }

        $options = ($params['driverOptions'] ?? []) + [
            'CharacterSet' => $this->getCharacterSet($params['charset'] ?? null),
            'ReturnDatesAsStrings' => true,
            'MultipleActiveResultSets' => false,
        ];
        foreach (['Database' => 'dbname', 'UID' => 'user', 'PWD' => 'password'] as $option => $param) {
            if (isset($params[$param])) {
                $options[$option] = $params[$param];
            }
        }

        // messages like "changed database context" are no errors
        sqlsrv_configure('WarningsReturnAsErrors', 0);
        $connection = sqlsrv_connect($server, $options);
        if ($connection === false) {
            throw SqlServerException::fromLastError();
        }

        return new SqlServerConnection($connection, new SqlServerSqlTranslator());
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): SQLServerPlatform
    {
        return new SqlServerDbPlatform();
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        return new SqlServerExceptionConverter(parent::getExceptionConverter());
    }

    /**
     * The Doctrine bundle asks for "utf8" when the configuration names no encoding. SQL Server knows that name
     * only as "UTF-8".
     */
    private function getCharacterSet(?string $charset): string
    {
        $charset ??= 'utf8';

        return match (strtolower($charset)) {
            'utf8', 'utf-8', 'utf8mb4' => 'UTF-8',
            default => $charset,
        };
    }
}
