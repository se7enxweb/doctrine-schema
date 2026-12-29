<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\SqlServer;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception\NoIdentityValue;

/**
 * @internal
 */
final class SqlServerConnection implements Connection
{
    /** The extension gives this type back as a text. */
    private const int TYPE_BIGINT = -5;

    private ?int $lastInsertId = null;

    /** @var array<string, string|null> identity column per table */
    private array $identityColumns = [];

    /**
     * @param resource $connection
     */
    public function __construct(
        private readonly mixed $connection,
        private readonly SqlServerSqlTranslator $translator,
    ) {}

    public function getServerVersion(): string
    {
        return (string)sqlsrv_server_info($this->connection)['SQLServerVersion'];
    }

    public function prepare(string $sql): SqlServerStatement
    {
        return new SqlServerStatement($this, $this->translator->translate($sql));
    }

    public function query(string $sql): SqlServerResult
    {
        return $this->prepare($sql)->execute();
    }

    public function quote(string $value): string
    {
        return SqlServerLiteral::fromText($value);
    }

    public function exec(string $sql): int
    {
        return $this->prepare($sql)->execute()->rowCount();
    }

    public function lastInsertId(): int
    {
        return $this->lastInsertId ?? throw NoIdentityValue::new();
    }

    /**
     * @param list<mixed> $parameters
     * @param array<string, string> $columnNames
     */
    public function execute(
        string $sql,
        array $parameters,
        bool $isInsert,
        array $columnNames = []
    ): SqlServerResult {
        if ($isInsert) {
            // the id of an earlier INSERT is never the id of this one
            $this->lastInsertId = null;
            // in the same batch, so that a trigger or another connection cannot come between
            $sql .= '; SELECT CAST(SCOPE_IDENTITY() AS BIGINT)';
        }

        $statement = sqlsrv_query($this->connection, $sql, $parameters);
        if ($statement === false) {
            throw SqlServerException::fromLastError();
        }

        try {
            $rowCount = max(0, (int)sqlsrv_rows_affected($statement));
            if ($isInsert) {
                $this->readNextResult($statement);
                $id = $this->readRows($statement)[0][0] ?? null;
                $this->lastInsertId = is_int($id) ? $id : null;

                return new SqlServerResult([], [], $rowCount);
            }

            $names = array_map(
                static fn (array $field): string => $columnNames[$field['Name']] ?? (string)$field['Name'],
                array_values(sqlsrv_field_metadata($statement) ?: [])
            );
            $rows = $names === [] ? [] : $this->readRows($statement);
            // an error in a later statement of the batch only shows when it is asked for
            while ($this->readNextResult($statement)) {
                continue;
            }

            return new SqlServerResult($names, $rows, $names === [] ? $rowCount : count($rows));
        } finally {
            sqlsrv_free_stmt($statement);
        }
    }

    public function beginTransaction(): void
    {
        if (!sqlsrv_begin_transaction($this->connection)) {
            throw SqlServerException::fromLastError();
        }
    }

    public function commit(): void
    {
        if (!sqlsrv_commit($this->connection)) {
            throw SqlServerException::fromLastError();
        }
    }

    public function rollBack(): void
    {
        if (!sqlsrv_rollback($this->connection)) {
            throw SqlServerException::fromLastError();
        }
    }

    /**
     * @return resource
     */
    public function getNativeConnection()
    {
        return $this->connection;
    }

    /**
     * Name of the identity column of a table, in lower case.
     */
    public function getIdentityColumn(string $table): ?string
    {
        if (array_key_exists($table, $this->identityColumns)) {
            return $this->identityColumns[$table];
        }

        $rows = $this->execute(
            'SELECT LOWER(name) FROM sys.identity_columns WHERE object_id = OBJECT_ID(?)',
            [$table],
            false
        )->fetchFirstColumn();
        if ($rows !== []) {
            // a table without one may get dropped and created again with one
            $this->identityColumns[$table] = (string)$rows[0];
        }

        return $this->identityColumns[$table] ?? null;
    }

    /**
     * @param resource $statement
     */
    private function readNextResult($statement): bool
    {
        $hasNext = sqlsrv_next_result($statement);
        if ($hasNext === false) {
            throw SqlServerException::fromLastError();
        }

        return $hasNext === true;
    }

    /**
     * @param resource $statement
     *
     * @return list<list<mixed>>
     */
    private function readRows($statement): array
    {
        $types = array_column(sqlsrv_field_metadata($statement) ?: [], 'Type');
        $rows = [];
        while (is_array($row = sqlsrv_fetch_array($statement, SQLSRV_FETCH_NUMERIC))) {
            foreach ($row as $index => $value) {
                if (is_resource($value)) {
                    $row[$index] = stream_get_contents($value);
                } elseif ($types[$index] === self::TYPE_BIGINT && is_string($value)) {
                    $row[$index] = (int)$value;
                }
            }
            $rows[] = array_values($row);
        }

        if ($row === false) {
            throw SqlServerException::fromLastError();
        }

        return $rows;
    }
}
