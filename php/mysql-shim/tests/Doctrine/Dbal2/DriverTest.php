<?php

declare(strict_types=1);

namespace MysqlShim\Tests\Doctrine\Dbal2;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\FetchMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Schema\Table;
use MysqlShim\Doctrine\Dbal2\Connection;
use MysqlShim\Doctrine\Dbal2\Driver;
use MysqlShim\Doctrine\Dbal2\Exception;
use MysqlShim\Doctrine\Dbal2\Statement;
use PHPUnit\Framework\TestCase;

final class DriverTest extends TestCase
{
    private static function dbal(): DbalConnection
    {
        $dbal = DriverManager::getConnection([
            'driverClass' => Driver::class,
            'path' => ':memory:',
            'dbname' => 'omeka',
            'platform' => new MySqlPlatform(),
            'driverOptions' => ['translator' => MYSQL_SHIM_TRANSLATOR],
        ]);
        $dbal->executeStatement('CREATE TABLE item (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(190) NOT NULL,'
            . ' body LONGTEXT DEFAULT NULL, score DOUBLE PRECISION DEFAULT NULL, is_public TINYINT(1) NOT NULL DEFAULT 0,'
            . ' data LONGBLOB DEFAULT NULL, UNIQUE INDEX UNIQ_title (title), PRIMARY KEY(id))'
            . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        return $dbal;
    }

    private static function driverConnection(): Connection
    {
        $connection = self::dbal()->getWrappedConnection();
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    public function testDoctrineSeesAMysqlServer(): void
    {
        $dbal = self::dbal();

        self::assertSame('mysql_on_sqlite', $dbal->getDriver()->getName());
        self::assertSame('mysql', $dbal->getDatabasePlatform()->getName());
        self::assertSame('omeka', $dbal->getDatabase());
        self::assertSame('8.0.38', $dbal->getWrappedConnection()->getServerVersion());
        self::assertTrue($dbal->getWrappedConnection()->requiresQueryForServerVersion());
        self::assertSame(['item'], $dbal->getSchemaManager()->listTableNames());
    }

    public function testItAnswersThePdoAttributesApplicationsAskAbout(): void
    {
        // Omeka S reads these from the wrapped connection for its system information page.
        $connection = self::driverConnection();

        // The whole version string, as pdo_mysql gives it; getServerVersion() keeps the number only.
        self::assertSame(
            $connection->run('SELECT VERSION()')->rows[0][0],
            $connection->getAttribute(\PDO::ATTR_SERVER_VERSION),
        );
        self::assertStringStartsWith('8.0.38-', $connection->getAttribute(\PDO::ATTR_SERVER_VERSION));
        self::assertSame('mysql', $connection->getAttribute(\PDO::ATTR_DRIVER_NAME));
        self::assertSame(
            'mysql-shim on SQLite ' . $connection->engine()->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION),
            $connection->getAttribute(\PDO::ATTR_CLIENT_VERSION),
        );
        self::assertMatchesRegularExpression('~ on SQLite 3\.\d+\.\d+~', $connection->getAttribute(\PDO::ATTR_CLIENT_VERSION));
        self::assertNull($connection->getAttribute(\PDO::ATTR_TIMEOUT));
        self::assertNull($connection->getAttribute(\PDO::ATTR_ERRMODE));
    }

    public function testItAcceptsThePdoAttributesApplicationsSet(): void
    {
        // The database backup of Omeka's EasyAdmin module asks for unbuffered rows.
        // The number is PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, which does not exist without pdo_mysql.
        $connection = self::driverConnection();

        self::assertTrue($connection->setAttribute(1000, false));
        self::assertSame([[1]], $connection->query('SELECT 1')->fetchAll(\PDO::FETCH_NUM));
    }

    public function testThePathIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"path"');

        (new Driver())->connect(['dbname' => 'omeka']);
    }

    public function testAnEmptyPathIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Driver())->connect(['path' => '']);
    }

    public function testThePathMustBeAString(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Driver())->connect(['path' => 5]);
    }

    public function testTheDatabaseNameDefaultsToTheEngineDefault(): void
    {
        $connection = (new Driver())->connect(['path' => ':memory:'], null, null, ['translator' => MYSQL_SHIM_TRANSLATOR]);

        self::assertSame('moodle', $connection->query('SELECT DATABASE()')->fetchOne());
    }

    public function testAnExplicitDatabaseOptionWins(): void
    {
        $connection = (new Driver())->connect(
            ['path' => ':memory:', 'dbname' => 'a'],
            null,
            null,
            ['translator' => MYSQL_SHIM_TRANSLATOR, 'database' => 'b'],
        );

        self::assertSame('b', $connection->query('SELECT DATABASE()')->fetchOne());
    }

    public function testInsertSelectUpdateDeleteThroughDoctrine(): void
    {
        $dbal = self::dbal();

        self::assertSame(1, $dbal->insert('item', ['title' => 'First', 'body' => "it's", 'score' => 1.5, 'is_public' => true],
            ['is_public' => ParameterType::BOOLEAN]));
        self::assertSame('1', $dbal->lastInsertId());
        $dbal->insert('item', ['title' => 'Second', 'body' => null]);
        self::assertSame('2', $dbal->lastInsertId());

        self::assertSame(
            ['id' => 1, 'title' => 'First', 'body' => "it's", 'score' => 1.5, 'is_public' => 1, 'data' => null],
            $dbal->fetchAssociative('SELECT * FROM item WHERE title = ?', ['First']),
        );
        self::assertSame([[2, 'Second']], $dbal->fetchAllNumeric('SELECT id, title FROM item WHERE body IS NULL AND id > :min', ['min' => 1]));
        self::assertSame(['First', 'Second'], $dbal->fetchFirstColumn('SELECT title FROM item ORDER BY id'));
        self::assertSame(2, $dbal->fetchOne('SELECT COUNT(*) FROM item'));
        self::assertFalse($dbal->fetchOne('SELECT id FROM item WHERE id = 99'));
        self::assertSame(
            [1, 2],
            $dbal->fetchFirstColumn('SELECT id FROM item WHERE id IN (?) ORDER BY id', [[1, 2, 3]], [DbalConnection::PARAM_INT_ARRAY]),
        );

        self::assertSame(1, $dbal->update('item', ['body' => 'changed'], ['id' => 2]));
        self::assertSame('2', $dbal->lastInsertId(), 'An update does not reset the last insert id.');
        self::assertSame(2, $dbal->executeStatement('UPDATE item SET score = score'));
        self::assertSame(1, $dbal->delete('item', ['id' => 1]));
        self::assertSame(1, $dbal->exec("DELETE FROM item WHERE title = 'Second'"));
        self::assertSame(0, $dbal->fetchOne('SELECT COUNT(*) FROM item'));
    }

    public function testBinaryValuesRoundTrip(): void
    {
        $dbal = self::dbal();
        $bytes = "\x00\x01\xff'\\";

        $dbal->insert('item', ['title' => 'bin', 'data' => $bytes], ['data' => ParameterType::LARGE_OBJECT]);
        $dbal->insert('item', ['title' => 'bin2', 'data' => $bytes], ['data' => ParameterType::BINARY]);

        self::assertSame([$bytes, $bytes], $dbal->fetchFirstColumn('SELECT data FROM item ORDER BY id'));
    }

    public function testQuote(): void
    {
        $connection = self::driverConnection();

        self::assertSame("'it''s'", $connection->quote("it's"));
        self::assertSame("'5'", $connection->quote(5, ParameterType::INTEGER));
        self::assertSame("x'6162'", $connection->quote('ab', ParameterType::BINARY));
        self::assertSame("x'6162'", $connection->quote('ab', ParameterType::LARGE_OBJECT));
    }

    public function testTransactions(): void
    {
        $dbal = self::dbal();
        $connection = $dbal->getWrappedConnection();
        self::assertFalse($connection->inTransaction());

        $dbal->beginTransaction();
        self::assertTrue($connection->inTransaction());
        $dbal->insert('item', ['title' => 'gone']);
        $dbal->rollBack();
        self::assertFalse($connection->inTransaction());
        self::assertSame(0, $dbal->fetchOne('SELECT COUNT(*) FROM item'));

        $dbal->beginTransaction();
        $dbal->insert('item', ['title' => 'kept']);
        self::assertTrue($connection->inTransaction());
        $dbal->commit();
        self::assertFalse($connection->inTransaction());
        self::assertSame(1, $dbal->fetchOne('SELECT COUNT(*) FROM item'));

        self::assertTrue($connection->beginTransaction());
        self::assertTrue($connection->commit());
        self::assertTrue($connection->beginTransaction());
        self::assertTrue($connection->rollBack());
    }

    public function testChangingATableEndsTheTransaction(): void
    {
        $dbal = self::dbal();
        $connection = $dbal->getWrappedConnection();

        $dbal->beginTransaction();
        $dbal->insert('item', ['title' => 'kept']);
        $dbal->executeStatement('ALTER TABLE item ADD COLUMN extra INT DEFAULT NULL');

        self::assertFalse($connection->inTransaction());
        self::assertTrue($connection->rollBack());
        self::assertSame(['kept'], $dbal->fetchFirstColumn('SELECT title FROM item'));
    }

    public function testSeveralStatementsInOneCall(): void
    {
        $dbal = self::dbal();
        $script = "INSERT INTO item (title) VALUES ('a;b'), ('c');\n-- done;\nCREATE TABLE other (id INT);\nINSERT INTO other VALUES (1);";

        // The answer is the one of the first statement.
        self::assertSame(2, $dbal->exec($script));
        self::assertSame(['a;b', 'c'], $dbal->fetchFirstColumn('SELECT title FROM item ORDER BY id'));
        self::assertSame([1], $dbal->fetchFirstColumn('SELECT id FROM other'));
        self::assertSame([[1]], $dbal->fetchAllNumeric('SELECT 1; SELECT 2, 3'));
        self::assertSame(3, $dbal->executeStatement('INSERT INTO other VALUES (?), (?), (?); DELETE FROM item', [2, 3, 4]));
        self::assertSame(0, $dbal->fetchOne('SELECT COUNT(*) FROM item'));
    }

    public function testAnErrorInALaterStatement(): void
    {
        $dbal = self::dbal();
        $script = "INSERT INTO item (title) VALUES ('%s'); INSERT INTO nowhere VALUES (1); INSERT INTO item (title) VALUES ('never')";

        try {
            $dbal->exec(sprintf($script, 'one'));
            self::fail('exec() reports it.');
        } catch (TableNotFoundException $e) {
            self::assertSame(1146, $e->getErrorCode());
        }
        // query() does not, and neither goes on.
        self::assertSame(1, $dbal->getWrappedConnection()->query(sprintf($script, 'two'))->rowCount());
        self::assertSame(['one', 'two'], $dbal->fetchFirstColumn('SELECT title FROM item ORDER BY id'));

        $this->expectException(TableNotFoundException::class);
        $dbal->executeQuery('SELECT 1 FROM nowhere; SELECT 1');
    }

    public function testNestedTransactionsUseSavepoints(): void
    {
        $dbal = self::dbal();
        $dbal->setNestTransactionsWithSavepoints(true);

        $dbal->beginTransaction();
        $dbal->insert('item', ['title' => 'outer']);
        $dbal->beginTransaction();
        $dbal->insert('item', ['title' => 'inner']);
        $dbal->rollBack();
        $dbal->commit();

        self::assertSame(['outer'], $dbal->fetchFirstColumn('SELECT title FROM item'));
    }

    public function testDoctrineRecognisesTheErrors(): void
    {
        $dbal = self::dbal();
        $connection = $dbal->getWrappedConnection();
        $dbal->insert('item', ['title' => 'dup']);
        self::assertNull($connection->errorCode());
        self::assertSame(['00000', null, null], $connection->errorInfo());

        try {
            $dbal->insert('item', ['title' => 'dup']);
            self::fail('The unique index must be enforced.');
        } catch (UniqueConstraintViolationException $e) {
            self::assertInstanceOf(Exception::class, $e->getPrevious());
            self::assertSame(1062, $e->getErrorCode());
            self::assertSame('23000', $e->getSQLState());
        }
        self::assertSame('23000', $connection->errorCode());
        self::assertSame('23000', $connection->errorInfo()[0]);
        self::assertSame(1062, $connection->errorInfo()[1]);
        self::assertStringContainsString('UNIQUE', $connection->errorInfo()[2]);

        try {
            $dbal->fetchOne('SELECT * FROM missing');
            self::fail('A missing table must be reported.');
        } catch (TableNotFoundException $e) {
            self::assertSame(1146, $e->getErrorCode());
        }

        try {
            $dbal->executeStatement('INSERT INTO item (title) VALUES (NULL)');
            self::fail('NOT NULL must be enforced.');
        } catch (NotNullConstraintViolationException $e) {
            self::assertSame(1048, $e->getErrorCode());
        }

        $dbal->fetchOne('SELECT 1');
        self::assertNull($connection->errorCode());
    }

    public function testAMissingParameterIsADriverError(): void
    {
        $statement = self::driverConnection()->prepare('SELECT ?, ?');
        $statement->bindValue(1, 'a');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('No value was bound to parameter ? number 2');
        $statement->execute();
    }

    public function testOnlyBinaryParametersAreStoredAsBlobs(): void
    {
        $connection = self::driverConnection();
        $statement = $connection->prepare('SELECT typeof(?) AS s, typeof(?) AS b, typeof(?) AS l, typeof(?) AS i, typeof(?) AS d');
        $statement->bindValue(1, 'abc', ParameterType::STRING);
        $statement->bindValue(2, 'abc', ParameterType::BINARY);
        $statement->bindValue(3, 'abc', ParameterType::LARGE_OBJECT);
        $statement->bindValue(4, '5', ParameterType::INTEGER);
        $statement->bindValue(5, 'abc');
        $statement->execute();

        self::assertSame(['s' => 'text', 'b' => 'blob', 'l' => 'blob', 'i' => 'integer', 'd' => 'text'], $statement->fetchAssociative());
    }

    public function testAStatementCanBeExecutedAgainAndReadFromTheStart(): void
    {
        $connection = self::driverConnection();
        $statement = $connection->prepare('SELECT ? AS n UNION ALL SELECT 2 ORDER BY n');

        $statement->execute([1]);
        self::assertSame(1, $statement->fetchOne());
        self::assertSame(2, $statement->fetchOne());
        self::assertFalse($statement->fetchOne());

        $statement->execute([0]);
        self::assertSame([[0], [2]], $statement->fetchAllNumeric());

        $statement->execute([1]);
        self::assertSame(1, $statement->fetchOne());
        self::assertTrue($statement->closeCursor());
        self::assertFalse($statement->fetchOne());
    }

    public function testStatementBinding(): void
    {
        $connection = self::driverConnection();
        $statement = $connection->prepare('SELECT ? AS a, ? AS b, ? AS c, :d AS d, ? AS e');
        self::assertInstanceOf(Statement::class, $statement);

        $bound = 'first';
        self::assertTrue($statement->bindParam(1, $bound));
        self::assertTrue($statement->bindValue(2, '7', ParameterType::INTEGER));
        self::assertTrue($statement->bindValue(3, 1, ParameterType::BOOLEAN));
        self::assertTrue($statement->bindValue('d', null, ParameterType::INTEGER));
        self::assertTrue($statement->bindValue(4, '0', ParameterType::BOOLEAN));
        $bound = 'second';
        self::assertTrue($statement->execute());

        self::assertSame(['a' => 'second', 'b' => 7, 'c' => 1, 'd' => null, 'e' => 0], $statement->fetchAssociative());
        self::assertSame(5, $statement->columnCount());
        self::assertSame(1, $statement->rowCount());
    }

    public function testANegativeParameterAfterAMinusSignIsNotAComment(): void
    {
        $dbal = self::dbal();
        $dbal->insert('item', ['title' => 'a']);
        $dbal->insert('item', ['title' => 'b']);

        // "1--1" is two in MySQL; in SQLite the two dashes would hide the rest of the statement.
        self::assertSame(['b'], $dbal->fetchFirstColumn('SELECT title FROM item WHERE id = 1-? AND title <> ?', [-1, 'z']));
        self::assertSame([], $dbal->fetchFirstColumn('SELECT title FROM item WHERE id = 1-? AND title = ?', [-1, 'a']));
        self::assertSame(0, $dbal->executeStatement('DELETE FROM item WHERE id > 1-? AND title = ?', [-1, 'a']));
        self::assertSame(2, (int) $dbal->fetchOne('SELECT COUNT(*) FROM item'));
    }

    public function testExecuteWithParametersReplacesBoundValues(): void
    {
        $connection = self::driverConnection();
        $statement = $connection->prepare('SELECT ? AS a, ? AS b');
        $statement->bindValue(1, 'ab', ParameterType::BINARY);
        $statement->bindValue(2, 'cd');

        $statement->execute(['x', 'y']);
        self::assertSame(['x', 'y'], $statement->fetchNumeric());

        $named = $connection->prepare('SELECT :a AS a');
        $named->execute(['a' => 'v']);
        self::assertSame('v', $named->fetchOne());

        $none = $connection->prepare('SELECT 1');
        $none->execute([]);
        self::assertSame(1, $none->fetchOne());
    }

    public function testEveryFetchStyle(): void
    {
        $dbal = self::dbal();
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $title) {
            $dbal->insert('item', ['title' => $title]);
        }
        $statement = $dbal->getWrappedConnection()->query('SELECT id, title FROM item ORDER BY id');

        self::assertSame(7, $statement->rowCount());
        self::assertSame(2, $statement->columnCount());
        self::assertSame([0 => 1, 'id' => 1, 1 => 'a', 'title' => 'a'], $statement->fetch());
        self::assertSame(['id' => 2, 'title' => 'b'], $statement->fetch(FetchMode::ASSOCIATIVE));
        self::assertSame([3, 'c'], $statement->fetch(FetchMode::NUMERIC));
        self::assertSame(4, $statement->fetch(FetchMode::COLUMN));
        $object = $statement->fetch(FetchMode::STANDARD_OBJECT);
        self::assertInstanceOf(\stdClass::class, $object);
        self::assertSame(['id' => 5, 'title' => 'e'], (array) $object);
        self::assertSame(6, $statement->fetchColumn());
        self::assertSame('g', $statement->fetchColumn(1));
        self::assertFalse($statement->fetch());
        self::assertFalse($statement->fetchColumn());
        self::assertFalse($statement->fetchNumeric());
        self::assertFalse($statement->fetchAssociative());
        self::assertFalse($statement->fetchOne());
        self::assertSame([], $statement->fetchAll());

        $statement->execute();
        self::assertTrue($statement->setFetchMode(FetchMode::NUMERIC));
        self::assertSame([1, 'a'], $statement->fetch());
        self::assertSame([[2, 'b'], [3, 'c'], [4, 'd'], [5, 'e'], [6, 'f'], [7, 'g']], $statement->fetchAll());

        $statement->execute();
        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g'], $statement->fetchAll(FetchMode::COLUMN, 1));
        $statement->execute();
        self::assertSame([null, null, null, null, null, null, null], $statement->fetchAll(FetchMode::COLUMN, 5));
        $statement->execute();
        self::assertNull($statement->fetchColumn(5));
        self::assertSame([2, 3, 4, 5, 6, 7], $statement->fetchFirstColumn());
        $statement->execute();
        self::assertCount(7, $statement->fetchAllAssociative());
        $statement->execute();
        self::assertSame([1, 'a'], $statement->fetchAllNumeric()[0]);

        $statement->execute();
        $statement->setFetchMode(FetchMode::ASSOCIATIVE);
        $seen = [];
        foreach ($statement as $row) {
            $seen[] = $row['title'];
        }
        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g'], $seen);

        $statement->execute();
        self::assertTrue($statement->closeCursor());
        self::assertFalse($statement->fetch());
        $statement->execute();
        $statement->fetch();
        $statement->free();
        self::assertFalse($statement->fetch());
        $statement->execute();
        self::assertSame([1, 'a'], $statement->fetchNumeric(), 'A new execution starts from the first row.');
    }

    public function testAnUnknownFetchModeIsRejected(): void
    {
        $statement = self::driverConnection()->query('SELECT 1');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported fetch mode 8.');
        $statement->fetch(FetchMode::CUSTOM_OBJECT);
    }

    public function testAnEmptyRowHasNoFirstColumn(): void
    {
        $dbal = self::dbal();
        $statement = $dbal->getWrappedConnection()->query("SELECT title FROM item WHERE title = 'none'");

        self::assertFalse($statement->fetch(FetchMode::COLUMN));
        self::assertSame(0, $statement->rowCount());
        self::assertSame(1, $statement->columnCount());
    }

    public function testWriteStatementsReportAffectedRowsAndErrors(): void
    {
        $connection = self::driverConnection();
        $statement = $connection->prepare('INSERT INTO item (title) VALUES (?), (?)');

        $statement->execute(['a', 'b']);

        self::assertSame(2, $statement->rowCount());
        self::assertSame(0, $statement->columnCount());
        self::assertSame('1', $connection->lastInsertId());
        self::assertSame('1', $connection->lastInsertId('ignored'));
        self::assertNull($statement->errorCode());
        self::assertSame(['00000', null, null], $statement->errorInfo());

        try {
            $statement->execute(['a', 'c']);
            self::fail('The unique index must be enforced.');
        } catch (Exception $e) {
            self::assertSame('23000', $statement->errorCode());
            self::assertSame(1062, $statement->errorInfo()[1]);
        }
    }

    public function testSchemaToolsWork(): void
    {
        $dbal = self::dbal();
        $schema = $dbal->getSchemaManager();

        $table = new Table('child');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('item_id', 'integer', ['notnull' => false]);
        $table->addColumn('caption', 'string', ['length' => 50]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['caption'], 'IDX_caption');
        $table->addForeignKeyConstraint('item', ['item_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_child_item');
        $schema->createTable($table);

        $columns = $schema->listTableColumns('child');
        self::assertSame(['id', 'item_id', 'caption'], array_keys($columns));
        self::assertTrue($columns['id']->getAutoincrement());
        self::assertSame(50, $columns['caption']->getLength());
        self::assertSame(['idx_22b35429126f525e', 'idx_caption', 'primary'], array_keys($schema->listTableIndexes('child')));
        $foreignKeys = $schema->listTableForeignKeys('child');
        self::assertCount(1, $foreignKeys);
        self::assertSame('item', $foreignKeys[0]->getForeignTableName());
        self::assertSame('CASCADE', $foreignKeys[0]->onDelete());

        $dbal->insert('item', ['title' => 'parent']);
        $dbal->insert('child', ['item_id' => 1, 'caption' => 'x']);
        $dbal->delete('item', ['id' => 1]);
        self::assertSame(0, $dbal->fetchOne('SELECT COUNT(*) FROM child'));
    }
}
