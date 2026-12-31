<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Tests;

use Rasuvaeff\Yii3FilestorageAttachments\AttachmentTableName;
use Rasuvaeff\Yii3FilestorageAttachments\DuplicateLink;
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
 * How a link that is there already is told from every other integrity
 * violation, per engine. The integration suite makes the servers answer.
 */
#[Test]
#[Covers(DuplicateLink::class)]
#[Covers(AttachmentTableName::class)]
final class DuplicateLinkTest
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
    public function onlyTheKeyOfTheLinksIsADuplicate(string $driver, ?array $errorInfo, bool $expected): void
    {
        Assert::same(
            DuplicateLink::caused(
                new ImpersonatingConnection($this->database->db, $driver),
                new IntegrityException('SQLSTATE[...]', $errorInfo),
                new AttachmentTableName('app.links'),
                'a.b',
            ),
            $expected,
        );
    }

    public static function answersProvider(): iterable
    {
        $mysql = "Duplicate entry '-post-1-default-a.b' for key 'links.uq_app_links_link'";
        $mariadb = "Duplicate entry '-post-1-default-a.b' for key 'uq_app_links_link'";
        $pgsql = "ERROR:  duplicate key value violates unique constraint \"uq_app_links_link\"\nDETAIL:  Key (…) already exists.";
        $sqlite = 'UNIQUE constraint failed: links.scope_id, links.owner_type, links.owner_id, links.role, links.file_id';

        yield 'MySQL' => ['mysql', ['23000', 1062, $mysql], true];
        yield 'MariaDB' => ['mysql', ['23000', 1062, $mariadb], true];
        yield 'MySQL: another key' => ['mysql', ['23000', 1062, "Duplicate entry '-a.b' for key 'links.PRIMARY'"], false];
        yield 'MySQL: a key whose name ends alike' => ['mysql', ['23000', 1062, "Duplicate entry '-a.b' for key 'my_uq_app_links_link'"], false];
        yield 'MySQL: a key whose name starts alike' => ['mysql', ['23000', 1062, "Duplicate entry '-a.b' for key 'uq_app_links_link2'"], false];
        yield 'MySQL: a file id in another case' => ['mysql', ['23000', 1062, "Duplicate entry '-post-1-default-A.B' for key 'uq_app_links_link'"], false];
        yield 'MySQL: a longer file id' => ['mysql', ['23000', 1062, "Duplicate entry '-post-1-default-a.bc' for key 'uq_app_links_link'"], false];
        yield 'MySQL: the dot of the id is a dot' => ['mysql', ['23000', 1062, "Duplicate entry '-post-1-default-aXb' for key 'uq_app_links_link'"], false];
        yield 'MySQL: another code' => ['mysql', ['23000', 1452, $mysql], false];

        yield 'PostgreSQL' => ['pgsql', ['23505', 7, $pgsql], true];
        yield 'PostgreSQL: another key' => ['pgsql', ['23505', 7, 'ERROR:  … unique constraint "links_pkey"'], false];
        yield 'PostgreSQL: a key whose name ends alike' => ['pgsql', ['23505', 7, 'ERROR:  … "my_uq_app_links_link"'], false];
        yield 'PostgreSQL: another SQLSTATE' => ['pgsql', ['23503', 7, $pgsql], false];

        yield 'SQLite' => ['sqlite', ['23000', 19, $sqlite], true];
        yield 'SQLite: another key' => ['sqlite', ['23000', 19, 'UNIQUE constraint failed: links.id'], false];
        yield 'SQLite: columns after the key' => ['sqlite', ['23000', 19, $sqlite . ', links.id'], false];
        yield 'SQLite: text before the message' => ['sqlite', ['23000', 19, 'forced: ' . $sqlite], false];
        yield 'SQLite: another code' => ['sqlite', ['HY000', 1, $sqlite], false];

        yield 'a MySQL answer on PostgreSQL' => ['pgsql', ['23000', 1062, $mysql], false];
        yield 'a driver this package does not know' => ['oci', ['23000', 1, 'ORA-00001: uq_app_links_link'], false];
        yield 'no error info at all' => ['mysql', null, false];
        yield 'the right code and no message' => ['mysql', ['23000', 1062], false];
        yield 'a message that is not text' => ['mysql', ['23000', 1062, [$mysql]], false];
        yield 'a code given as text' => ['mysql', ['23000', '1062', $mysql], false];
    }
}
