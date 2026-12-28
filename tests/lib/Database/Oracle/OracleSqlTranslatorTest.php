<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\Database\Oracle;

use Ibexa\DoctrineSchema\Database\Oracle\OracleSqlTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OracleSqlTranslator::class)]
final class OracleSqlTranslatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideStatements(): iterable
    {
        yield 'quoted names are stored in capitals' => [
            'SELECT "id" FROM "ibexa_content"',
            'SELECT "ID" FROM "IBEXA_CONTENT"',
        ];
        yield 'reserved column names are quoted' => [
            'SELECT f.size, mode FROM t f WHERE level = 1',
            'SELECT f."SIZE", "MODE" FROM t f WHERE "LEVEL" = 1',
        ];
        yield 'columns of an INSERT' => [
            'INSERT INTO t (id, group, size) VALUES (?, ?, ?)',
            'INSERT INTO t (id, "GROUP", "SIZE") VALUES (:p1, :p2, :p3)',
        ];
        yield 'a type is no name' => [
            'SELECT CAST(x AS NUMBER) AS number FROM t',
            'SELECT CAST(x AS NUMBER) AS "NUMBER" FROM t',
        ];
        yield 'reserved parameter names' => [
            'SELECT id FROM t WHERE a = :user AND b > :group',
            'SELECT id FROM t WHERE a = :b_user AND b > :b_group',
        ];
        yield 'a text is left alone' => [
            "SELECT id FROM t WHERE a = 'size ? :x \"y\" it''s'",
            "SELECT id FROM t WHERE a = 'size ? :x \"y\" it''s'",
        ];
        yield 'comparison with an empty text' => [
            "SELECT id FROM t WHERE a = '' AND b <> ''",
            'SELECT id FROM t WHERE a  IS NULL AND b  IS NOT NULL',
        ];
        yield 'an empty text as a value' => [
            "UPDATE t SET a = '' WHERE b = ''",
            "UPDATE t SET a = '' WHERE b  IS NULL",
        ];
        yield 'alias of a table' => [
            'SELECT 1 FROM (SELECT x.id AS y FROM t AS x INNER JOIN u AS z ON z.id = x.id) as V',
            'SELECT 1 FROM (SELECT x.id AS y FROM t  x INNER JOIN u  z ON z.id = x.id)  V',
        ];
        yield 'and of bits' => [
            'SELECT id FROM t v WHERE v.language_mask & n.language_id > 0 AND (a & :id) <> 0',
            'SELECT id FROM t v WHERE BITAND(v.language_mask, n.language_id) > 0 AND (BITAND(a, :b_id)) <> 0',
        ];
        yield 'bits taken away' => [
            'UPDATE t SET lang_mask = lang_mask & ~ 4 WHERE lang_mask & ~ 4 <> 0',
            'UPDATE t SET lang_mask = BITAND(lang_mask, (-1 - 4)) WHERE BITAND(lang_mask, (-1 - 4)) <> 0',
        ];
        yield 'or of bits' => [
            'SELECT CASE WHEN a = 1 THEN (CAST(:id AS NUMBER) | 1) ELSE b | c & 2 END FROM t',
            'SELECT CASE WHEN a = 1 THEN ((CAST(:b_id AS NUMBER) + 1 - BITAND(CAST(:b_id AS NUMBER), 1)))'
            . ' ELSE (b + BITAND(c, 2) - BITAND(b, BITAND(c, 2))) END FROM t',
        ];
        yield 'joined texts are no bits' => ['SELECT a || b FROM t', 'SELECT a || b FROM t'];
        yield 'SELECT without a table' => ['SELECT 1', 'SELECT 1 FROM DUAL'];
        yield 'truth values' => ['SELECT id FROM t WHERE a = true', 'SELECT id FROM t WHERE a = 1'];
        yield 'semicolon at the end' => ['DELETE FROM t;', 'DELETE FROM t'];
        yield 'column names of Exponential' => [
            'SELECT size FROM ezdbfile',
            'SELECT FILESIZE FROM ezdbfile',
        ];
        yield 'the same column elsewhere' => [
            'SELECT contentobject_attribute_version FROM ibexa_url_content_link',
            'SELECT contentobject_attribute_version FROM ibexa_url_content_link',
        ];
        yield 'definition of a table' => [
            'CREATE TABLE t (id NUMBER(10) NOT NULL, "size" NUMBER(20) DEFAULT 0)',
            'CREATE TABLE t (id NUMBER(10) NOT NULL, "SIZE" NUMBER(20) DEFAULT 0)',
        ];
        yield 'PL/SQL' => [
            'BEGIN size := 1; END;',
            'BEGIN size := 1; END;',
        ];
    }

    #[DataProvider('provideStatements')]
    public function testTranslate(
        string $sql,
        string $expected
    ): void {
        self::assertSame($expected, (new OracleSqlTranslator())->translate($sql)->toSql());
    }

    public function testParameterWithAnEmptyText(): void
    {
        $sql = (new OracleSqlTranslator())->translate('UPDATE t SET a = :x WHERE b = :x AND c <> ? AND d = ?');

        self::assertSame(['x' => 'b_x', 1 => 'p1', 2 => 'p2'], $sql->getBindNames());
        self::assertSame(
            'UPDATE t SET a = :b_x WHERE b  IS NULL AND c  IS NOT NULL AND d = :p2',
            $sql->toSql(['x' => true, 1 => true])
        );
        self::assertSame(['x' => 'b_x', 2 => 'p2'], $sql->getBindNames(['x' => true, 1 => true]));
    }

    public function testColumnNamesKeepTheCaseOfTheStatement(): void
    {
        $sql = (new OracleSqlTranslator())->translate('SELECT t.id AS ID_0, t.name, t.size AS fileSize FROM t');

        self::assertSame('ID_0', $sql->columnNames['ID_0']);
        self::assertSame('name', $sql->columnNames['NAME']);
        self::assertSame('fileSize', $sql->columnNames['FILESIZE']);
    }

    public function testRenamedColumnKeepsItsNameInTheResult(): void
    {
        $sql = (new OracleSqlTranslator())->translate('SELECT size FROM ezdbfile');

        self::assertSame('size', $sql->columnNames['FILESIZE']);
    }

    public function testInsertTable(): void
    {
        $translator = new OracleSqlTranslator();

        self::assertSame('IBEXA_URL', $translator->translate('INSERT INTO "ibexa_url" (id) VALUES (1)')->insertTable);
        self::assertSame('IBEXA_URL', $translator->translate('INSERT INTO ibexa_url (id) VALUES (1)')->insertTable);
        self::assertNull($translator->translate('SELECT id FROM ibexa_url')->insertTable);
    }

    public function testDictionaryViews(): void
    {
        $translator = new OracleSqlTranslator();

        self::assertTrue($translator->translate('SELECT TABLE_NAME FROM USER_TABLES')->readsDictionary);
        self::assertFalse($translator->translate('SELECT id FROM ibexa_user_setting')->readsDictionary);
    }

    public function testLongListsAreSplit(): void
    {
        $values = implode(', ', array_fill(0, 1001, '?'));
        $translator = new OracleSqlTranslator();

        $in = $translator->translate("SELECT id FROM t c WHERE c.id IN ($values) AND x = 1")->toSql();
        self::assertStringContainsString('WHERE (c.id IN (:p1,', $in);
        self::assertStringContainsString(':p1000) OR c.id IN (:p1001)) AND x = 1', $in);

        $notIn = $translator->translate("SELECT id FROM t c WHERE c.id NOT IN ($values)")->toSql();
        self::assertStringContainsString('WHERE (c.id NOT IN (:p1,', $notIn);
        self::assertStringEndsWith(':p1000) AND c.id NOT IN (:p1001))', $notIn);
    }
}
