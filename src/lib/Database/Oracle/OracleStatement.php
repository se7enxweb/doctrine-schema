<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Oracle;

use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use OCILob;

/**
 * @internal
 */
final class OracleStatement implements Statement
{
    /** Longest text Oracle takes as a text; a longer one travels as a CLOB. */
    private const int MAX_TEXT_BYTES = 4000;

    /** @var array<int|string, array{int|string|null, \Doctrine\DBAL\ParameterType}> */
    private array $values = [];

    public function __construct(
        private readonly OracleConnection $connection,
        private readonly OracleSql $sql,
    ) {}

    public function bindValue(
        int|string $param,
        mixed $value,
        ParameterType $type
    ): void {
        $key = is_int($param) ? $param : ltrim($param, ':');

        $this->values[$key] = [$this->normalizeValue($value, $type), $type];
    }

    public function execute(): OracleResult
    {
        $emptyTexts = [];
        foreach ($this->values as $key => [$value]) {
            if ($value === '') {
                $emptyTexts[$key] = true;
            }
        }

        $native = $this->connection->getNativeConnection();
        $statement = @oci_parse($native, $this->sql->toSql($emptyTexts));
        if ($statement === false) {
            throw OracleException::fromResource($native);
        }

        $bound = [];
        $lobs = [];
        foreach ($this->sql->getBindNames($emptyTexts) as $key => $name) {
            if (!isset($this->values[$key])) {
                // Oracle names the missing one (ORA-01008)
                continue;
            }

            [$value, $type] = $this->values[$key];
            $bound[$name] = $value;
            $sqlType = SQLT_CHR;
            if (is_int($value)) {
                $sqlType = SQLT_INT;
            } elseif (is_string($value) && $value !== '') {
                if ($type === ParameterType::LARGE_OBJECT) {
                    $sqlType = OCI_B_BLOB;
                } elseif ($type === ParameterType::BINARY) {
                    $sqlType = SQLT_BIN;
                } elseif (strlen($value) > self::MAX_TEXT_BYTES) {
                    $sqlType = OCI_B_CLOB;
                }

                if ($sqlType === OCI_B_BLOB || $sqlType === OCI_B_CLOB) {
                    $lob = oci_new_descriptor($native, OCI_D_LOB);
                    if ($lob === null) {
                        throw OracleException::fromResource($native);
                    }
                    $lob->writeTemporary($value, $sqlType === OCI_B_BLOB ? OCI_TEMP_BLOB : OCI_TEMP_CLOB);
                    $bound[$name] = $lobs[] = $lob;
                }
            }

            if (!@oci_bind_by_name($statement, ':' . $name, $bound[$name], -1, $sqlType)) {
                throw OracleException::fromResource($statement);
            }
        }

        try {
            if (!@oci_execute($statement, $this->connection->getExecutionMode())) {
                throw OracleException::fromResource($statement);
            }
        } finally {
            array_walk($lobs, static fn (OCILob $lob): bool => $lob->free());
        }

        if ($this->sql->insertTable !== null) {
            $this->connection->rememberInsert($this->sql->insertTable);
        }

        return new OracleResult($statement, $this->sql->columnNames, $this->sql->readsDictionary);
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

        $text = is_float($value) ? var_export($value, true) : (string)$value;

        // the dictionary keeps names in capitals
        return $this->sql->readsDictionary && preg_match('/^[a-z][a-z0-9_$#]*$/D', $text) === 1
            ? strtoupper($text)
            : $text;
    }
}
