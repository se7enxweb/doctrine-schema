<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\SqlServer;

use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * @internal
 */
final class SqlServerStatement implements Statement
{
    /** SQL Server takes 2,100 parameters, and the extension needs some of its own. */
    private const int MAX_PARAMETERS = 2000;

    /** @var array<int|string, array{mixed, \Doctrine\DBAL\ParameterType}> */
    private array $values = [];

    public function __construct(
        private readonly SqlServerConnection $connection,
        private readonly SqlServerSql $sql,
    ) {}

    public function bindValue(
        int|string $param,
        mixed $value,
        ParameterType $type
    ): void {
        $key = is_int($param) ? $param : ltrim($param, ':');

        $this->values[$key] = [$this->normalizeValue($value, $type), $type];
    }

    public function execute(): SqlServerResult
    {
        $insert = $this->sql->insert;
        $identity = $insert === null ? null : $this->connection->getIdentityColumn($insert->table);
        $position = $identity === null || $insert === null ? false : array_search($identity, $insert->columns, true);
        if ($insert === null || $position === false) {
            return $this->run($this->sql->parts);
        }

        if ($insert->values !== null && $this->isNull($insert->values[$position])) {
            // SQL Server takes no NULL here, the column has to be left out
            return $this->run($insert->getPartsWithout($position));
        }

        $this->connection->query(sprintf('SET IDENTITY_INSERT %s ON', $insert->table));
        try {
            return $this->run($this->sql->parts);
        } finally {
            $this->connection->query(sprintf('SET IDENTITY_INSERT %s OFF', $insert->table));
        }
    }

    /**
     * @param list<string|SqlServerParameter> $value
     */
    private function isNull(array $value): bool
    {
        if (count($value) !== 1) {
            return false;
        }

        return $value[0] instanceof SqlServerParameter
            ? isset($this->values[$value[0]->key]) && $this->values[$value[0]->key][0] === null
            : strtoupper($value[0]) === 'NULL';
    }

    /**
     * @param list<string|SqlServerParameter> $parts
     */
    private function run(array $parts): SqlServerResult
    {
        $count = count(array_filter($parts, static fn ($part): bool => $part instanceof SqlServerParameter));
        // numbers of a long list go into the statement itself
        $surplus = max(0, $count - self::MAX_PARAMETERS);

        $sql = '';
        $parameters = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $sql .= $part;
                continue;
            }

            if (!isset($this->values[$part->key])) {
                throw new SqlServerException(sprintf('No value for parameter "%s".', $part->key));
            }

            [$value, $type] = $this->values[$part->key];
            if ($surplus > 0 && is_int($value)) {
                $sql .= $value;
                --$surplus;
                continue;
            }

            $sql .= '?';
            $parameters[] = $this->createParameter($value, $type);
        }

        return $this->connection->execute($sql, $parameters, $this->sql->isInsert);
    }

    private function createParameter(
        int|string|null $value,
        ParameterType $type
    ): mixed {
        return match ($type) {
            ParameterType::LARGE_OBJECT, ParameterType::BINARY => [
                $value,
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY),
                SQLSRV_SQLTYPE_VARBINARY('max'),
            ],
            default => $value,
        };
    }

    private function normalizeValue(
        mixed $value,
        ParameterType $type
    ): int|string|null {
        if ($value === null) {
            return null;
        }

        if (is_bool($value) || is_int($value)) {
            return (int)$value;
        }

        if (is_resource($value)) {
            return (string)stream_get_contents($value);
        }

        if (($type === ParameterType::INTEGER || $type === ParameterType::BOOLEAN) && is_numeric($value)) {
            return (int)$value;
        }

        return is_float($value) ? var_export($value, true) : (string)$value;
    }
}
