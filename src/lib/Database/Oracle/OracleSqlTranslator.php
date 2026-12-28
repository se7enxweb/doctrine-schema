<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Oracle;

use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\OracleCapabilities;

/**
 * Turns the SQL the repository writes for every database into SQL Oracle takes.
 *
 * - Names are stored in capitals: "size" and size are both SIZE.
 * - Words Oracle reserves are quoted when they stand for a column (size, level, mode ...).
 * - Parameters get names of their own, since names like :user and :group are reserved.
 * - An empty text is NULL: a comparison with it becomes IS NULL or IS NOT NULL.
 * - A list has 1,000 values at most, a table alias has no AS, a SELECT without a table reads DUAL.
 *
 * Blocks of PL/SQL pass unchanged.
 *
 * @internal
 */
final class OracleSqlTranslator
{
    private const string TOKENS = <<<'REGEX'
        ~
          (?<space>\s+|--[^\r\n]*|/\*.*?\*/)
        | (?<text>[nN]?'(?:[^']++|'')*+')
        | (?<quoted>"[^"]*"|`[^`]*`)
        | (?<named>:[A-Za-z_][A-Za-z0-9_]*)
        | (?<positional>\?)
        | (?<number>\d+(?:\.\d+)?)
        | (?<word>[A-Za-z_\x80-\xff][\w$\#\x80-\xff]*)
        | (?<operator><>|!=|<=|>=|\|\||.)
        ~xs
        REGEX;

    /**
     * Reserved words that are no part of the SQL the repository writes, so they can only be names.
     */
    private const array RESERVED_NAMES = [
        'ACCESS', 'AUDIT', 'CLUSTER', 'COMMENT', 'COMPRESS', 'EXCLUSIVE', 'FILE', 'IDENTIFIED', 'IMMEDIATE',
        'INCREMENT', 'INITIAL', 'LEVEL', 'LOCK', 'LONG', 'MODE', 'MODIFY', 'OFFLINE', 'ONLINE', 'OPTION', 'PUBLIC',
        'RAW', 'RESOURCE', 'SESSION', 'SHARE', 'SIZE', 'START', 'SUCCESSFUL', 'SYNONYM', 'TRIGGER', 'UID',
        'VALIDATE', 'VIEW',
    ];

    /**
     * Reserved words that are names only behind a dot, behind AS or in the column list of an INSERT.
     */
    private const array RESERVED_WORDS = [
        ...self::RESERVED_NAMES,
        'ADD', 'ALL', 'ALTER', 'AND', 'ANY', 'AS', 'ASC', 'BETWEEN', 'BY', 'CHAR', 'CHECK', 'COLUMN', 'CONNECT',
        'CREATE', 'CURRENT', 'DATE', 'DECIMAL', 'DEFAULT', 'DELETE', 'DESC', 'DISTINCT', 'DROP', 'ELSE', 'EXISTS',
        'FLOAT', 'FOR', 'FROM', 'GRANT', 'GROUP', 'HAVING', 'IN', 'INDEX', 'INSERT', 'INTEGER', 'INTERSECT', 'INTO',
        'IS', 'LIKE', 'MINUS', 'NOT', 'NULL', 'NUMBER', 'OF', 'ON', 'OR', 'ORDER', 'PRIOR', 'RENAME', 'REVOKE',
        'ROW', 'ROWID', 'ROWNUM', 'ROWS', 'SELECT', 'SET', 'SMALLINT', 'SYSDATE', 'TABLE', 'THEN', 'TO', 'UNION',
        'UNIQUE', 'UPDATE', 'USER', 'VALUES', 'VARCHAR', 'VARCHAR2', 'WHENEVER', 'WHERE', 'WITH',
    ];

    private const array DATA_STATEMENTS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'WITH'];

    private const int MAX_LIST_LENGTH = 1000;

    private const int CACHE_SIZE = 500;

    /** @var array<string, OracleSql> */
    private array $cache = [];

    /** @var array<string, true> */
    private readonly array $reservedNames;

    /** @var array<string, true> */
    private readonly array $reservedWords;

    /**
     * @param array<string, array<string, string>> $renamedColumns name in the database per column and table
     */
    public function __construct(
        private readonly array $renamedColumns = OracleCapabilities::EXPONENTIAL_COLUMN_NAMES
    ) {
        $this->reservedNames = array_fill_keys(self::RESERVED_NAMES, true);
        $this->reservedWords = array_fill_keys(self::RESERVED_WORDS, true);
    }

    public function translate(string $sql): OracleSql
    {
        if (isset($this->cache[$sql])) {
            return $this->cache[$sql];
        }

        if (count($this->cache) >= self::CACHE_SIZE) {
            array_shift($this->cache);
        }

        return $this->cache[$sql] = $this->doTranslate($sql);
    }

    private function doTranslate(string $sql): OracleSql
    {
        if (preg_match('/^\s*(?:BEGIN|DECLARE)\b/i', $sql) === 1) {
            return new OracleSql([$sql]);
        }

        $tokens = $this->tokenize(rtrim($sql, "; \t\r\n"));
        $first = '';
        foreach ($tokens as [$type, $text]) {
            if ($type === 'word') {
                $first = strtoupper($text);
                break;
            }
        }

        $isData = in_array($first, self::DATA_STATEMENTS, true);
        [$tokens, $columnNames] = $this->translateNames($tokens, $isData);

        $insertTable = null;
        if ($isData) {
            $insertTable = $first === 'INSERT' ? $this->findInsertTable($tokens) : null;
            $tokens = $this->splitLongLists($tokens);
        }

        return new OracleSql(
            $this->createParts($tokens, $isData),
            $columnNames,
            $insertTable,
            $isData && preg_match('/\b(?:USER|ALL)_[A-Z]+(?:_[A-Z]+)*\b/', $sql) === 1,
        );
    }

    /**
     * @return list<array{string, string}> type and text of each token
     */
    private function tokenize(string $sql): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($sql);
        while ($offset < $length && preg_match(self::TOKENS, $sql, $match, PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            foreach (['space', 'text', 'quoted', 'named', 'positional', 'number', 'word', 'operator'] as $type) {
                if ($match[$type] !== null) {
                    $tokens[] = [$type, $match[$type]];
                    break;
                }
            }
            $offset += strlen($match[0]);
        }

        return $tokens;
    }

    /**
     * Writes the names as Oracle stores them, and drops what Oracle does not take: the AS of a table and TRUE and FALSE.
     *
     * @param list<array{string, string}> $tokens
     *
     * @return array{list<array{string, string}>, array<string, string>}
     */
    private function translateNames(
        array $tokens,
        bool $isData
    ): array {
        $renamed = $this->getRenamedColumns($tokens);
        $columnNames = [];
        $result = [];
        $previous = '';
        $depth = 0;
        /** @var array<int, string> $clauses keyword that opened the current clause, per depth of parentheses */
        $clauses = [0 => ''];
        $hasTable = false;
        $insertColumns = false;

        foreach ($tokens as [$type, $text]) {
            if ($type === 'space') {
                $result[] = [$type, $text];
                continue;
            }

            if ($type === 'operator') {
                if ($text === '(') {
                    $insertColumns = $depth === 0 && ($clauses[0] ?? '') === 'INTO';
                    $clauses[++$depth] = $insertColumns ? 'COLUMNS' : '';
                } elseif ($text === ')') {
                    unset($clauses[$depth]);
                    $depth = max(0, $depth - 1);
                    if ($insertColumns) {
                        $insertColumns = false;
                        $clauses[$depth] = '';
                    }
                }
                $result[] = [$type, $text];
                $previous = $text;
                continue;
            }

            if ($type === 'quoted') {
                $written = substr($text, 1, -1);
                $name = $this->getStoredName($written, $renamed);
                $this->rememberName($columnNames, $name, $written, $previous === 'AS');
                $result[] = ['name', '"' . $name . '"'];
                $previous = 'name';
                continue;
            }

            if ($type !== 'word') {
                $result[] = [$type, $text];
                $previous = $type;
                continue;
            }

            $word = strtoupper($text);
            $clause = $clauses[$depth] ?? '';
            $isName = $previous === '.' || $clause === 'COLUMNS'
                || ($previous === 'AS' && in_array($clause, ['SELECT', 'DISTINCT'], true));

            if ($isData && !$isName) {
                if ($word === 'AS' && in_array($clause, ['FROM', 'UPDATE'], true)) {
                    // the alias of a table stands behind it without AS
                    $previous = 'table';
                    continue;
                }

                if (in_array($word, ['SELECT', 'FROM', 'WHERE', 'SET', 'UPDATE', 'INTO', 'VALUES', 'HAVING', 'ON'], true)) {
                    $clauses[$depth] = $word;
                } elseif ($word === 'JOIN') {
                    $clauses[$depth] = 'FROM';
                } elseif (in_array($word, ['GROUP', 'ORDER', 'UNION', 'INTERSECT', 'MINUS'], true)) {
                    $clauses[$depth] = $word;
                }

                $hasTable = $hasTable || ($word === 'FROM' && $depth === 0);

                if ($word === 'TRUE' || $word === 'FALSE') {
                    $result[] = ['number', $word === 'TRUE' ? '1' : '0'];
                    $previous = 'number';
                    continue;
                }
            }

            $name = $this->getStoredName($text, $renamed);
            $isReserved = $isName ? isset($this->reservedWords[$name]) : $isData && isset($this->reservedNames[$name]);
            $this->rememberName($columnNames, $name, $text, $previous === 'AS');
            // words that are no keyword keep their case, Oracle does not mind
            $result[] = $isReserved ? ['name', '"' . $name . '"'] : ['word', $name === $word ? $text : $name];
            $previous = $isReserved || $isName ? 'name' : $word;
        }

        if ($isData && !$hasTable && ($clauses[0] ?? '') === 'SELECT') {
            $result[] = ['space', ' '];
            $result[] = ['word', 'FROM'];
            $result[] = ['space', ' '];
            $result[] = ['word', 'DUAL'];
        }

        return [$result, $columnNames];
    }

    /**
     * @param array<string, string> $columnNames
     */
    private function rememberName(
        array &$columnNames,
        string $name,
        string $written,
        bool $isAlias
    ): void {
        if ($isAlias || !isset($columnNames[$name])) {
            $columnNames[$name] = $written;
        }
    }

    /**
     * @param array<string, string> $renamed
     */
    private function getStoredName(
        string $written,
        array $renamed
    ): string {
        $name = strtoupper($written);
        if (isset($renamed[$name])) {
            return $renamed[$name];
        }

        return $name;
    }

    /**
     * Columns that have another name in the tables of Exponential this statement uses.
     *
     * @param list<array{string, string}> $tokens
     *
     * @return array<string, string>
     */
    private function getRenamedColumns(array $tokens): array
    {
        $renamed = [];
        foreach ($tokens as [$type, $text]) {
            if ($type !== 'word' && $type !== 'quoted') {
                continue;
            }

            foreach ($this->renamedColumns[strtolower(trim($text, '"`'))] ?? [] as $column => $name) {
                $renamed[strtoupper($column)] = strtoupper($name);
            }
        }

        return $renamed;
    }

    /**
     * @param list<array{string, string}> $tokens
     */
    private function findInsertTable(array $tokens): ?string
    {
        $isNext = false;
        foreach ($tokens as [$type, $text]) {
            if ($isNext && ($type === 'word' || $type === 'name')) {
                return strtoupper(trim($text, '"'));
            }

            if ($type === 'word' && strtoupper($text) === 'INTO') {
                $isNext = true;
            }
        }

        return null;
    }

    /**
     * Oracle before 23ai takes 1,000 values in a list: x IN (1, ..., 1001) becomes (x IN (1, ...) OR x IN (1001)).
     *
     * @param list<array{string, string}> $tokens
     *
     * @return list<array{string, string}>
     */
    private function splitLongLists(array $tokens): array
    {
        $result = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $result[] = $tokens[$i];
            if ($tokens[$i][0] !== 'word' || strtoupper($tokens[$i][1]) !== 'IN') {
                continue;
            }

            $list = $this->readList($tokens, $i + 1);
            if ($list === null || count($list[0]) <= self::MAX_LIST_LENGTH) {
                continue;
            }

            [$values, $end] = $list;
            $operand = $this->popOperand($result);
            if ($operand === null) {
                continue;
            }

            [$column, $operator, $isNegated] = $operand;
            $result[] = ['operator', '('];
            foreach (array_chunk($values, self::MAX_LIST_LENGTH) as $number => $chunk) {
                if ($number > 0) {
                    array_push($result, ['space', ' '], ['word', $isNegated ? 'AND' : 'OR'], ['space', ' ']);
                }
                array_push($result, ...$column, ...$operator, ...[['space', ' '], ['operator', '(']]);
                foreach ($chunk as $position => $value) {
                    if ($position > 0) {
                        $result[] = ['operator', ','];
                    }
                    $result[] = $value;
                }
                $result[] = ['operator', ')'];
            }
            $result[] = ['operator', ')'];
            $i = $end;
        }

        return $result;
    }

    /**
     * Reads a list of plain values. Null when there is anything else in the parentheses.
     *
     * @param list<array{string, string}> $tokens
     *
     * @return array{list<array{string, string}>, int}|null values and position of the closing parenthesis
     */
    private function readList(
        array $tokens,
        int $position
    ): ?array {
        $values = [];
        $isOpen = false;
        for ($count = count($tokens); $position < $count; ++$position) {
            [$type, $text] = $tokens[$position];
            if ($type === 'space' || ($isOpen && $text === ',')) {
                continue;
            }

            if (!$isOpen) {
                if ($text !== '(') {
                    return null;
                }
                $isOpen = true;
            } elseif ($text === ')' && $type === 'operator') {
                return [$values, $position];
            } elseif (in_array($type, ['named', 'positional', 'number', 'text'], true)) {
                $values[] = $tokens[$position];
            } else {
                return null;
            }
        }

        return null;
    }

    /**
     * Takes "column IN" or "column NOT IN" from the end of the tokens.
     *
     * @param list<array{string, string}> $tokens
     *
     * @return array{list<array{string, string}>, list<array{string, string}>, bool}|null column, operator, whether it is NOT IN
     */
    private function popOperand(array &$tokens): ?array
    {
        $position = count($tokens) - 2;
        $skipSpace = static function () use (&$position, &$tokens): void {
            while ($position >= 0 && $tokens[$position][0] === 'space') {
                --$position;
            }
        };

        $skipSpace();
        $isNegated = $position >= 0 && strtoupper($tokens[$position][1]) === 'NOT';
        if ($isNegated) {
            --$position;
            $skipSpace();
        }

        $end = $position;
        while ($position >= 0) {
            [$type, $text] = $tokens[$position];
            if ($type !== 'word' && $type !== 'name') {
                return null;
            }
            if ($position === 0 || $tokens[$position - 1][1] !== '.') {
                break;
            }
            $position -= 2;
        }

        if ($position < 0) {
            return null;
        }

        $column = array_slice($tokens, $position, $end - $position + 1);
        array_splice($tokens, $position);

        return [
            $column,
            $isNegated
                ? [['space', ' '], ['word', 'NOT'], ['space', ' '], ['word', 'IN']]
                : [['space', ' '], ['word', 'IN']],
            $isNegated,
        ];
    }

    /**
     * @param list<array{string, string}> $tokens
     *
     * @return list<string|OracleSqlParameter>
     */
    private function createParts(
        array $tokens,
        bool $isData
    ): array {
        $parts = [];
        $sql = '';
        $positionals = 0;
        $depth = 0;
        /** @var array<int, bool> $isAssignment whether = gives a column its value, per depth of parentheses */
        $isAssignment = [0 => false];
        // comparison that waits for its right side, with the spaces behind it
        $comparison = null;
        $spaces = '';

        foreach ($tokens as [$type, $text]) {
            if ($type === 'space' && $comparison !== null) {
                $spaces .= $text;
                continue;
            }

            if ($type === 'named' || $type === 'positional') {
                $key = $type === 'named' ? substr($text, 1) : ++$positionals;
                $parts[] = $sql;
                $parts[] = new OracleSqlParameter($key, ($type === 'named' ? 'b_' : 'p') . $key, $comparison);
                $sql = '';
                $comparison = null;
                $spaces = '';
                continue;
            }

            if ($comparison !== null) {
                $isEmptyText = $type === 'text' && $text === "''";
                $sql .= $isEmptyText ? OracleSqlParameter::compareWithEmptyText($comparison) : $comparison . $spaces;
                $comparison = null;
                $spaces = '';
                if ($isEmptyText) {
                    continue;
                }
            }

            if ($type === 'word') {
                $word = strtoupper($text);
                if ($word === 'SET') {
                    $isAssignment[$depth] = true;
                } elseif ($word === 'WHERE') {
                    $isAssignment[$depth] = false;
                }
            } elseif ($type === 'operator') {
                if ($text === '(') {
                    $isAssignment[++$depth] = false;
                } elseif ($text === ')') {
                    $depth = max(0, $depth - 1);
                } elseif (
                    $isData && ($text === '<>' || $text === '!=' || ($text === '=' && !$isAssignment[$depth]))
                ) {
                    $comparison = $text;
                    continue;
                }
            }

            $sql .= $text;
        }

        $parts[] = $sql . ($comparison ?? '');

        return $parts;
    }
}
