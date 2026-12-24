<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use MysqlShim\QueryException;
use MysqlShim\SchemaChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemaChangesTest extends TestCase
{
    /** A table that three others reference, each with another rule. */
    private static function family(): Engine
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        foreach ([
            'CREATE TABLE p (id INT NOT NULL AUTO_INCREMENT, n VARCHAR(20) NOT NULL DEFAULT \'x\', up INT DEFAULT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT p_up FOREIGN KEY (up) REFERENCES p (id)) ENGINE = InnoDB',
            'CREATE TABLE c (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id), CONSTRAINT c_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE)',
            'CREATE TABLE s (id INT NOT NULL, pid INT DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT s_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE SET NULL)',
            'CREATE TABLE r (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id), CONSTRAINT r_pid FOREIGN KEY (pid) REFERENCES p (id))',
            'CREATE TABLE lone (id INT NOT NULL, pid INT DEFAULT NULL, PRIMARY KEY (id))',
            "INSERT INTO p (n) VALUES ('a'), ('b')",
            'UPDATE p SET up = 1 WHERE id = 2',
            'INSERT INTO c VALUES (1, 1), (2, 2)',
            'INSERT INTO s VALUES (1, 1), (2, 2)',
            'INSERT INTO r VALUES (1, 1), (2, 2)',
            'INSERT INTO lone VALUES (1, 1), (2, 99)',
        ] as $sql) {
            $engine->query($sql);
        }

        return $engine;
    }

    /** @return list<list<mixed>> */
    private static function rows(Engine $engine, string $sql): array
    {
        return $engine->query($sql)->rows;
    }

    private static function assertFamilyIsWhole(Engine $engine): void
    {
        foreach (['c', 's', 'r'] as $table) {
            self::assertSame([[1, 1], [2, 2]], self::rows($engine, "SELECT id, pid FROM $table ORDER BY id"), $table);
        }
        self::assertSame([[1, null], [2, 1]], self::rows($engine, 'SELECT id, up FROM p ORDER BY id'));
        self::assertForeignKeysWork($engine);
    }

    private static function assertForeignKeysWork(Engine $engine): void
    {
        try {
            $engine->query('INSERT INTO c VALUES (50, 50)');
            self::fail('A row without a parent must be refused.');
        } catch (QueryException $e) {
            self::assertSame('23000', $e->sqlState);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function rebuilds(): iterable
    {
        yield 'add a column' => ['ALTER TABLE p ADD COLUMN extra INT DEFAULT NULL'];
        yield 'change a type' => ['ALTER TABLE p CHANGE n n VARCHAR(190) NOT NULL'];
        yield 'add an index' => ['ALTER TABLE p ADD INDEX n_idx (n)'];
        yield 'convert the character set' => ['ALTER TABLE p CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'];
        yield 'optimize' => ['OPTIMIZE TABLE p'];
        yield 'repair' => ['REPAIR TABLE p'];
    }

    #[DataProvider('rebuilds')]
    public function testRebuildingATableKeepsTheRowsThatReferenceIt(string $sql): void
    {
        $engine = self::family();

        $engine->query($sql);

        self::assertFamilyIsWhole($engine);
    }

    #[DataProvider('rebuilds')]
    public function testItCommitsTheOpenTransactionFirst(string $sql): void
    {
        $engine = self::family();
        $engine->query('START TRANSACTION');
        $engine->query("INSERT INTO p (n) VALUES ('c')");
        self::assertTrue($engine->inTransaction());

        $engine->query($sql);

        self::assertFalse($engine->inTransaction());
        $engine->query('ROLLBACK');
        self::assertSame([['a'], ['b'], ['c']], self::rows($engine, 'SELECT n FROM p ORDER BY id'));
        self::assertSame([[2, 2, 2]], self::rows($engine, 'SELECT (SELECT COUNT(pid) FROM c), (SELECT COUNT(pid) FROM s), (SELECT COUNT(pid) FROM r)'));
        self::assertForeignKeysWork($engine);
    }

    public function testCreatingAndDroppingCommitTooUnlessTheTableIsTemporary(): void
    {
        foreach ([
            'CREATE TABLE other (id INT)' => 3,
            'DROP TABLE lone' => 3,
            'TRUNCATE lone' => 3,
            'CREATE TEMPORARY TABLE other (id INT)' => 2,
            'create temporary table other as select id from p' => 2,
        ] as $sql => $rows) {
            $engine = self::family();
            $engine->query('START TRANSACTION');
            $engine->query("INSERT INTO p (n) VALUES ('c')");
            $engine->query($sql);
            $engine->query('ROLLBACK');

            self::assertSame([[$rows]], self::rows($engine, 'SELECT COUNT(*) FROM p'), $sql);
        }
    }

    public function testAChangeThatFailsLeavesTheForeignKeysOn(): void
    {
        $engine = self::family();

        try {
            $engine->query('ALTER TABLE p ADD COLUMN n INT');
            self::fail('There is one already.');
        } catch (QueryException) {
            self::assertFamilyIsWhole($engine);
        }
    }

    public function testAReferencedTableIsNeitherDroppedNorEmptied(): void
    {
        foreach ([
            'DROP TABLE p' => ["Cannot drop table 'p' referenced by a foreign key constraint 'c_pid' on table 'c'.", 3730, 'HY000'],
            'DROP TABLE IF EXISTS lone, `p`, c, S;' => ["Cannot drop table 'p' referenced by a foreign key constraint 'r_pid' on table 'r'.", 3730, 'HY000'],
            'TRUNCATE TABLE p' => ['Cannot truncate a table referenced in a foreign key constraint (`c`, CONSTRAINT `c_pid`)', 1701, '42000'],
            'truncate `moodle`.`p`' => ['Cannot truncate a table referenced in a foreign key constraint (`c`, CONSTRAINT `c_pid`)', 1701, '42000'],
        ] as $sql => [$message, $errno, $sqlState]) {
            $engine = self::family();
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([$message, $errno, $sqlState], [$e->getMessage(), $e->errno, $e->sqlState]);
            }
            self::assertFamilyIsWhole($engine);
            self::assertSame([[2]], self::rows($engine, 'SELECT COUNT(*) FROM lone'));
        }
    }

    public function testAFamilyCanBeDroppedTogether(): void
    {
        $engine = self::family();
        $engine->query('DROP TABLE P, c, s, r');
        self::assertSame([['lone']], self::rows($engine, 'SHOW TABLES'));

        // One that only references itself can be emptied.
        $engine->query('CREATE TABLE p (id INT NOT NULL, up INT, PRIMARY KEY (id), CONSTRAINT p_up FOREIGN KEY (up) REFERENCES p (id))');
        $engine->query('INSERT INTO p VALUES (1, NULL), (2, 1)');
        $engine->query('TRUNCATE p');
        self::assertSame([[0]], self::rows($engine, 'SELECT COUNT(*) FROM p'));
    }

    public function testForeignKeysCanBeTurnedOff(): void
    {
        foreach (['0' => '1', 'OFF' => 'ON', "'0'" => 'DEFAULT', '@@foreign_key_checks - 1' => '1'] as $off => $on) {
            $engine = self::family();
            $engine->query('SET FOREIGN_KEY_CHECKS = 1');
            $engine->query('SET SESSION foreign_key_checks = ' . $off);

            $engine->query('INSERT INTO c VALUES (3, 77)');
            $engine->query('DROP TABLE p');
            self::assertSame([[1, 1], [2, 2], [3, 77]], self::rows($engine, 'SELECT id, pid FROM c ORDER BY id'), (string) $off);
            self::assertSame([[1, 1], [2, 2]], self::rows($engine, 'SELECT id, pid FROM s ORDER BY id'), (string) $off);
            $engine->query('CREATE TABLE p (id INT NOT NULL, PRIMARY KEY (id))');
            $engine->query('TRUNCATE p');
            self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM c'), (string) $off);

            $engine->query('SET foreign_key_checks = ' . $on);
            self::assertForeignKeysWork($engine);
        }
    }

    public function testADumpCanSaveAndRestoreTheSetting(): void
    {
        $engine = self::family();
        $engine->query('SET @OLD_CHECKS = @@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS = 0');
        $engine->query('INSERT INTO c VALUES (3, 77)');
        $engine->query('SET FOREIGN_KEY_CHECKS = @OLD_CHECKS');

        self::assertForeignKeysWork($engine);
    }

    public function testTurningThemOffInsideATransactionWaitsForItsEnd(): void
    {
        $engine = self::family();
        $engine->query('START TRANSACTION');
        $engine->query('SET foreign_key_checks = 0');
        $engine->query('ALTER TABLE p ADD COLUMN extra INT');
        $engine->query('INSERT INTO c VALUES (3, 77)');
        $engine->query('START TRANSACTION');
        $engine->query('SET foreign_key_checks = 1');
        $engine->query('COMMIT');

        self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM c'));
        self::assertForeignKeysWork($engine);

        // A statement that ends the transaction already finds them off.
        $engine->query('START TRANSACTION');
        $engine->query('SET foreign_key_checks = 0');
        $engine->query('DROP TABLE p');
        self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM c'));
    }

    public function testAForeignKeyIsAddedOnlyIfTheRowsRespectIt(): void
    {
        $engine = self::family();
        $add = 'ALTER TABLE lone ADD CONSTRAINT lone_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE';
        try {
            $engine->query($add);
            self::fail('One row has no parent.');
        } catch (QueryException $e) {
            self::assertSame(['23000', 1452], [$e->sqlState, $e->errno]);
        }
        self::assertStringNotContainsString('lone_pid', (string) self::rows($engine, 'SHOW CREATE TABLE lone')[0][1]);
        self::assertFalse($engine->inTransaction());
        self::assertFamilyIsWhole($engine);

        $engine->query('SET foreign_key_checks = 0');
        $engine->query($add);
        $engine->query('SET foreign_key_checks = 1');
        // The row that was let in does not stop the changes that come later.
        $engine->query('ALTER TABLE lone ADD COLUMN boss INT DEFAULT NULL');
        $engine->query('ALTER TABLE `lone` ADD CONSTRAINT lone_boss FOREIGN KEY (boss) REFERENCES p (id)');
        self::assertSame([[1, 1, null], [2, 99, null]], self::rows($engine, 'SELECT * FROM lone ORDER BY id'));

        $engine->query('DELETE FROM r');
        $engine->query('UPDATE p SET up = NULL');
        $engine->query('DELETE FROM p WHERE id = 1');
        self::assertSame([[2, 99, null]], self::rows($engine, 'SELECT * FROM lone'));
    }

    public function testATableIsCreatedLikeAnother(): void
    {
        $engine = self::family();
        $engine->query('CREATE TABLE p2 LIKE p');
        $engine->query('CREATE TABLE IF NOT EXISTS moodle.p2 (LIKE lone)');
        $engine->query('CREATE TEMPORARY TABLE IF NOT EXISTS lone (LIKE `moodle`.`p`)');

        $definition = (string) self::rows($engine, 'SHOW CREATE TABLE p2')[0][1];
        self::assertStringStartsWith("CREATE TABLE `p2` (\n  `id` int NOT NULL AUTO_INCREMENT,\n  `n` varchar(20) NOT NULL DEFAULT 'x',", $definition);
        self::assertStringNotContainsString('FOREIGN KEY', $definition);
        self::assertStringNotContainsString('AUTO_INCREMENT=', $definition);
        self::assertSame([], self::rows($engine, 'SELECT * FROM p2'));
        self::assertSame(1, $engine->query("INSERT INTO p2 (up) VALUES (99)")->insertId);
        self::assertSame([[1, 'x', 99]], self::rows($engine, 'SELECT * FROM p2'));
        self::assertSame([], self::rows($engine, 'SELECT n FROM lone'));

        foreach (['CREATE TABLE p2 LIKE lone' => 1050, 'CREATE TABLE p3 LIKE nobody' => 1146] as $sql => $errno) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame($errno, $e->errno, $sql);
            }
        }
    }

    public function testATableIsFilledFromAQuery(): void
    {
        $engine = self::family();

        self::assertSame(2, $engine->query('CREATE TEMPORARY TABLE t1 (`id` INT, PRIMARY KEY (`id`)) AS SELECT MIN(id) AS id FROM p GROUP BY n')->affectedRows);
        self::assertSame([[1], [2]], self::rows($engine, 'SELECT id FROM t1 ORDER BY id'));

        self::assertSame(2, $engine->query("CREATE TABLE t2 (z INT, INDEX i (id)) ENGINE = InnoDB SELECT id, n, id * 1.5 AS f, 'q' AS q, NULL AS e, id + 1 FROM p;")->affectedRows);
        self::assertSame([[null, 1, 'a', 1.5, 'q', null, 2], [null, 2, 'b', 3.0, 'q', null, 3]], self::rows($engine, 'SELECT * FROM t2 ORDER BY id'));
        $definition = (string) self::rows($engine, 'SHOW CREATE TABLE t2')[0][1];
        foreach (['`z` int', '`id` int', '`n` varchar(20)', '`f` double', '`q` longtext', '`e` longtext', '`id + 1` bigint', 'KEY `i` (`id`)'] as $part) {
            self::assertStringContainsString($part, $definition);
        }

        self::assertSame(1, $engine->query('CREATE TABLE t3 AS ((SELECT * FROM lone WHERE pid > 1))')->affectedRows);
        self::assertSame([[2, 99]], self::rows($engine, 'SELECT * FROM t3'));
        // All the columns are listed already.
        $engine->query('CREATE TABLE t4 (id BIGINT, pid BIGINT) AS SELECT pid, id FROM lone WHERE id = 2');
        self::assertSame([[2, 99]], self::rows($engine, 'SELECT id, pid FROM t4'));
        // It is there: nothing happens.
        self::assertSame(0, $engine->query('CREATE TABLE IF NOT EXISTS T3 AS SELECT id FROM p')->affectedRows);
        self::assertSame([[2, 99]], self::rows($engine, 'SELECT * FROM t3'));
    }

    public function testTheCopiedColumnsKeepTheirCollation(): void
    {
        $engine = self::family();
        $engine->query('CREATE TABLE w (word VARCHAR(9) COLLATE utf8mb4_bin, `odd``name` INT)');
        $engine->query("INSERT INTO w VALUES ('a', 1), ('A', 2)");
        $engine->query('CREATE TABLE w2 AS SELECT * FROM w');

        self::assertSame([[1]], self::rows($engine, "SELECT `odd``name` FROM w2 WHERE word = 'a'"));
    }

    public function testRepeatedKeysInACopy(): void
    {
        $select = ' AS SELECT 1 AS id, 5 AS v UNION ALL SELECT 1, 6';
        $engine = self::family();
        try {
            $engine->query('CREATE TABLE k (id INT PRIMARY KEY, v INT)' . $select);
            self::fail('The key is repeated.');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->errno);
        }
        try {
            $engine->query('CREATE TEMPORARY TABLE k (id INT PRIMARY KEY, v INT)' . $select);
            self::fail('The key is repeated.');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->errno);
        }
        // Neither of them left a table behind.
        $engine->query('CREATE TABLE k (id INT PRIMARY KEY, v INT) IGNORE' . $select);
        self::assertSame([[1, 5]], self::rows($engine, 'SELECT * FROM k'));
        $engine->query('DROP TABLE k');
        $engine->query('CREATE TABLE k (id INT PRIMARY KEY, v INT) REPLACE' . $select);
        self::assertSame([[1, 6]], self::rows($engine, 'SELECT * FROM k'));

        try {
            $engine->query('CREATE TABLE k2 AS SELECT id, id FROM p');
            self::fail('The name is repeated.');
        } catch (QueryException $e) {
            self::assertSame([1060, '42S21', "Duplicate column name 'id'"], [$e->errno, $e->sqlState, $e->getMessage()]);
        }
    }

    public function testAColumnMayBeCalledLikeAKeyword(): void
    {
        $engine = self::family();
        $engine->query("CREATE TABLE words (`select` INT, `like` VARCHAR(9) DEFAULT 'a', CHECK (`like` LIKE 'a%'))");
        $engine->query('INSERT INTO words (`select`) VALUES (1)');

        self::assertSame([[1, 'a']], self::rows($engine, 'SELECT * FROM words'));
    }

    public function testSeveralTablesSwapTheirNames(): void
    {
        $engine = self::family();
        $engine->query('CREATE TABLE lone_new LIKE lone');
        $engine->query('INSERT INTO lone_new VALUES (7, 7)');

        $engine->query('RENAME TABLE `lone` TO `lone_old`, moodle.lone_new TO lone, p TO q;');

        self::assertSame([[7, 7]], self::rows($engine, 'SELECT * FROM lone'));
        self::assertSame([[1, 1], [2, 99]], self::rows($engine, 'SELECT * FROM lone_old'));
        self::assertSame([[1, null], [2, 1]], self::rows($engine, 'SELECT id, up FROM q ORDER BY id'));
        self::assertSame([[2]], self::rows($engine, 'SELECT COUNT(*) FROM c'));
        self::assertForeignKeysWork($engine);
    }

    public function testRenamingIsAllOrNothing(): void
    {
        foreach ([
            'RENAME TABLE lone TO z, nobody TO y' => ["Table 'nobody' doesn't exist", 1146, '42S02'],
            'RENAME TABLE lone TO z, r TO C' => ["Table 'C' already exists", 1050, '42S01'],
        ] as $sql => [$message, $errno, $sqlState]) {
            $engine = self::family();
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([$message, $errno, $sqlState], [$e->getMessage(), $e->errno, $e->sqlState]);
            }
            self::assertSame([[2]], self::rows($engine, 'SELECT COUNT(*) FROM lone'));
        }
    }

    public function testATemporaryTableIsRenamed(): void
    {
        // The index of suggestions of Omeka's AdvancedSearch module does this.
        $engine = self::family();
        $engine->query('CREATE TEMPORARY TABLE merged (id INT PRIMARY KEY AUTO_INCREMENT, word VARCHAR(9), UNIQUE (word))');
        $engine->query("INSERT INTO merged (word) VALUES ('a'), ('b')");
        $engine->query('CREATE TEMPORARY TABLE other (id INT)');

        // A table with the same name that is not temporary does not matter: the temporary one hides it.
        $engine->query('ALTER TABLE merged RENAME TO p');
        $engine->query("INSERT INTO p (word) VALUES ('c')");
        self::assertSame([[1, 'a'], [2, 'b'], [3, 'c']], self::rows($engine, 'SELECT id, word FROM p ORDER BY id'));
        foreach ([
            "INSERT INTO p (word) VALUES ('c')" => 1062,
            'SELECT 1 FROM merged' => 1146,
            'ALTER TABLE p RENAME TO Other' => 1050,
        ] as $sql => $errno) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame($errno, $e->errno, $sql);
            }
        }

        // The next one finds the table that was there.
        $engine->query('ALTER TABLE p RENAME AS words');
        self::assertSame([[1, null], [2, 1]], self::rows($engine, 'SELECT id, up FROM p ORDER BY id'));
        self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM words'));
        self::assertForeignKeysWork($engine);
    }

    public function testARenameAmongOtherChangesIsRefused(): void
    {
        $engine = self::family();
        try {
            $engine->query('ALTER TABLE lone ADD COLUMN x INT, RENAME TO alone');
            self::fail('The name would not change.');
        } catch (QueryException $e) {
            self::assertSame([1235, '42000'], [$e->errno, $e->sqlState]);
            self::assertStringContainsString('RENAME TO', $e->getMessage());
        }
        self::assertSame([[1, 1], [2, 99]], self::rows($engine, 'SELECT * FROM lone'));
        $engine->query('ALTER TABLE lone RENAME INDEX nothing TO something');
    }

    public function testTheVerbsItHandles(): void
    {
        foreach (['CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME', 'OPTIMIZE', 'REPAIR'] as $verb) {
            self::assertTrue(SchemaChanges::handles($verb), $verb);
        }
        self::assertFalse(SchemaChanges::handles('INSERT'));
        self::assertFalse(SchemaChanges::handles('ANALYZE'));
    }

    public function testAGeneratedColumnIsRefused(): void
    {
        $engine = self::family();
        foreach ([
            'CREATE TABLE g (a INT, b INT GENERATED ALWAYS AS (a * 2) STORED)', 'CREATE TABLE g (a INT, b INT AS (a + 1))',
            'ALTER TABLE parent ADD COLUMN g INT AS (id + 1) VIRTUAL',
        ] as $sql) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([1235, '42000'], [$e->errno, $e->sqlState], $sql);
            }
        }
        // AS and a parenthesis, and nothing generated.
        $engine->query('CREATE TABLE g AS (SELECT 1 AS a)');
        self::assertSame([['1']], array_map(static fn (array $row): array => array_map(strval(...), $row), self::rows($engine, 'SELECT a FROM g')));
    }

    public function testTheColumnsOfATableTakeItsCollation(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE c (a VARCHAR(9), b VARCHAR(9) COLLATE utf8mb4_unicode_ci, d VARCHAR(9) CHARACTER SET utf8mb4) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $engine->query('ALTER TABLE c ADD COLUMN e VARCHAR(9)');
        $engine->query("INSERT INTO c VALUES ('x', 'x', 'x', 'x')");
        // The one of the first column is not the one of the table.
        $engine->query('CREATE TABLE d (a VARCHAR(9) COLLATE utf8mb4_bin, b VARCHAR(9))');
        $engine->query("INSERT INTO d VALUES ('x', 'x')");

        self::assertSame([[0, 1, 1, 0]], self::rows($engine, "SELECT a = 'X', b = 'X', d = 'X', e = 'X' FROM c"));
        self::assertSame([[0, 1]], self::rows($engine, "SELECT a = 'X', b = 'X' FROM d"));
        $collations = self::rows($engine, "SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_NAME = 'c' ORDER BY ORDINAL_POSITION");
        self::assertSame(['utf8mb4_bin', 'utf8mb4_unicode_ci', 'utf8mb4_bin'], [$collations[0][0], $collations[1][0], $collations[3][0]]);
    }
}
