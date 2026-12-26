<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Tests;

use Rasuvaeff\Yii3FilestorageAttachments\ForeignKeyViolation;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\ImpersonatingConnection;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\SqliteDatabase;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Exception\IntegrityException;

/**
 * How a link refused by the file foreign key is told from every other
 * integrity violation, per engine. The messages are the ones the servers in
 * the integration suite really answer (`CrossDatabaseMigrationTest` feeds the
 * classifier live exceptions on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17);
 * this pins the decision, which mutation testing (SQLite only) cannot reach
 * there.
 */
#[Test]
#[Covers(ForeignKeyViolation::class)]
final class ForeignKeyViolationTest
{
    private SqliteDatabase $database;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->database = new SqliteDatabase();
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->database->close();
    }

    /**
     * @param array<int, mixed>|null $errorInfo
     */
    #[DataProvider('answersProvider')]
    public function onlyTheFileForeignKeyIsAMissingFile(string $driver, ?array $errorInfo, bool $expected): void
    {
        Assert::same(
            ForeignKeyViolation::caused(
                new ImpersonatingConnection($this->database->db, $driver),
                new IntegrityException('SQLSTATE[...]', $errorInfo),
            ),
            $expected,
        );
    }

    public static function answersProvider(): iterable
    {
        $mysql = 'Cannot add or update a child row: a foreign key constraint fails (`filestorage`.'
            . '`filestorage_attachment`, CONSTRAINT `fk_filestorage_attachment_file` FOREIGN KEY (`file_id`) '
            . 'REFERENCES `filestorage_file` (`id`) ON DELETE CASCADE)';
        $pgsql = 'ERROR:  insert or update on table "filestorage_attachment" violates foreign key constraint '
            . "\"filestorage_attachment_file_id_fkey\"\nDETAIL:  Key (file_id)=(x) is not present in table "
            . '"filestorage_file".';
        $sqlite = 'FOREIGN KEY constraint failed';

        yield 'MySQL and MariaDB' => ['mysql', ['23000', 1452, $mysql], true];
        yield 'MySQL: a duplicate link' => [
            'mysql',
            ['23000', 1062, "Duplicate entry '-post-1-default-file_id' for key 'uq_filestorage_attachment_link'"],
            false,
        ];
        yield 'MySQL: a foreign key on another column' => [
            'mysql',
            ['23000', 1452, 'Cannot add or update a child row: a foreign key constraint fails (FOREIGN KEY (`owner_id`))'],
            false,
        ];
        yield 'MySQL: a parent row that is referenced' => ['mysql', ['23000', 1451, $mysql], false];

        yield 'PostgreSQL' => ['pgsql', ['23503', 7, $pgsql], true];
        yield 'PostgreSQL: a duplicate link' => [
            'pgsql',
            ['23505', 7, "ERROR:  duplicate key value violates unique constraint \"uq_filestorage_attachment_link\"\n"
                . 'DETAIL:  Key (scope_id, owner_type, owner_id, role, file_id)=(…) already exists.'],
            false,
        ];
        yield 'PostgreSQL: a foreign key on another column' => [
            'pgsql',
            ['23503', 7, 'ERROR:  insert or update violates foreign key constraint "app_owner_fkey"'],
            false,
        ];

        yield 'SQLite' => ['sqlite', ['23000', 19, $sqlite], true];
        yield 'SQLite: a duplicate link' => [
            'sqlite',
            ['23000', 19, 'UNIQUE constraint failed: filestorage_attachment.scope_id, filestorage_attachment.file_id'],
            false,
        ];
        yield 'SQLite: a trigger that says so' => ['sqlite', ['23000', 19, 'forced: ' . $sqlite], false];
        yield 'SQLite: text after the message' => ['sqlite', ['23000', 19, $sqlite . ' (forced)'], false];
        yield 'SQLite: the right text under another code' => ['sqlite', ['HY000', 1, $sqlite], false];

        // the right answer of one engine is not an answer of another
        yield 'a MySQL answer on PostgreSQL' => ['pgsql', ['23000', 1452, $mysql], false];
        yield 'a PostgreSQL answer on MySQL' => ['mysql', ['23503', 7, $pgsql], false];
        yield 'a SQLite answer on MySQL' => ['mysql', ['23000', 19, $sqlite], false];

        yield 'a driver this package does not know' => ['oci', ['23000', 2291, 'ORA-02291: file_id'], false];
        yield 'no error info at all' => ['sqlite', null, false];
        yield 'the right code beside a message that is not text' => ['sqlite', ['23000', 19, [$sqlite]], false];
        yield 'the right code and no message' => ['mysql', ['23000', 1452], false];
        yield 'the message under another index' => ['mysql', ['23000', 1452, 'no column named', $mysql], false];
        // PostgreSQL is told by SQLSTATE: the driver code beside it plays no part
        yield 'PostgreSQL without a driver code' => ['pgsql', [0 => '23503', 2 => $pgsql], true];
        yield 'MySQL without an SQLSTATE' => ['mysql', [1 => 1452, 2 => $mysql], true];
        yield 'a code given as text' => ['mysql', ['23000', '1452', $mysql], false];
        yield 'an SQLSTATE given as a number' => ['pgsql', [23503, 7, $pgsql], false];
    }
}
