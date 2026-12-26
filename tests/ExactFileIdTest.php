<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Tests;

use Rasuvaeff\Yii3FilestorageAttachments\ExactFileId;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\ImpersonatingConnection;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\SqliteDatabase;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Query\Query;

/**
 * The predicate `detach()` picks a link with. What it does to real rows is
 * checked on the live servers by `CrossDatabaseMigrationTest`; this pins its
 * shape, which mutation testing (SQLite only) cannot reach there.
 */
#[Test]
#[Covers(ExactFileId::class)]
final class ExactFileIdTest
{
    private const array LINK = ['scope_id' => '', 'file_id' => "it's"];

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
     * SQLite and PostgreSQL compare `=` byte for byte already.
     */
    public function enginesThatCompareExactlyGetTheLinkPredicateAsItIs(): void
    {
        Assert::same(ExactFileId::condition($this->database->db, self::LINK, "it's"), self::LINK);
        Assert::same(
            ExactFileId::condition(new ImpersonatingConnection($this->database->db, 'pgsql'), self::LINK, "it's"),
            self::LINK,
        );
    }

    /**
     * The link's own predicate stays first: it is the one the server resolves
     * through the unique key. The cast beside it only filters that row.
     */
    public function theMysqlDriverAddsABinaryComparisonOfTheFileId(): void
    {
        $mysql = new ImpersonatingConnection($this->database->db, 'mysql');

        $sql = (new Query($mysql))
            ->from('filestorage_attachment')
            ->where(ExactFileId::condition($mysql, self::LINK, "it's"))
            ->createCommand()
            ->getRawSql();

        Assert::same(
            $sql,
            'SELECT * FROM "filestorage_attachment" WHERE (("scope_id" = \'\') AND ("file_id" = \'it\'\'s\'))'
            . ' AND (CAST("file_id" AS BINARY) = \'it\'\'s\')',
        );
    }
}
