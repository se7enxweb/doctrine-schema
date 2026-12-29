<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Oracle;

use Doctrine\DBAL\Driver\AbstractOracleDriver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\ServerVersionProvider;
use Ibexa\DoctrineSchema\Database\DbPlatform\OracleDbPlatform;
use SensitiveParameter;

/**
 * Connects with the PHP extension oci8. The path of a database URL is the service name:
 * oci8://user:password@host:1521/SERVICE.
 *
 * @internal
 */
final class OracleDriver extends AbstractOracleDriver
{
    /**
     * Texts are measured in characters, numbers and dates have one format whatever the language of the server is.
     */
    private const array SESSION_SETTINGS = [
        'NLS_DATE_FORMAT' => 'YYYY-MM-DD HH24:MI:SS',
        'NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS',
        'NLS_TIMESTAMP_TZ_FORMAT' => 'YYYY-MM-DD HH24:MI:SS TZH:TZM',
        'NLS_NUMERIC_CHARACTERS' => '. ',
        'NLS_LENGTH_SEMANTICS' => 'CHAR',
        'NLS_SORT' => 'BINARY',
        'NLS_COMP' => 'BINARY',
    ];

    public function connect(
        #[SensitiveParameter]
        array $params,
    ): OracleConnection {
        if (isset($params['dbname']) && !isset($params['servicename']) && !isset($params['sid'])) {
            $params['servicename'] = $params['dbname'];
        }
        unset($params['dbname'], $params['service']);

        $arguments = [
            (string)($params['user'] ?? ''),
            (string)($params['password'] ?? ''),
            $this->getEasyConnectString($params),
            (string)($params['charset'] ?? 'AL32UTF8'),
        ];
        // a connection of its own unless a persistent one is wanted: two connections must not share a transaction
        $connection = empty($params['persistent']) ? @oci_new_connect(...$arguments) : @oci_pconnect(...$arguments);
        if ($connection === false) {
            throw OracleException::fromResource(null);
        }

        $settings = '';
        foreach (self::SESSION_SETTINGS as $name => $value) {
            $settings .= sprintf(" %s = '%s'", $name, $value);
        }

        $oracleConnection = new OracleConnection($connection, new OracleSqlTranslator());
        $oracleConnection->exec('ALTER SESSION SET' . $settings);

        return $oracleConnection;
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): OraclePlatform
    {
        return new OracleDbPlatform();
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        return new OracleExceptionConverter(parent::getExceptionConverter());
    }
}
