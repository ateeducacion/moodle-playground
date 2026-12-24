<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use MysqlShim\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EngineTest extends TestCase
{
    private const USERS = 'CREATE TABLE mdl_user (id BIGINT(10) NOT NULL auto_increment, name VARCHAR(100) NOT NULL DEFAULT \'\','
        . ' note LONGTEXT, score DECIMAL(10,5) DEFAULT NULL, age INT, PRIMARY KEY (id), UNIQUE KEY mdl_user_name_uix (name)) ENGINE = InnoDB';

    private static function engine(array $options = []): Engine
    {
        return Engine::open(':memory:', $options + ['translator' => MYSQL_SHIM_TRANSLATOR]);
    }

    private static function withUsers(array $options = []): Engine
    {
        $engine = self::engine($options);
        $engine->query(self::USERS);

        return $engine;
    }

    public function testConfiguredVariablesAreAnswered(): void
    {
        $engine = self::engine(['variables' => ['max_allowed_packet' => 123]]);

        self::assertSame([['123']], $engine->query('SELECT @@max_allowed_packet')->rows);
        self::assertSame(1, $engine->stats()['canned']);
    }

    public function testACommentIsAStatementAndABlankIsNot(): void
    {
        foreach (['-- x', "/* x */\n", '# x', '/* x */;'] as $sql) {
            $result = self::engine()->query($sql);
            self::assertFalse($result->hasRows, $sql);
            self::assertSame(0, $result->affectedRows, $sql);
        }
        foreach (['', " \r\n\t", ';'] as $sql) {
            try {
                self::engine()->query($sql);
                self::fail('A blank must be refused.');
            } catch (QueryException $e) {
                self::assertSame(['Query was empty', '42000', 1065], [$e->getMessage(), $e->sqlState, $e->errno]);
            }
        }
    }

    public function testTheTablesAboutWhatDoesNotExistAreEmpty(): void
    {
        $engine = self::engine();

        self::assertSame([], $engine->query("SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'moodle'")->rows);
        foreach (['TRIGGERS' => 22, 'VIEWS' => 10, 'EVENTS' => 24, 'PARAMETERS' => 16, 'routines' => 31] as $table => $columns) {
            $result = $engine->query('SELECT * FROM information_schema.' . $table);
            self::assertSame([], $result->rows, $table);
            self::assertCount($columns, $result->columns, $table);
        }
        self::assertSame([[0]], $engine->query('SELECT COUNT(*) FROM `information_schema`.`views` AS v WHERE v.TABLE_SCHEMA = DATABASE()')->rows);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function mistakes(): iterable
    {
        yield 'a column that does not exist' => ['SELECT nope FROM mdl_user', 1054, '42S22'];
        yield 'a column in two tables' => ['SELECT name FROM mdl_user a, mdl_user b', 1052, '23000'];
        yield 'a function that does not exist' => ['SELECT NOPE(1)', 1305, '42000'];
        yield 'an index that does not exist' => ['DROP INDEX nope ON mdl_user', 1091, '42000'];
        yield 'something that does not parse' => ['SELECT 1 FROM', 1064, '42000'];
        yield 'a text in a number' => ["INSERT INTO mdl_user (name, age) VALUES ('x', 'abc')", 1366, 'HY000'];
        yield 'a parent that does not exist' => ['INSERT INTO child VALUES (99)', 1452, '23000'];
        yield 'a parent that will not exist' => ['UPDATE child SET parent_id = 99', 1452, '23000'];
        yield 'a parent that is needed' => ['DELETE FROM mdl_user', 1451, '23000'];
    }

    #[DataProvider('mistakes')]
    public function testMistakesHaveTheNumberOfMysql(string $sql, int $errno, string $sqlState): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE child (parent_id BIGINT NOT NULL, CONSTRAINT c FOREIGN KEY (parent_id) REFERENCES mdl_user (id)) ENGINE = InnoDB');
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query('INSERT INTO child VALUES (1)');

        try {
            $engine->query($sql);
            self::fail($sql);
        } catch (QueryException $e) {
            self::assertSame([$errno, $sqlState], [$e->errno, $e->sqlState], $e->getMessage());
        }
    }

    public function testAnyValueOfAGroup(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 5), ('eva', 6)");

        self::assertSame([['ANA', 5], ['EVA', 6]], $engine->query('SELECT ANY_VALUE(UPPER(name)) AS n, ANY_VALUE(age) FROM mdl_user GROUP BY name ORDER BY n')->rows);
    }

    public function testTheInsertIdIsReportedForInsertsAndReplacesOnly(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);

            self::assertSame(1, $engine->query("INSERT INTO mdl_user (name, age) VALUES ('five', 5)")->insertId);
            self::assertSame(0, $engine->query("UPDATE mdl_user SET age = 6 WHERE name = 'five'")->insertId);
            self::assertSame(0, $engine->query("UPDATE mdl_user SET age = 7 WHERE name = 'five' LIMIT 1")->insertId);
            self::assertSame(0, $engine->query("DELETE FROM mdl_user WHERE name = 'nobody'")->insertId);
            self::assertSame(9, $engine->query("REPLACE INTO mdl_user (id, name, age) VALUES (9, 'nine', 9)")->insertId);
            self::assertSame([[7]], $engine->query("SELECT age FROM mdl_user WHERE name = 'five'")->rows);
        }
    }

    public function testOpenRequiresTheTranslator(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"translator"');

        Engine::open(':memory:');
    }

    public function testOpenRejectsATranslatorPathThatIsNotAFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Engine::open(':memory:', ['translator' => __DIR__]);
    }

    public function testForeignKeysAreEnforcedBeforeTheTranslatorStarts(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'shim');
        try {
            $first = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $first->query('CREATE TABLE parent (id INT NOT NULL, PRIMARY KEY (id))');
            $first->query('CREATE TABLE child (id INT NOT NULL, parent_id INT, PRIMARY KEY (id),'
                . ' CONSTRAINT fk FOREIGN KEY (parent_id) REFERENCES parent (id) ON DELETE CASCADE)');
            $first->query('INSERT INTO parent (id) VALUES (1)');
            $first->query('INSERT INTO child (id, parent_id) VALUES (10, 1)');
            unset($first);

            $second = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $second->query('DELETE FROM parent WHERE id = 1');

            self::assertSame(['direct' => 1, 'translated' => 0, 'canned' => 0], $second->stats());
            self::assertSame([[0]], $second->query('SELECT COUNT(*) FROM child')->rows);
        } finally {
            unlink($file);
        }
    }

    public function testAColumnWithABinaryCollationIsCaseSensitive(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE property (id INT AUTO_INCREMENT NOT NULL, vocabulary_id INT NOT NULL,'
                . ' local_name VARCHAR(190) NOT NULL COLLATE `utf8mb4_bin`, label VARCHAR(255) NOT NULL,'
                . ' UNIQUE INDEX uniq_name (vocabulary_id, local_name), UNIQUE INDEX uniq_label (label), PRIMARY KEY(id))'
                . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

            $engine->query("INSERT INTO property (vocabulary_id, local_name, label) VALUES (4, 'givenName', 'Given name')");
            $engine->query("INSERT INTO property (vocabulary_id, local_name, label) VALUES (4, 'givenname', 'Given name 2')");

            self::assertSame([[1]], $engine->query("SELECT id FROM property WHERE local_name = 'givenName'")->rows);
            self::assertSame([[1], [2]], $engine->query("SELECT id FROM property WHERE label LIKE 'GIVEN%' ORDER BY id")->rows);
            self::assertSame([[1]], $engine->query("SELECT id FROM property WHERE label = 'GIVEN NAME'")->rows);
            try {
                $engine->query("INSERT INTO property (vocabulary_id, local_name, label) VALUES (5, 'other', 'GIVEN NAME')");
                self::fail('The other columns stay case-insensitive.');
            } catch (QueryException $e) {
                self::assertSame(1062, $e->errno);
            }
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function constraintProvider(): iterable
    {
        yield 'unique' => ["INSERT INTO mdl_user (name) VALUES ('ana')", 1062];
        yield 'primary key' => ["INSERT INTO mdl_user (id, name) VALUES (1, 'x')", 1062];
        yield 'not null' => ['INSERT INTO mdl_user (name) VALUES (NULL)', 1048];
        yield 'foreign key' => ['INSERT INTO child (id, parent_id) VALUES (1, 99)', 1452];
    }

    #[DataProvider('constraintProvider')]
    public function testBrokenConstraintsCarryTheMysqlErrorNumber(string $statement, int $errno): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE child (id INT NOT NULL, parent_id BIGINT, PRIMARY KEY (id),'
            . ' CONSTRAINT fk FOREIGN KEY (parent_id) REFERENCES mdl_user (id))');
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        try {
            $engine->query($statement);
            self::fail('The constraint must be enforced.');
        } catch (QueryException $e) {
            self::assertSame($errno, $e->errno);
            self::assertSame('23000', $e->sqlState);
        }
    }

    public function testTheEmulatedMysqlVersionCanBeChosen(): void
    {
        self::assertStringStartsWith('8.0.38-', self::engine()->query('SELECT VERSION()')->rows[0][0]);
        self::assertStringStartsWith('8.4.3-', self::engine(['mysql_version' => 80403])->query('SELECT VERSION()')->rows[0][0]);
    }

    public function testTheDatabaseNameCanBeChosen(): void
    {
        self::assertSame([['moodle']], self::engine()->query('SELECT DATABASE()')->rows);
        self::assertSame([['omeka']], self::engine(['database' => 'omeka'])->query('SELECT DATABASE()')->rows);
    }

    public function testPragmasAreAppliedAndTheJournalModeIsKept(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR, 'pragmas' => ['journal_mode=MEMORY', 'cache_size=-123']]);
            $engine->query('CREATE TABLE t (id INT)');

            self::assertSame('memory', $engine->pdo()->query('PRAGMA journal_mode')->fetchColumn());
            self::assertSame(-123, $engine->pdo()->query('PRAGMA cache_size')->fetchColumn());
            self::assertSame(\PDO::ERRMODE_EXCEPTION, $engine->pdo()->getAttribute(\PDO::ATTR_ERRMODE));
        } finally {
            unlink($file);
        }
    }

    public function testSelectReturnsColumnsAndRows(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 30)");
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('luis', 41)");

        $result = $engine->query('SELECT id, name, age FROM mdl_user ORDER BY id');

        self::assertTrue($result->hasRows);
        self::assertSame(['id', 'name', 'age'], $result->columns);
        self::assertSame([[1, 'ana', 30], [2, 'luis', 41]], $result->rows);
        self::assertSame(0, $result->affectedRows);
        self::assertSame(0, $result->insertId);
    }

    public function testEmptySelectStillReportsItsColumns(): void
    {
        $result = self::withUsers()->query('SELECT id, name AS n FROM mdl_user');

        self::assertTrue($result->hasRows);
        self::assertSame(['id', 'n'], $result->columns);
        self::assertSame([], $result->rows);
    }

    public function testWritesReportAffectedRowsAndInsertId(): void
    {
        $engine = self::withUsers();

        $first = $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $second = $engine->query("INSERT INTO mdl_user (name) VALUES ('luis'), ('eva')");
        $update = $engine->query("UPDATE mdl_user SET age = 5 WHERE id > 1");
        $delete = $engine->query('DELETE FROM mdl_user WHERE id = 1');

        self::assertFalse($first->hasRows);
        self::assertSame([], $first->columns);
        self::assertSame([1, 1], [$first->affectedRows, $first->insertId]);
        self::assertSame([2, 2], [$second->affectedRows, $second->insertId]);
        self::assertSame([2, 0], [$update->affectedRows, $update->insertId]);
        self::assertSame([1, 0], [$delete->affectedRows, $delete->insertId]);
        self::assertSame(['direct' => 4, 'translated' => 1, 'canned' => 0], $engine->stats());
    }

    public function testReadsDoNotLoadTheTranslator(): void
    {
        $pdo = self::withUsers()->pdo();
        $created = 0;
        $engine = new Engine($pdo, function (\PDO $pdo) use (&$created): \WP_MySQL_On_SQLite {
            ++$created;

            return new \WP_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=moodle', null, null, ['sqlite_pdo' => $pdo]);
        });

        $engine->query('SELECT COUNT(*) FROM mdl_user');
        $engine->query('DELETE FROM mdl_user WHERE id = 99');
        self::assertSame(0, $created);

        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");
        $engine->query('SHOW TABLES');
        self::assertSame(1, $created);
        self::assertSame(['direct' => 4, 'translated' => 1, 'canned' => 0], $engine->stats());
    }

    public function testStatementsSqliteCannotRunFallBackToTheTranslator(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        $ignored = $engine->query("INSERT IGNORE INTO mdl_user (name) VALUES ('ana')");
        $concat = $engine->query("SELECT CONCAT(name, '-', id) AS label FROM mdl_user");

        self::assertSame(0, $ignored->affectedRows);
        self::assertSame([['ana-1']], $concat->rows);
        self::assertSame(['direct' => 1, 'translated' => 3, 'canned' => 0], $engine->stats());
    }

    public function testSqliteErrorsOnTheDirectPathAreReportedByTheTranslator(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        try {
            $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
            self::fail('A duplicate key must be rejected.');
        } catch (QueryException $e) {
            self::assertSame('23000', $e->sqlState);
            self::assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }

        self::assertSame([[1]], $engine->query('SELECT COUNT(*) FROM mdl_user')->rows);
    }

    public function testMissingTableIsAMysqlError(): void
    {
        try {
            self::engine()->query('SELECT * FROM nope');
            self::fail('A missing table must be rejected.');
        } catch (QueryException $e) {
            self::assertSame('42S02', $e->sqlState);
            self::assertSame(1146, $e->errno);
            self::assertSame("Table 'nope' doesn't exist", $e->getMessage());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    public function testPassthroughCanBeDisabled(): void
    {
        $engine = self::withUsers(['passthrough' => false]);
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $rows = $engine->query('SELECT name FROM mdl_user')->rows;

        self::assertSame([['ana']], $rows);
        self::assertSame(['direct' => 0, 'translated' => 3, 'canned' => 0], $engine->stats());
    }

    /** @return iterable<string, array{string}> */
    public static function specialColumnProvider(): iterable
    {
        yield 'datetime' => ['d DATETIME NULL'];
        yield 'date' => ['d DATE NULL'];
        yield 'timestamp' => ['d TIMESTAMP NULL'];
        yield 'blob' => ['d LONGBLOB'];
        yield 'bit' => ['d BIT(1)'];
        yield 'on update' => ['d BIGINT, e DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'];
    }

    #[DataProvider('specialColumnProvider')]
    public function testTablesWithColumnsTheTranslatorCastsAreWrittenThroughIt(string $column): void
    {
        $engine = self::engine();
        $engine->query("CREATE TABLE t (id BIGINT NOT NULL auto_increment, n VARCHAR(10), $column, PRIMARY KEY (id))");

        $engine->query("INSERT INTO t (n) VALUES ('a')");
        $engine->query("UPDATE t SET n = 'b' WHERE id = 1");
        $engine->query('SELECT n FROM t');
        $engine->query('DELETE FROM t WHERE id = 1');

        self::assertSame(['direct' => 2, 'translated' => 3, 'canned' => 0], $engine->stats());
    }

    public function testPlainColumnTypesAreWrittenDirectly(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (id BIGINT NOT NULL auto_increment, a TINYINT, b SMALLINT, c MEDIUMINT, d INT, e BIGINT,'
            . ' f FLOAT, g DOUBLE, h DECIMAL(10,2), i CHAR(3), j VARCHAR(10), k TINYTEXT, l TEXT, m MEDIUMTEXT, n LONGTEXT,'
            . ' o JSON, PRIMARY KEY (id))');

        $engine->query("INSERT INTO t (a, j) VALUES (1, 'x')");

        self::assertSame(['direct' => 1, 'translated' => 1, 'canned' => 0], $engine->stats());
    }

    public function testListingTheAutoIncrementColumnGoesThroughTheTranslator(): void
    {
        $engine = self::withUsers();

        $result = $engine->query("INSERT INTO mdl_user (`ID`, name) VALUES (0, 'ana')");

        self::assertSame(1, $result->insertId);
        self::assertSame(['direct' => 0, 'translated' => 2, 'canned' => 0], $engine->stats());
    }

    public function testTemporaryTablesAreWrittenThroughTheTranslator(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TEMPORARY TABLE tmp (id BIGINT NOT NULL auto_increment, n VARCHAR(10), PRIMARY KEY (id))');

        $engine->query("INSERT INTO tmp (n) VALUES ('a')");

        self::assertSame([['a']], $engine->query('SELECT n FROM tmp')->rows);
        self::assertSame(['direct' => 1, 'translated' => 2, 'canned' => 0], $engine->stats());
    }

    public function testSchemaChangesAreNoticed(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query('ALTER TABLE mdl_user ADD born DATETIME NULL');
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");

        self::assertSame(['direct' => 1, 'translated' => 3, 'canned' => 0], $engine->stats());
    }

    /** @return iterable<string, array{string}> */
    public static function schemaStatementProvider(): iterable
    {
        yield 'create' => ['CREATE TABLE other (id INT)'];
        yield 'drop' => ['DROP TABLE IF EXISTS other'];
        yield 'truncate' => ['TRUNCATE TABLE mdl_user'];
        yield 'rename' => ['RENAME TABLE mdl_user TO mdl_user'];
        yield 'lowercase alter' => ['alter table mdl_user add extra INT'];
    }

    #[DataProvider('schemaStatementProvider')]
    public function testEverySchemaStatementForgetsWhatIsKnownAboutTables(string $statement): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->pdo()->exec("UPDATE _wp_sqlite_mysql_information_schema_columns SET data_type = 'datetime' WHERE column_name = 'note'");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");
        self::assertSame(2, $engine->stats()['direct'], 'Table facts are remembered between statements.');

        try {
            $engine->query($statement);
        } catch (QueryException) {
            // Renaming a table to itself fails, after the engine has seen it.
        }
        $engine->query("INSERT INTO mdl_user (name) VALUES ('eva')");

        self::assertSame(2, $engine->stats()['direct']);
    }

    public function testADroppedTableFreesTheNamesOfItsConstraints(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE p (id INT NOT NULL, PRIMARY KEY (id)) ENGINE = InnoDB');
        $child = 'CREATE TABLE c (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id),'
            . ' CONSTRAINT c_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE, CONSTRAINT c_positive CHECK (id > 0)) ENGINE = InnoDB';
        $engine->query($child);
        $engine->query('CREATE TABLE keeper (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id),'
            . ' CONSTRAINT keeper_pid FOREIGN KEY (pid) REFERENCES p (id), CONSTRAINT keeper_positive CHECK (id > 0)) ENGINE = InnoDB');

        $engine->query('DROP TABLE c');
        $engine->query($child);

        $engine->query('INSERT INTO p (id) VALUES (1)');
        $engine->query('INSERT INTO c (id, pid) VALUES (5, 1)');
        self::assertSame([[5, 1]], $engine->query('SELECT id, pid FROM c')->rows);
        self::assertStringContainsString('CONSTRAINT `c_pid` FOREIGN KEY (`pid`) REFERENCES `p` (`id`) ON DELETE CASCADE', (string) $engine->query('SHOW CREATE TABLE c')->rows[0][1]);
        // The constraints of the other tables are still there.
        $keeper = (string) $engine->query('SHOW CREATE TABLE keeper')->rows[0][1];
        self::assertStringContainsString('CONSTRAINT `keeper_pid` FOREIGN KEY (`pid`) REFERENCES `p` (`id`)', $keeper);
        self::assertStringContainsString('CONSTRAINT `keeper_positive` CHECK', $keeper);
        self::assertStringContainsString('PRIMARY KEY (`id`)', $keeper);
    }

    public function testRenamingATableKeepsTheRowsThatReferenceIt(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE p (id INT NOT NULL, boss INT DEFAULT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT p_boss FOREIGN KEY (boss) REFERENCES p (id) ON DELETE SET NULL) ENGINE = InnoDB');
            $engine->query('CREATE TABLE c (id INT NOT NULL, pid INT NOT NULL, alt INT DEFAULT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT c_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE,'
                . ' CONSTRAINT c_alt FOREIGN KEY (alt) REFERENCES p (id) ON DELETE SET NULL) ENGINE = InnoDB');
            $engine->query('CREATE TABLE other (id INT NOT NULL, cid INT NOT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT other_cid FOREIGN KEY (cid) REFERENCES c (id)) ENGINE = InnoDB');
            $engine->query('INSERT INTO p (id, boss) VALUES (1, NULL), (2, 1)');
            $engine->query('INSERT INTO c (id, pid, alt) VALUES (10, 1, NULL), (11, 1, NULL), (12, 2, 1)');
            $engine->query('INSERT INTO other (id, cid) VALUES (100, 12)');

            $engine->query('ALTER TABLE p RENAME TO p2');

            $side = $passthrough ? 'direct' : 'translated';
            self::assertSame([[10, 1], [11, 1], [12, 2]], $engine->query('SELECT id, pid FROM c ORDER BY id')->rows, $side);
            self::assertSame([[1, null], [2, 1]], $engine->query('SELECT id, boss FROM p2 ORDER BY id')->rows, $side);
            self::assertSame([[100, 12]], $engine->query('SELECT id, cid FROM other')->rows, $side);
            $definition = (string) $engine->query('SHOW CREATE TABLE c')->rows[0][1];
            self::assertStringContainsString('CONSTRAINT `c_pid` FOREIGN KEY (`pid`) REFERENCES `p2` (`id`) ON DELETE CASCADE', $definition, $side);
            self::assertStringContainsString('CONSTRAINT `c_alt` FOREIGN KEY (`alt`) REFERENCES `p2` (`id`) ON DELETE SET NULL', $definition, $side);
            self::assertStringContainsString(
                'CONSTRAINT `p_boss` FOREIGN KEY (`boss`) REFERENCES `p2` (`id`) ON DELETE SET NULL',
                (string) $engine->query('SHOW CREATE TABLE p2')->rows[0][1],
                $side,
            );
            self::assertStringContainsString('REFERENCES `c` (`id`)', (string) $engine->query('SHOW CREATE TABLE other')->rows[0][1], $side);

            // The constraints still work, and against the renamed table.
            self::assertSame(1, (int) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn(), $side);
            try {
                $engine->query('INSERT INTO c (id, pid) VALUES (13, 99)');
                self::fail('A row without a parent must be refused: ' . $side);
            } catch (QueryException $e) {
                self::assertSame('23000', $e->sqlState, $side);
            }
            $engine->query('DELETE FROM p2 WHERE id = 1');
            self::assertSame([[12, 2, null]], $engine->query('SELECT id, pid, alt FROM c')->rows, $side);
            self::assertSame([[2, null]], $engine->query('SELECT id, boss FROM p2')->rows, $side);
        }
    }

    public function testATableThatDoesNotExistCannotBeRenamed(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Table 'mdl_nobody' doesn't exist");

        self::withUsers()->query('RENAME TABLE mdl_nobody TO mdl_person');
    }

    public function testARenameThatFailsLeavesTheForeignKeysOn(): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE mdl_person (id INT NOT NULL, PRIMARY KEY (id)) ENGINE = InnoDB');

        try {
            $engine->query('RENAME TABLE mdl_user TO mdl_person');
            self::fail('The new name is taken.');
        } catch (QueryException) {
            self::assertSame(1, (int) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn());
        }
        self::assertSame([[0]], $engine->query('SELECT COUNT(*) FROM mdl_user')->rows);
    }

    public function testTwoDashesWithoutASpaceAreNotAComment(): void
    {
        foreach ([true, false] as $passthrough) {
            $side = $passthrough ? 'direct' : 'translated';
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, age) VALUES ('one', 30), ('two', 31), ('three', 40)");

            self::assertSame([[8]], $engine->query('SELECT 5--3')->rows, $side);
            self::assertSame([['three']], $engine->query('SELECT name FROM mdl_user WHERE age > id--35 ORDER BY id')->rows, $side);
            // Without the rest of the condition these would touch every row.
            self::assertSame(0, $engine->query('DELETE FROM mdl_user WHERE age > id--35 AND id = 1')->affectedRows, $side);
            self::assertSame(1, $engine->query('UPDATE mdl_user SET age = age--1 WHERE id = 3')->affectedRows, $side);
            self::assertSame([[30], [31], [41]], $engine->query('SELECT age FROM mdl_user ORDER BY id')->rows, $side);
        }
    }

    /** @return iterable<string, array{string, list<list<mixed>>}> */
    public static function patternProvider(): iterable
    {
        yield 'a call around the pattern' => [
            "SELECT name FROM mdl_user WHERE LOWER(name) LIKE LOWER('User|_1@Example.com') COLLATE utf8mb4_bin ESCAPE '|'",
            [['User_1@Example.com']],
        ];
        yield 'a pattern put together' => ["SELECT name FROM mdl_user WHERE name LIKE CONCAT('user|_', '%') ESCAPE '|'", [['User_1@Example.com']]];
        yield 'a pattern in a column' => ["SELECT name FROM mdl_user WHERE name LIKE note ESCAPE '|' ORDER BY id", [['User_1@Example.com']]];
        yield 'not like' => ["SELECT name FROM mdl_user WHERE name NOT LIKE LOWER('USER|_%') ESCAPE '|' ORDER BY id", [['UserX1@example.com'], ['50%']]];
        yield 'an escaped escape character' => ["SELECT name FROM mdl_user WHERE CONCAT(name, '|x') LIKE CONCAT('50|%', '||x') ESCAPE '|'", [['50%']]];
        yield 'a backslash that is not an escape' => ["SELECT name FROM mdl_user WHERE CONCAT('a\\\\', name) LIKE CONCAT('a\\\\', '50|%') ESCAPE '|'", [['50%']]];
    }

    /** @param list<list<mixed>> $expected */
    #[DataProvider('patternProvider')]
    public function testLikeWithAnEscapeCharacterAndAPatternThatIsNotALiteral(string $statement, array $expected): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, note) VALUES ('User_1@Example.com', 'user|_1%'), ('UserX1@example.com', 'x'), ('50%', NULL)");

            self::assertSame($expected, $engine->query($statement)->rows, $passthrough ? 'direct' : 'translated');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function renameProvider(): iterable
    {
        yield 'rename table' => ["  rename   table `mdl_user`\n TO mdl_person ;"];
        yield 'rename table unquoted' => ['RENAME TABLE mdl_user TO `mdl_person`'];
        yield 'alter table rename to' => ['ALTER TABLE mdl_user RENAME TO mdl_person'];
        yield 'alter table rename as' => ['alter table `mdl_user` rename as `mdl_person`;'];
        yield 'alter table rename' => ['ALTER TABLE mdl_user RENAME mdl_person'];
    }

    #[DataProvider('renameProvider')]
    public function testTablesCanBeRenamed(string $statement): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 30), ('luis', 41)");

        $result = $engine->query($statement);

        self::assertFalse($result->hasRows);
        self::assertSame([[1, 'ana', 30], [2, 'luis', 41]], $engine->query('SELECT id, name, age FROM mdl_person ORDER BY id')->rows);
        self::assertSame([['mdl_person']], $engine->query('SHOW TABLES')->rows);
        self::assertSame(3, $engine->query("INSERT INTO mdl_person (name) VALUES ('eva')")->insertId);
        try {
            $engine->query("INSERT INTO mdl_person (name) VALUES ('eva')");
            self::fail('The unique key must be renamed with the table.');
        } catch (QueryException $e) {
            self::assertSame('23000', $e->sqlState);
        }
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Table 'mdl_user' doesn't exist");
        $engine->query('SELECT name FROM mdl_user');
    }

    public function testRenamingAMissingTableFails(): void
    {
        $engine = self::withUsers();

        try {
            $engine->query('RENAME TABLE nope TO other');
            self::fail('A missing table cannot be renamed.');
        } catch (QueryException $e) {
            self::assertSame(1146, $e->errno);
        }
        self::assertSame([['mdl_user']], $engine->query('SHOW TABLES')->rows);
    }

    public function testAFailedRenameLeavesNoHalfMadeTable(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        // Make the copy fail after the new table exists.
        $engine->pdo()->exec('CREATE TRIGGER block_copy BEFORE INSERT ON mdl_user BEGIN SELECT 1; END');
        $engine->pdo()->exec('DROP TABLE mdl_user');

        try {
            $engine->query('RENAME TABLE mdl_user TO mdl_person');
            self::fail('The copy must fail.');
        } catch (QueryException) {
        }

        self::assertSame([], $engine->pdo()->query("SELECT name FROM sqlite_master WHERE name = 'mdl_person'")->fetchAll());
    }

    public function testNonStrictModeWritesThroughTheTranslator(): void
    {
        $engine = self::withUsers();
        $engine->query("SET SESSION sql_mode = ''");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query('SELECT name FROM mdl_user');
        $engine->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");
        $engine->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('eva')");

        self::assertSame(['direct' => 3, 'translated' => 5, 'canned' => 0], $engine->stats());
    }

    /** @return iterable<string, array{string}> */
    public static function lexicalModeProvider(): iterable
    {
        yield 'ansi quotes' => ['ANSI_QUOTES'];
        yield 'pipes that join strings' => ['PIPES_AS_CONCAT'];
    }

    #[DataProvider('lexicalModeProvider')]
    public function testModesThatChangeHowLiteralsAreReadDisablePassthrough(string $mode): void
    {
        $engine = self::withUsers();
        $engine->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,$mode'");
        $engine->query('SELECT name FROM mdl_user');
        $engine->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $engine->query('SELECT name FROM mdl_user');

        self::assertSame(['direct' => 1, 'translated' => 4, 'canned' => 0], $engine->stats());
    }

    public function testInitialSqlModeIsAppliedWhenTheTranslatorStarts(): void
    {
        $engine = self::withUsers(['sql_mode' => '']);
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        self::assertSame(0, $engine->stats()['direct']);
        self::assertSame([['']], $engine->query('SELECT @@sql_mode')->rows);
    }

    public function testLiteralsAreStoredTheSameOnBothPaths(): void
    {
        $values = ["it's", 'back\\slash', "line\nbreak", 'quote"double', 'tab' . "\t", 'ñandú €', '100%_done', ''];
        $direct = self::withUsers();
        $translated = self::withUsers(['passthrough' => false]);

        foreach ([$direct, $translated] as $engine) {
            foreach ($values as $i => $value) {
                $escaped = strtr($value, ['\\' => '\\\\', "'" => "\\'", "\n" => '\\n', "\t" => '\\t']);
                $engine->query("INSERT INTO mdl_user (name, note) VALUES ('n$i', '$escaped')");
            }
        }

        $expected = array_map(static fn (string $v): array => [$v], $values);
        self::assertSame($expected, $direct->query('SELECT note FROM mdl_user ORDER BY id')->rows);
        self::assertSame($expected, $translated->query('SELECT note FROM mdl_user ORDER BY id')->rows);
        self::assertSame(count($values) + 1, $direct->stats()['direct']);
    }

    /** @return iterable<string, array{string}> */
    public static function equivalenceProvider(): iterable
    {
        $statements = [
            "INSERT INTO mdl_user (name, note, score, age) VALUES ('ana', 'First', 1.5, 30)",
            "INSERT INTO mdl_user (name, note, score, age) VALUES ('Luis', NULL, '2.25', '41'), ('eva', 'x', 3, NULL)",
            "INSERT INTO mdl_user (name, age) VALUES (123, 7.9)",
            "INSERT INTO mdl_user (name) VALUES ('ana')",
            "UPDATE mdl_user SET age = age + 1, note = 'changed' WHERE name = 'ANA'",
            "UPDATE mdl_user SET score = '9.5' WHERE id IN (2, 3)",
            "UPDATE mdl_user SET name = 'eva' WHERE id = 1",
            'SELECT * FROM mdl_user ORDER BY id',
            "SELECT id, name FROM mdl_user WHERE name = 'luis'",
            "SELECT id FROM mdl_user WHERE name = 'luis' COLLATE utf8mb4_bin",
            "SELECT id FROM mdl_user WHERE name LIKE 'L%' ORDER BY id",
            "SELECT id FROM mdl_user WHERE note LIKE '%\\\\_%' ESCAPE '\\\\'",
            "SELECT id FROM mdl_user WHERE age = '31'",
            "SELECT id FROM mdl_user WHERE name = 123",
            'SELECT COUNT(*), SUM(age), MAX(score), MIN(name), AVG(age) FROM mdl_user',
            "SELECT COUNT('x') FROM mdl_user WHERE age IS NOT NULL",
            'SELECT age, COUNT(*) c FROM mdl_user GROUP BY age HAVING COUNT(*) >= 1 ORDER BY age',
            "SELECT COALESCE(note, 'none') n, LOWER(name) l, UPPER(name) u, LENGTH(name) len FROM mdl_user ORDER BY id",
            'SELECT u.id, v.name FROM mdl_user u JOIN mdl_user v ON v.id = u.id + 1 ORDER BY u.id',
            'SELECT id FROM mdl_user WHERE id IN (SELECT MAX(id) FROM mdl_user)',
            'SELECT DISTINCT age FROM mdl_user ORDER BY age DESC LIMIT 1, 2',
            'SELECT name FROM mdl_user ORDER BY name',
            'SELECT 7 / 2 a, 7 % 2 b, 1 + 1 c, 2.5 * 2 d',
            "SELECT 'a' = 'A' x, 'abc' < 'abd' y, NULL IS NULL z",
            "SELECT CASE WHEN age > 35 THEN 'old' ELSE 'young' END k FROM mdl_user ORDER BY id",
            "DELETE FROM mdl_user WHERE name = 'LUIS'",
            'DELETE FROM mdl_user WHERE id = 99',
            'SELECT id, name, note, score, age FROM mdl_user ORDER BY id',
            'DELETE FROM mdl_user',
            'SELECT COUNT(*) FROM mdl_user',
        ];
        foreach ($statements as $i => $statement) {
            yield sprintf('%02d %s', $i, substr($statement, 0, 50)) => [$statement];
        }
    }

    /**
     * Both engines replay the same history; the statement under test must then
     * give the same answer whether it goes straight to SQLite or is translated.
     */
    #[DataProvider('equivalenceProvider')]
    public function testDirectAndTranslatedAnswersAreIdentical(string $statement): void
    {
        $direct = self::withUsers();
        $translated = self::withUsers(['passthrough' => false]);
        $outcomes = [];

        foreach ([$direct, $translated] as $engine) {
            $outcome = null;
            foreach (self::equivalenceProvider() as [$previous]) {
                try {
                    $result = $engine->query($previous);
                    $outcome = [$result->columns, $result->rows, $result->affectedRows, $result->insertId, $result->hasRows];
                } catch (QueryException $e) {
                    $outcome = ['error', $e->sqlState, $e->errno, $e->getMessage()];
                }
                if ($previous === $statement) {
                    break;
                }
            }
            $outcomes[] = $outcome;
        }

        self::assertSame($outcomes[1], $outcomes[0]);
        self::assertGreaterThan(0, $direct->stats()['direct']);
    }

    /** @return iterable<string, array{string, list<list<mixed>>}> */
    public static function backslashEscapeProvider(): iterable
    {
        yield 'only clause' => ["SELECT name FROM mdl_user WHERE note LIKE '100\\\\%%' ESCAPE '\\\\' ORDER BY id", [['a'], ['c']]];
        yield 'lowercase' => ["SELECT name FROM mdl_user WHERE note like '%\\\\_x' escape  '\\\\'", [['b']]];
        yield 'two clauses' => ["SELECT name FROM mdl_user WHERE note LIKE '100\\\\%%' ESCAPE '\\\\' AND name LIKE 'c%' ESCAPE '\\\\'", [['c']]];
        yield 'with other literals' => ["SELECT CONCAT(name, 'it''s', '\\\\') FROM mdl_user WHERE note LIKE '100\\\\%%' ESCAPE '\\\\' AND name <> 'c'", [["ait's\\"]]];
        yield 'backslash that is not an escape clause' => ["SELECT name FROM mdl_user WHERE note = '\\\\' OR name = 'escape' OR note LIKE 'a\\\\_x'", [['b']]];
    }

    /** @param list<list<mixed>> $expected */
    #[DataProvider('backslashEscapeProvider')]
    public function testExplicitBackslashEscapeSurvivesTheTranslator(string $statement, array $expected): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, note) VALUES ('a', '100% sure'), ('b', 'a_x'), ('c', '100%'), ('d', '1000')");

            self::assertSame($expected, $engine->query($statement)->rows, $passthrough ? 'direct' : 'translated');
        }
    }

    /** @return iterable<string, array{string, list<list<mixed>>}> */
    public static function mysqlOnlyProvider(): iterable
    {
        yield 'offset without limit' => ['SELECT name FROM mdl_user ORDER BY id LIMIT 2, 18446744073709551615', [['ÖNE'], ['Two']]];
        yield 'bitwise xor' => ['SELECT ((10) ^ (3)) AS res, age ^ 1, 4611686018427387904 ^ 1 FROM mdl_user WHERE id = 1', [[9, 31, 4611686018427387905]]];
        yield 'position' => ["SELECT POSITION(('ood') IN ('Moodle')), POSITION('x' IN name) FROM mdl_user WHERE id = 1", [[2, 0]]];
        yield 'group concat with separator' => [
            "SELECT GROUP_CONCAT(name ORDER BY id DESC SEPARATOR ' / ') FROM mdl_user WHERE id < 3",
            [['öne / one']],
        ];
        yield 'aggregate compared with a number in a string' => [
            "SELECT COUNT(*) FROM mdl_user GROUP BY note HAVING COUNT(*) > '3' AND COUNT(*) < '10' AND SUM(age) = '126'",
            [[4]],
        ];
        yield 'case compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE CASE WHEN age < 32 THEN 32 ELSE age END < '33' ORDER BY id",
            [['one'], ['öne'], ['ÖNE']],
        ];
        yield 'large numbers compared with a number in a string' => [
            "SELECT COUNT(*) FROM mdl_user WHERE (age + 9007199254740962) = '9007199254740993'",
            [[1]],
        ];
        yield 'arithmetic compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE age + id > '33' AND age * 2 < '66' AND 100 - age >= '68' AND id+age <> '0' ORDER BY id",
            [['ÖNE']],
        ];
        yield 'arithmetic on a call compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE LENGTH(name) * 10 + id = '34' OR 2 * (age - 30) = '4' ORDER BY id",
            [['ÖNE'], ['Two']],
        ];
        yield 'a negative value compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE -age < '-32' OR (- age > '-31')",
            [['one'], ['Two']],
        ];
        yield 'an alias in having compared with a number in a string' => [
            "SELECT note, COUNT(*) AS cnt FROM mdl_user GROUP BY note HAVING cnt > '3' AND `cnt` <= '4'",
            [[null, 4]],
        ];
        yield 'a column of a subquery compared with a number in a string' => [
            "SELECT x.cnt FROM (SELECT COUNT(*) AS cnt FROM mdl_user) x WHERE x.cnt > '3' AND x.`cnt` < '10'",
            [[4]],
        ];
        yield 'a column of a joined subquery compared with a number in a string' => [
            "SELECT u.name FROM mdl_user u JOIN (SELECT MAX(age) top FROM mdl_user) AS m ON m.top >= '33' WHERE u.age = m.top AND m.top < '100'",
            [['Two']],
        ];
        yield 'an alias of a subquery compared with a number in a string' => [
            "SELECT total FROM (SELECT age + id AS total, CASE WHEN age > 31 THEN 1 ELSE 0 END old FROM mdl_user) x WHERE total > '33' AND old = '1' AND total < '37'",
            [[35]],
        ];
        yield 'text expression compared with digits' => [
            "SELECT COUNT(*) FROM mdl_user WHERE COALESCE(note, '007') = '7' OR CONCAT(age, '') = '30'",
            [[1]],
        ];
        yield 'full-text search' => [
            "SELECT name FROM mdl_user WHERE MATCH (name, note) AGAINST ('ÖNE zzz') > 0 ORDER BY MATCH (name, note) AGAINST ('ÖNE zzz') DESC, id",
            [['öne'], ['ÖNE']],
        ];
        yield 'full-text search in boolean mode' => [
            "SELECT name FROM mdl_user WHERE MATCH (name) AGAINST ('+tw* -one' IN BOOLEAN MODE)",
            [['Two']],
        ];
        yield 'distinct group concat' => [
            "SELECT GROUP_CONCAT(DISTINCT LOWER(name) ORDER BY LOWER(name) DESC SEPARATOR '<,>') FROM mdl_user",
            [['öne<,>two<,>one']],
        ];
        yield 'group concat without order' => ["SELECT GROUP_CONCAT(age SEPARATOR '-') FROM mdl_user WHERE id = 1", [['30']]];
        yield 'case sensitive like' => ["SELECT name FROM mdl_user WHERE name LIKE '%n%' COLLATE utf8mb4_bin ESCAPE '\\\\' ORDER BY id", [['one'], ['öne']]];
        yield 'like with another escape character' => ["SELECT name FROM mdl_user WHERE name LIKE 'o|%n%' ESCAPE '|' OR name LIKE 'tw|o' ESCAPE '|'", [['Two']]];
        yield 'case sensitive like with another escape character' => [
            "SELECT name FROM mdl_user WHERE name LIKE '%|N%' COLLATE utf8mb4_bin ESCAPE '|'",
            [['ÖNE']],
        ];
        yield 'case insensitive like' => ["SELECT name FROM mdl_user WHERE name LIKE 't%' ESCAPE '\\\\'", [['Two']]];
        yield 'case sensitive not like' => ["SELECT name FROM mdl_user WHERE name NOT LIKE '%n%' COLLATE utf8mb4_bin ORDER BY id", [['ÖNE'], ['Two']]];
        yield 'case sensitive regexp' => ["SELECT name FROM mdl_user WHERE name COLLATE utf8mb4_bin REGEXP 'e$' ORDER BY id", [['one'], ['öne']]];
        yield 'case insensitive regexp' => ["SELECT name FROM mdl_user WHERE name REGEXP '^t'", [['Two']]];
        yield 'case sensitive not regexp' => ["SELECT name FROM mdl_user WHERE name COLLATE utf8mb4_bin NOT REGEXP 'e$' ORDER BY id", [['ÖNE'], ['Two']]];
        yield 'unicode lower' => ["SELECT name FROM mdl_user WHERE LOWER(name) COLLATE utf8mb4_bin = LOWER('ÖNE') ORDER BY id", [['öne'], ['ÖNE']]];
        yield 'unicode upper' => ["SELECT UPPER(name) FROM mdl_user WHERE id = 2", [['ÖNE']]];
    }

    /** @param list<list<mixed>> $expected */
    #[DataProvider('mysqlOnlyProvider')]
    public function testMysqlConstructsThatNeedHelp(string $statement, array $expected): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, age) VALUES ('one', 30), ('öne', 31), ('ÖNE', 32), ('Two', 33)");

            self::assertSame($expected, $engine->query($statement)->rows, $passthrough ? 'direct' : 'translated');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenRowProvider(): iterable
    {
        yield 'malformed JSON' => ["SELECT id, JSON_EXTRACT(note, '$.a') FROM mdl_user ORDER BY id", 'malformed JSON'];
        yield 'integer overflow' => ['SELECT name, SUM(id) FROM mdl_user GROUP BY name ORDER BY name', 'integer overflow'];
    }

    /** Before PHP 8.5, PDO gives the rows it read until then and says nothing. */
    #[DataProvider('brokenRowProvider')]
    public function testAnErrorInTheMiddleOfTheRowsIsAnError(string $statement, string $message): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE mdl_user (id BIGINT, name VARCHAR(10), note LONGTEXT)');
            $engine->query("INSERT INTO mdl_user (id, name, note) VALUES (1, 'a', '{\"a\": 1}'), (9223372036854775807, 'b', 'bad'), (9223372036854775807, 'b', '{}')");

            try {
                $engine->query($statement);
                self::fail('The rows are not complete.');
            } catch (QueryException $e) {
                self::assertStringContainsString($message, $e->getMessage());
                self::assertSame('HY000', $e->sqlState);
            }
        }
    }

    public function testTotalsOfAGroupingAreRefused(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            try {
                $engine->query("SELECT name, COUNT(*) FROM mdl_user WHERE note <> 'with rollup' GROUP BY name WITH  ROLLUP");
                self::fail('Without the totals the answer is wrong.');
            } catch (QueryException $e) {
                self::assertSame(1235, $e->errno);
                self::assertSame('42000', $e->sqlState);
                self::assertStringContainsString("'WITH ROLLUP'", $e->getMessage());
            }
            self::assertSame([], $engine->query("SELECT name FROM mdl_user WHERE note = 'with rollup'")->rows);
        }
    }

    public function testPipesAreOrUnlessTheModeSaysOtherwise(): void
    {
        $engine = self::withUsers();

        self::assertSame([[1, 0, 1]], $engine->query("SELECT 1 || 0, 0||0, 1 && 'x' || 1")->rows);
        $engine->query("SET SESSION sql_mode = 'PIPES_AS_CONCAT'");
        self::assertSame([['10']], $engine->query('SELECT 1 || 0')->rows);
    }

    public function testAValueThatIsNotANumberIsStillRefused(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 30)");

        foreach (["UPDATE mdl_user SET age = 'old'", "INSERT INTO mdl_user (name, age) VALUES ('eva', 'old')"] as $statement) {
            try {
                $engine->query($statement);
                self::fail('The column holds integers.');
            } catch (QueryException $e) {
                self::assertStringContainsString('INTEGER column', $e->getMessage());
            }
        }
        self::assertSame([['ana', 30]], $engine->query('SELECT name, age FROM mdl_user')->rows);
    }

    public function testFunctionsWhereMariadbIsNotTheReference(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
            $engine->query("INSERT INTO mdl_user (name) VALUES ('eva')");

            self::assertSame(
                [['1970-01-01 00:00:00', 2, '100', 36]],
                $engine->query("SELECT FROM_UNIXTIME(0), LAST_INSERT_ID(), LEAST(20, '100'), LENGTH(UUID())")->rows,
            );
        }
    }

    public function testCodeInACommentIsLeftToTheTranslator(): void
    {
        $engine = self::withUsers();

        self::assertSame([[3]], $engine->query('SELECT 1 /*!50000 + 2 */')->rows);
        self::assertSame([[1]], $engine->query('SELECT 1 /*!99999 / 0 */')->rows);
    }

    public function testCorpusMostlyRunsDirectly(): void
    {
        $engine = self::withUsers();
        foreach (self::equivalenceProvider() as [$statement]) {
            try {
                $engine->query($statement);
            } catch (QueryException) {
                // The duplicate insert is part of the corpus.
            }
        }

        self::assertSame(['direct' => 26, 'translated' => 5, 'canned' => 0], $engine->stats());
    }

    public function testTheIdsOfAnInsert(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE plain (id INT PRIMARY KEY, name VARCHAR(9))');
            $last = static fn (): int => (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0];
            self::assertSame(0, $last());
            foreach ([
                // Statement, id for the driver, LAST_INSERT_ID().
                ["INSERT INTO mdl_user (name) VALUES ('a'), ('b'), ('c')", 1, 1],
                ["INSERT IGNORE INTO mdl_user (name) VALUES ('a')", 0, 1],
                ["INSERT INTO plain VALUES (50, 'x')", 0, 1],
                ["INSERT INTO mdl_user (id, name) VALUES (90, 'z')", 90, 1],
                ["INSERT INTO mdl_user (name, `ID`) VALUES (CONCAT('n', 'o'), 92)", 92, 1],
                ["INSERT INTO mdl_user (name, id) VALUES (CONCAT('p', 'q'), NULL), ('r', NULL)", 93, 93],
                ["INSERT INTO mdl_user VALUES (NULL, 's', NULL, NULL, NULL)", 95, 95],
                ["INSERT INTO mdl_user VALUES (0, 't', NULL, NULL, NULL)", 96, 96],
                ["INSERT INTO `mdl_user` (name) SELECT CONCAT(name, '1') FROM mdl_user WHERE id < 3", 97, 97],
                ['INSERT INTO mdl_user (id, name) SELECT id + 1000, CONCAT(name, 2) FROM mdl_user WHERE id = 1', 1001, 97],
                ["UPDATE mdl_user SET name = 'q' WHERE id = 1", 0, 97],
                ["REPLACE INTO mdl_user (name) VALUES ('zz')", 1002, 1002],
                ["INSERT INTO mdl_user (name) VALUES ('new') ON DUPLICATE KEY UPDATE age = 1", 1003, 1003],
                ['DELETE FROM mdl_user WHERE id = 1', 0, 1003],
            ] as [$sql, $id, $function]) {
                self::assertSame([$id, $function], [$engine->query($sql)->insertId, $last()], ($passthrough ? '' : 'translated: ') . $sql);
            }
        }
    }

    public function testAutocommitCanBeTurnedOff(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $count = static fn (): int => (int) $engine->query('SELECT COUNT(*) FROM mdl_user')->rows[0][0];
            foreach (['SET autocommit=0', 'SET SESSION autocommit = OFF', 'SET @@autocommit = 0'] as $off) {
                $engine->query($off);
                $engine->query("INSERT INTO mdl_user (name) VALUES ('a')");
                self::assertSame(1, $count(), $off);
                $engine->query('ROLLBACK');
                self::assertSame(0, $count(), $off);
            }
            $engine->query("INSERT INTO mdl_user (name) VALUES ('a')");
            $engine->query('COMMIT');
            $engine->query("INSERT INTO mdl_user (name) VALUES ('b')");
            // Turning it on keeps what there was.
            $engine->query('SET autocommit = 1');
            $engine->query('ROLLBACK');
            self::assertSame(2, $count());
            $engine->query("INSERT INTO mdl_user (name) VALUES ('c')");
            $engine->query('ROLLBACK');
            self::assertSame(3, $count());
        }
    }

    public function testADateThatDoesNotExist(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE d (id INT, day DATE, moment DATETIME)');
            foreach (["INSERT INTO d VALUES (1, '2024-02-30', NULL)", "INSERT INTO d (moment) VALUES ('2023-02-29 10:00:00')"] as $sql) {
                try {
                    $engine->query($sql);
                    self::fail($sql);
                } catch (QueryException $e) {
                    self::assertSame([1292, '22007'], [$e->errno, $e->sqlState]);
                }
            }
            $engine->query("SET SESSION sql_mode = ''");
            $engine->query("INSERT INTO d VALUES (1, '2024-02-30', '2023-02-29 10:00:00')");
            self::assertSame([['0000-00-00', '0000-00-00 00:00:00']], $engine->query('SELECT day, moment FROM d')->rows);
        }
    }

    public function testANamelessStringIsCalledLikeItsText(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            self::assertSame(['abc', "it's", 'dq', 'x'], $engine->query("SELECT 'abc', 'it''s', \"dq\", 'abc' AS x")->columns);
        }
    }
}
