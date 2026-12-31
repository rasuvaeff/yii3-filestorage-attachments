<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Tests;

use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\Exception\FilestorageException;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3FilestorageAttachments\Attachment;
use Rasuvaeff\Yii3FilestorageAttachments\Attachments;
use Rasuvaeff\Yii3FilestorageAttachments\DuplicateLink;
use Rasuvaeff\Yii3FilestorageAttachments\ExactFileId;
use Rasuvaeff\Yii3FilestorageAttachments\Exception\FileNotAttachableException;
use Rasuvaeff\Yii3FilestorageAttachments\ForeignKeyViolation;
use Rasuvaeff\Yii3FilestorageAttachments\Migration\M260814000000CreateFilestorageAttachmentTable;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\FixedScope;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\ImpersonatingConnection;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\QueryLog;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\SqliteDatabase;
use Rasuvaeff\Yii3FilestorageDb\DbRepository;
use Rasuvaeff\Yii3FilestorageDb\Exception\MissingScopeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Query\Query;

#[Test]
#[Covers(Attachments::class)]
#[Covers(Attachment::class)]
#[Covers(ExactFileId::class)]
#[Covers(ForeignKeyViolation::class)]
#[Covers(DuplicateLink::class)]
final class AttachmentsTest
{
    private SqliteDatabase $database;
    private Attachments $attachments;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->database = new SqliteDatabase();
        $this->attachments = new Attachments(
            db: $this->database->db,
            files: $this->database->files,
        );
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->database->close();
    }

    public function attachIsIdempotentAndListsRolesInInsertionOrder(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $other = SqliteDatabase::file('file-2', 'sha/da/39/original');
        $this->database->files->save($other);

        Assert::true($this->attachments->attach($file, 'order', 'order-1', 'invoice'));
        Assert::false($this->attachments->attach($file, 'order', 'order-1', 'invoice'));
        Assert::true($this->attachments->attach($other, 'order', 'order-1', 'receipt'));

        $all = $this->attachments->forOwner('order', 'order-1');
        Assert::same(count($all), 2);
        Assert::same($all[0]->file->id, 'file-1');
        Assert::same($all[0]->role, 'invoice');
        Assert::same($all[1]->file->id, 'file-2');
        Assert::same(array_map(static fn(Attachment $a): string => $a->role, $this->attachments->forOwner('order', 'order-1', 'invoice')), ['invoice']);
    }

    public function syncReplacesARolesFileSetInOneCall(): void
    {
        $one = SqliteDatabase::file('file-1');
        $two = SqliteDatabase::file('file-2', 'sha/da/39/original');
        $three = SqliteDatabase::file('file-3', 'sha/da/39/other');
        foreach ([$one, $two, $three] as $file) {
            $this->database->files->save($file);
        }
        $this->attachments->attach($one, 'order', 'order-1', 'invoice');
        $this->attachments->attach($two, 'order', 'order-1', 'invoice');
        $this->attachments->attach($two, 'order', 'order-1', 'receipt'); // another role stays

        $result = $this->attachments->sync([$three], 'order', 'order-1', 'invoice');

        Assert::same($result, ['added' => 1, 'removed' => 2]);
        $invoices = $this->attachments->forOwner('order', 'order-1', 'invoice');
        Assert::same(count($invoices), 1);
        Assert::same($invoices[0]->file->id, 'file-3');
        // The receipt role is not this sync's business.
        $receipts = $this->attachments->forOwner('order', 'order-1', 'receipt');
        Assert::same(count($receipts), 1);
    }

    public function syncCountsEveryAddedLink(): void
    {
        $one = SqliteDatabase::file('file-1');
        $two = SqliteDatabase::file('file-2', 'sha/da/39/original');
        foreach ([$one, $two] as $file) {
            $this->database->files->save($file);
        }

        $result = $this->attachments->sync([$one, $two], 'order', 'order-1', 'invoice');

        Assert::same($result, ['added' => 2, 'removed' => 0]);
    }

    public function refusesARepositoryOnAnotherConnection(): void
    {
        $other = new SqliteDatabase();

        try {
            Expect::exception(InvalidArgumentException::class);
            new Attachments(db: $other->db, files: $this->database->files);
        } finally {
            $other->close();
        }
    }

    /**
     * "This file cannot be attached" is one exception, whichever way the
     * package found out: the pre-check of `attach()` and of `sync()` did not
     * see the file, or the file was removed between the pre-check and the
     * insert and the foreign key refused the link. It is still an
     * `InvalidArgumentException` — what a caller caught before — and a member
     * of the family's marker interface. A bad owner string stays a plain
     * `InvalidArgumentException`: that one is the caller's own argument.
     */
    public function aFileThatCannotBeAttachedIsOneException(): void
    {
        $ghost = SqliteDatabase::file('ghost');
        $refusals = [];

        foreach (
            [
                'attach' => fn() => $this->attachments->attach($ghost, 'order', 'order-1'),
                'sync' => fn() => $this->attachments->sync([$ghost], 'order', 'order-1'),
            ] as $how => $call
        ) {
            try {
                $call();
            } catch (FileNotAttachableException $e) {
                $refusals[$how] = [$e->getMessage(), $e->getPrevious(), $e instanceof FilestorageException];
            }
        }

        $expected = ['File "ghost" is not visible in the current scope', null, true];
        Assert::same($refusals, ['attach' => $expected, 'sync' => $expected]);
        Assert::true(is_subclass_of(FileNotAttachableException::class, InvalidArgumentException::class));

        $owner = null;

        try {
            $this->attachments->attach($ghost, '', 'order-1');
        } catch (InvalidArgumentException $e) {
            $owner = $e;
        }

        Assert::same($owner instanceof \InvalidArgumentException ? $owner::class : null, InvalidArgumentException::class);
    }

    /**
     * The race the pre-check cannot close: the file is there when it is
     * looked up and gone when the link is inserted, and the foreign key says
     * so. The trigger removes the file row at exactly that moment. It used to
     * surface as the driver's `IntegrityException`, which told the caller
     * nothing about which of its arguments was wrong.
     */
    #[DataProvider('writersProvider')]
    public function aFileRemovedBetweenTheCheckAndTheInsertCannotBeAttached(string $method): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->removeTheFileJustBeforeItsLinkIsInserted();
        $refused = null;

        try {
            $method === 'attach'
                ? $this->attachments->attach($file, 'order', 'order-1')
                : $this->attachments->sync([$file], 'order', 'order-1');
        } catch (FileNotAttachableException $e) {
            $refused = $e;
        }

        Assert::same(
            $refused?->getMessage(),
            'File "file-1" is no longer there: it was removed while it was being attached',
        );
        Assert::same($refused?->getCode(), 0);
        Assert::instanceOf($refused?->getPrevious(), IntegrityException::class);
        Assert::same((new Query($this->database->db))->from('filestorage_attachment')->count(), 0);
    }

    public static function writersProvider(): iterable
    {
        yield 'attach' => ['attach'];
        yield 'sync' => ['sync'];
    }

    /**
     * Any other integrity violation is not about the file, and stays what the
     * driver reported.
     */
    public function attachRethrowsAnIntegrityErrorThatIsNotAnExistingLink(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->rejectEveryInsert();

        Expect::exception(IntegrityException::class);
        $this->attachments->attach($file, 'order', 'order-1', 'invoice');
    }

    public function syncRethrowsAnIntegrityErrorThatIsNotAnExistingLink(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->rejectEveryInsert();

        Expect::exception(IntegrityException::class);
        $this->attachments->sync([$file], 'order', 'order-1', 'invoice');
    }

    private function removeTheFileJustBeforeItsLinkIsInserted(): void
    {
        $db = $this->database->db;
        Assert::instanceOf($db, PdoConnectionInterface::class);
        // straight to PDO: the SQLite command splits statements on `;`
        $db->getActivePdo()->exec(
            'CREATE TRIGGER vanish BEFORE INSERT ON filestorage_attachment '
            . 'BEGIN DELETE FROM filestorage_file WHERE id = NEW.file_id; END',
        );
    }

    private function rejectEveryInsert(): void
    {
        $this->rejectEveryInsertAs('UNIQUE constraint failed: forced');
    }

    private function rejectEveryInsertAs(string $message): void
    {
        $this->database->db->getActivePdo()->exec(
            "CREATE TRIGGER reject_insert BEFORE INSERT ON filestorage_attachment BEGIN SELECT RAISE(ABORT, '{$message}'); END;",
        );
    }

    /**
     * The unique key refused the link, and a concurrent `detach()` removed the
     * row that did it before anything could look for it. The answer is still
     * "it was there".
     */
    public function aLinkDetachedRightAfterItRefusedTheInsertIsADuplicate(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->rejectEveryInsertAs(
            'UNIQUE constraint failed: filestorage_attachment.scope_id, filestorage_attachment.owner_type, '
            . 'filestorage_attachment.owner_id, filestorage_attachment.role, filestorage_attachment.file_id',
        );

        Assert::false($this->attachments->attach($file, 'order', 'order-1'));
        Assert::same($this->attachments->sync([$file], 'order', 'order-1'), ['added' => 0, 'removed' => 0]);
    }

    /**
     * A unique key under another name is not recognised by the driver's
     * answer; the link itself is looked for then.
     */
    public function aLinkRefusedByAKeyWithAnotherNameIsFoundByLookingItUp(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        Assert::true($this->attachments->attach($file, 'order', 'order-1'));
        $this->rejectEveryInsert();

        Assert::false($this->attachments->attach($file, 'order', 'order-1'));
    }

    /**
     * The delete of a second sync waits for the first one, but works from a
     * snapshot without its links. The lock has to come before it.
     */
    public function syncLocksTheRoleBeforeItDeletesOnPostgresql(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $lock = 'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))';
        $pgsql = new ImpersonatingConnection($this->database->db, 'pgsql', [$lock => 'SELECT :key']);
        $log = new QueryLog();
        $this->database->db->setLogger($log);

        (new Attachments(db: $pgsql, files: new DbRepository($pgsql)))->sync([$file], 'order', "order-\xff", 'invoice');

        $writes = array_values(array_filter(
            $log->statements,
            static fn(string $sql): bool => preg_match('/^(SELECT \'|DELETE|INSERT)/', $sql) === 1,
        ));
        Assert::same(\count($writes), 3);
        Assert::same($writes[0], 'SELECT \'["filestorage_attachment","","order","order-\ufffd","invoice"]\'');
        Assert::string($writes[1])->contains('DELETE');
    }

    public function syncTakesNoAdvisoryLockOnAnotherDriver(): void
    {
        $mysql = new ImpersonatingConnection($this->database->db, 'mysql');

        (new Attachments(db: $mysql, files: new DbRepository($mysql)))->sync([], 'order', 'order-1');

        Assert::same($mysql->statements, []);
    }

    public function anEmptyListClearsTheRole(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->attachments->attach($file, 'order', 'order-1', 'invoice');

        $result = $this->attachments->sync([], 'order', 'order-1', 'invoice');

        Assert::same($result, ['added' => 0, 'removed' => 1]);
        Assert::same($this->attachments->forOwner('order', 'order-1', 'invoice'), []);
    }

    /**
     * Review pass 2 N-C5: the visibility check read the files one `find()` at
     * a time. One scoped `findMany()` answers for the whole set.
     */
    public function syncChecksTheWholeSetInOneQuery(): void
    {
        $files = [];
        foreach (['file-1', 'file-2', 'file-3', 'file-4'] as $i => $id) {
            $files[] = $file = SqliteDatabase::file($id, "sha/da/39/{$i}");
            $this->database->files->save($file);
        }
        $log = new QueryLog();
        $this->database->db->setLogger($log);

        Assert::same($this->attachments->sync($files, 'order', 'order-1', 'invoice'), ['added' => 4, 'removed' => 0]);
        Assert::same($log->selectsFrom('filestorage_file'), 1);
    }

    /** The first invisible file in the caller's order is the one named, as before. */
    public function syncNamesTheFirstInvisibleFile(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);

        Expect::exception(InvalidArgumentException::class)
            ->withMessageContaining('File "ghost-a" is not visible in the current scope');

        $this->attachments->sync(
            [$file, SqliteDatabase::file('ghost-a', 'sha/da/39/a'), SqliteDatabase::file('ghost-b', 'sha/da/39/b')],
            'order',
            'order-1',
            'invoice',
        );
    }

    /** Nothing is written when any file is invisible — the whole set or none. */
    public function syncRefusesAFileOutsideTheScopeBeforeWriting(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->attachments->attach($file, 'order', 'order-1', 'invoice');

        $ghost = SqliteDatabase::file('ghost', 'sha/da/39/ghost');

        Expect::exception(InvalidArgumentException::class)
            ->withMessageContaining('is not visible in the current scope');

        $this->attachments->sync([$ghost], 'order', 'order-1', 'invoice');

        // The existing link survived the refusal.
        Assert::same(count($this->attachments->forOwner('order', 'order-1', 'invoice')), 1);
    }

    public function syncKeepsSurvivingLinksInInsertionOrder(): void
    {
        $one = SqliteDatabase::file('file-1');
        $two = SqliteDatabase::file('file-2', 'sha/da/39/original');
        $three = SqliteDatabase::file('file-3', 'sha/da/39/other');
        foreach ([$one, $two, $three] as $file) {
            $this->database->files->save($file);
        }
        $this->attachments->attach($one, 'order', 'order-1', 'gallery');
        $this->attachments->attach($two, 'order', 'order-1', 'gallery');

        $result = $this->attachments->sync([$three, $one, $two], 'order', 'order-1', 'gallery');

        // The two survivors were already linked — only three is new, nothing removed.
        Assert::same($result, ['added' => 1, 'removed' => 0]);
        $ids = array_map(
            static fn(Attachment $a): string => $a->file->id,
            $this->attachments->forOwner('order', 'order-1', 'gallery'),
        );
        // one and two survive in their original insertion order; three is new.
        Assert::same($ids, ['file-1', 'file-2', 'file-3']);
    }

    /** The owner triple is validated before anything is written. */
    public function syncRefusesAnInvalidOwner(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);

        Expect::exception(InvalidArgumentException::class);

        $this->attachments->sync([$file], '', 'order-1');
    }

    /** Sync is scoped: another tenant's identical owner is not this sync's business. */
    public function syncNeverTouchesAnotherScopesLinks(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $other = SqliteDatabase::file('file-2', 'sha/da/39/original');
        $this->database->files->save($other);

        $tenantA = new Attachments(db: $this->database->db, files: $this->database->files, scopes: new FixedScope('tenant-a'));
        $tenantB = new Attachments(db: $this->database->db, files: $this->database->files, scopes: new FixedScope('tenant-b'));
        $tenantA->attach($file, 'order', 'order-1', 'invoice');
        $tenantB->attach($file, 'order', 'order-1', 'invoice');
        $tenantB->attach($other, 'order', 'order-1', 'invoice');

        $result = $tenantA->sync([$other], 'order', 'order-1', 'invoice');

        Assert::same($result, ['added' => 1, 'removed' => 1]);
        Assert::same(count($tenantB->forOwner('order', 'order-1', 'invoice')), 2);
    }

    /**
     * Review pass 1 C2: listing an owner's files read them one `find()` per
     * link. One scoped `findMany()` answers for every link, whatever the
     * number of links and roles.
     */
    public function forOwnerReadsItsFilesInOneQuery(): void
    {
        foreach (['file-1', 'file-2', 'file-3', 'file-4'] as $i => $id) {
            $file = SqliteDatabase::file($id, "sha/da/39/{$i}");
            $this->database->files->save($file);
            $this->attachments->attach($file, 'order', 'order-1', $i < 2 ? 'invoice' : 'receipt');
        }
        $log = new QueryLog();
        $this->database->db->setLogger($log);

        $listed = $this->attachments->forOwner('order', 'order-1');

        Assert::same(
            array_map(static fn(Attachment $attachment): string => $attachment->file->id, $listed),
            ['file-1', 'file-2', 'file-3', 'file-4'],
        );
        Assert::same($log->selectsFrom('filestorage_file'), 1);
        Assert::same($log->selectsFrom('filestorage_attachment'), 1);
    }

    /**
     * An id is a byte string: `ABC` is not the file `abc`, whatever is asked
     * of its links. SQLite compares that way by itself; this pins the contract
     * here, and `CrossDatabaseMigrationTest` on the servers that do not.
     */
    public function aFileIdDifferingOnlyInCaseIsAnotherFile(): void
    {
        $lower = SqliteDatabase::file('abc');
        $upper = SqliteDatabase::file('ABC');
        $this->database->files->save($lower);
        $this->attachments->attach($lower, 'order', 'order-1');

        Assert::false($this->attachments->detach($upper, 'order', 'order-1'));
        Assert::same(
            array_map(
                static fn(Attachment $attachment): string => $attachment->file->id,
                $this->attachments->forOwner('order', 'order-1'),
            ),
            ['abc'],
        );

        Expect::exception(InvalidArgumentException::class)->withMessage('File "ABC" is not visible in the current scope');

        $this->attachments->attach($upper, 'order', 'order-1');
    }

    /**
     * On MySQL and MariaDB the file table's primary key ignores case, and a
     * repository that looks a row up with a plain `id = :id` answers for
     * `ABC` with the file `abc`. `attach()` must not take that for the file it
     * was handed: the link would attach `abc` under an id it does not have.
     */
    public function attachRefusesAFileTheRepositoryFindsUnderAnotherSpellingOfItsId(): void
    {
        $this->makeFileIdsIgnoreCase();
        $this->database->files->save(SqliteDatabase::file('abc'));
        // the premise: this repository answers for `ABC` with the file `abc`
        Assert::same($this->database->files->find('ABC')?->id, 'abc');

        $refused = null;

        try {
            $this->attachments->attach(SqliteDatabase::file('ABC'), 'order', 'order-1');
        } catch (InvalidArgumentException $exception) {
            $refused = $exception->getMessage();
        }

        Assert::same($refused, 'File "ABC" is not visible in the current scope');
        Assert::same((new Query($this->database->db))->from('filestorage_attachment')->count(), 0);
        Assert::true($this->attachments->attach(SqliteDatabase::file('abc'), 'order', 'order-1'));
    }

    /**
     * `file_id` has the collation of the file table's primary key, so on
     * MySQL and MariaDB `file_id = 'ABC'` also matches the link of the file
     * `abc`. There the delete compares the id as bytes too. SQLite has no
     * such cast, so the statement is read rather than run against a link.
     */
    public function detachComparesTheFileIdAsBytesOnTheMysqlDriver(): void
    {
        $log = new QueryLog();
        $this->database->db->setLogger($log);
        $mysql = new ImpersonatingConnection($this->database->db, 'mysql');
        $attachments = new Attachments(db: $mysql, files: new DbRepository($mysql), scopes: new FixedScope('acme'));

        $attachments->detach(SqliteDatabase::file('ABC'), 'order', 'order-1', 'invoice');

        Assert::same($log->statements, [
            'DELETE FROM "filestorage_attachment" WHERE (("scope_id" = \'acme\') AND ("owner_type" = \'order\')'
            . ' AND ("owner_id" = \'order-1\') AND ("role" = \'invoice\') AND ("file_id" = \'ABC\'))'
            . ' AND (CAST("file_id" AS BINARY) = \'ABC\')',
        ]);
    }

    public function detachAndDetachOwnerAreScopedToTheOwner(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->attachments->attach($file, 'order', 'order-1', 'invoice');
        $this->attachments->attach($file, 'order', 'order-1', 'receipt');
        $this->attachments->attach($file, 'order', 'order-2', 'invoice');

        Assert::true($this->attachments->detach($file, 'order', 'order-1', 'invoice'));
        Assert::false($this->attachments->detach($file, 'order', 'order-1', 'invoice'));
        Assert::same($this->attachments->detachOwner('order', 'order-1'), 1);
        Assert::same(count($this->attachments->forOwner('order', 'order-1')), 0);
        Assert::same(count($this->attachments->forOwner('order', 'order-2')), 1);
    }

    public function deletingAFileCascadesItsLinks(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->attachments->attach($file, 'order', 'order-1');

        Assert::true($this->database->files->delete($file->id));
        Assert::same(count($this->attachments->forOwner('order', 'order-1')), 0);
    }

    public function tenantScopePreventsCrossScopeReadAndDelete(): void
    {
        $scope = new FixedScope('tenant-a');
        $database = new SqliteDatabase($scope);

        try {
            $attachments = new Attachments(db: $database->db, files: $database->files, scopes: $scope);
            $file = SqliteDatabase::file('file-1');
            $database->files->save($file);
            $attachments->attach($file, 'order', 'order-1');

            $scope->switchTo('tenant-b');
            Assert::same(count($attachments->forOwner('order', 'order-1')), 0);
            Assert::same($attachments->detachOwner('order', 'order-1'), 0);
            Assert::false($attachments->detach($file, 'order', 'order-1'));

            $fileVisibleInTenantB = SqliteDatabase::file('file-2', 'sha/da/39/tenant-b');
            $database->files->save($fileVisibleInTenantB);
            $database->db->createCommand()->insert('filestorage_attachment', [
                'scope_id' => 'tenant-a',
                'owner_type' => 'order',
                'owner_id' => 'order-1',
                'role' => 'corrupt-cross-scope-link',
                'file_id' => $fileVisibleInTenantB->id,
            ])->execute();
            Assert::same($attachments->forOwner('order', 'order-1'), []);

            $scope->switchTo('tenant-a');
            Assert::same(count($attachments->forOwner('order', 'order-1')), 1);
        } finally {
            $database->close();
        }
    }

    /**
     * The review probe (`nullscope.php`) for this package: a bound provider
     * returning null became scope `''`, and with the repository dropping its
     * predicate a caller could link another tenant's file. Every method now
     * refuses before touching a row.
     */
    public function aBoundProviderReturningNullIsRefusedByEveryMethod(): void
    {
        $scope = new FixedScope('tenant-a');
        $database = new SqliteDatabase($scope);

        try {
            $attachments = new Attachments(db: $database->db, files: $database->files, scopes: $scope);
            $file = SqliteDatabase::file('file-1');
            $database->files->save($file);
            $attachments->attach($file, 'order', 'order-1');

            $scope->switchTo(null);
            $calls = [
                'attach' => static fn(): mixed => $attachments->attach($file, 'order', 'order-2'),
                'detach' => static fn(): mixed => $attachments->detach($file, 'order', 'order-1'),
                'sync' => static fn(): mixed => $attachments->sync([], 'order', 'order-1'),
                'forOwner' => static fn(): mixed => $attachments->forOwner('order', 'order-1'),
                'detachOwner' => static fn(): mixed => $attachments->detachOwner('order', 'order-1'),
            ];
            foreach ($calls as $name => $call) {
                $refused = false;

                try {
                    $call();
                } catch (MissingScopeException) {
                    $refused = true;
                }

                Assert::true($refused, "{$name} must refuse a null scope");
            }

            Assert::same(
                (new \Yiisoft\Db\Query\Query($database->db))->from('filestorage_attachment')->count(),
                1,
                'nothing may have been written or deleted',
            );
        } finally {
            $database->close();
        }
    }

    /**
     * `true` means a row was written, not that no error came back: a trigger
     * or rule that swallows the insert reports zero rows.
     */
    public function attachReportsFalseWhenTheDatabaseDropsTheInsert(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $db = $this->database->db;
        Assert::instanceOf($db, PdoConnectionInterface::class);
        // straight to PDO: the SQLite command splits statements on `;`
        $db->getActivePdo()->exec(
            'CREATE TRIGGER drop_links BEFORE INSERT ON filestorage_attachment BEGIN SELECT RAISE(IGNORE); END',
        );

        Assert::false($this->attachments->attach($file, 'order', 'order-1'));
        Assert::same($this->attachments->forOwner('order', 'order-1'), []);
    }

    public function theNullScopeRefusalNamesTheProviderAndTheFix(): void
    {
        $scope = new FixedScope();
        $database = new SqliteDatabase($scope);

        try {
            $attachments = new Attachments(db: $database->db, files: $database->files, scopes: $scope);

            Expect::exception(MissingScopeException::class)->withMessage(
                FileScopeProviderInterface::class
                . ' is bound but returned no scope, so attachments will not read or write links without a tenant. '
                . 'Establish the tenant first',
            );
            $attachments->detachOwner('order', 'order-1');
        } finally {
            $database->close();
        }
    }

    public function tenantScopePreventsCrossScopeAttach(): void
    {
        $scope = new FixedScope('tenant-a');
        $database = new SqliteDatabase($scope);

        try {
            $attachments = new Attachments(db: $database->db, files: $database->files, scopes: $scope);
            $file = SqliteDatabase::file('file-1');
            $database->files->save($file);

            $scope->switchTo('tenant-b');
            Expect::exception(InvalidArgumentException::class)->withMessageContaining('not visible');
            $attachments->attach($file, 'order', 'order-2');
        } finally {
            $database->close();
        }
    }

    public function acceptsMaximumColumnLengths(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);

        Assert::true($this->attachments->attach(
            $file,
            str_repeat('t', 128),
            str_repeat('i', 191),
            str_repeat('r', 64),
        ));
    }

    #[DataProvider('invalidOwnerParts')]
    public function detachValidatesEveryOwnerPart(string $ownerType, string $ownerId, string $role): void
    {
        Expect::exception(InvalidArgumentException::class);

        $this->attachments->detach(SqliteDatabase::file('file-1'), $ownerType, $ownerId, $role);
    }

    #[DataProvider('invalidAttachOwnerParts')]
    public function attachValidatesEveryOwnerPart(string $ownerType, string $ownerId, string $role, string $message): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessageContaining($message);

        $this->attachments->attach(SqliteDatabase::file('file-1'), $ownerType, $ownerId, $role);
    }

    public function forOwnerValidatesItsArguments(): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessageContaining('Invalid owner type');

        $this->attachments->forOwner('', 'owner-1');
    }

    public function detachOwnerValidatesItsArguments(): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessageContaining('Owner id');

        $this->attachments->detachOwner('order', '');
    }

    public function corruptEmptyRolesAreNotHydrated(): void
    {
        $file = SqliteDatabase::file('file-1');
        $this->database->files->save($file);
        $this->database->db->createCommand()->insert('filestorage_attachment', [
            'scope_id' => '',
            'owner_type' => 'order',
            'owner_id' => 'order-1',
            'role' => '',
            'file_id' => $file->id,
        ])->execute();

        $this->attachments->attach($file, 'order', 'order-1', 'invoice');

        Assert::same(
            array_map(static fn(Attachment $attachment): string => $attachment->role, $this->attachments->forOwner('order', 'order-1')),
            ['invoice'],
        );
    }

    public function forOwnerKeepsInsertionOrderWhenSqliteReversesUnorderedQueries(): void
    {
        $first = SqliteDatabase::file('file-1');
        $second = SqliteDatabase::file('file-2', 'sha/da/39/original');
        $this->database->files->save($first);
        $this->database->files->save($second);
        $this->attachments->attach($first, 'order', 'order-1');
        $this->attachments->attach($second, 'order', 'order-1');
        $this->database->db->createCommand('PRAGMA reverse_unordered_selects = ON')->execute();

        Assert::same(
            array_map(static fn(Attachment $attachment): string => $attachment->file->id, $this->attachments->forOwner('order', 'order-1')),
            ['file-1', 'file-2'],
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidOwnerParts(): iterable
    {
        yield 'empty type' => ['', 'owner-1', 'default'];
        yield 'long type' => [str_repeat('t', 129), 'owner-1', 'default'];
        yield 'nul type' => ["order\0item", 'owner-1', 'default'];
        yield 'empty id' => ['order', '', 'default'];
        yield 'long id' => ['order', str_repeat('i', 192), 'default'];
        yield 'nul id' => ['order', "owner\0id", 'default'];
        yield 'empty role' => ['order', 'owner-1', ''];
        yield 'long role' => ['order', 'owner-1', str_repeat('r', 65)];
        yield 'nul role' => ['order', 'owner-1', "invoice\0draft"];
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidAttachOwnerParts(): iterable
    {
        yield 'empty type' => ['', 'owner-1', 'default', 'Invalid owner type'];
        yield 'empty id' => ['order', '', 'default', 'Owner id'];
        yield 'empty role' => ['order', 'owner-1', '', 'Role'];
    }

    /**
     * The file table as MySQL and MariaDB compare it: an id that ignores case.
     * Built from the DDL the migration produced, so it cannot drift from the
     * schema; the attachment table is recreated to reference the new one.
     */
    private function makeFileIdsIgnoreCase(): void
    {
        $db = $this->database->db;
        $ddl = (string) $db
            ->createCommand("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'filestorage_file'")
            ->queryScalar();
        $folding = str_replace('NOT NULL PRIMARY KEY', 'NOT NULL PRIMARY KEY COLLATE NOCASE', $ddl, $replaced);
        Assert::same($replaced, 1);

        $db->createCommand('DROP TABLE filestorage_attachment')->execute();
        $db->createCommand('DROP TABLE filestorage_file')->execute();
        $db->createCommand($folding)->execute();
        (new M260814000000CreateFilestorageAttachmentTable())->up(
            new MigrationBuilder(db: $db, informer: new NullMigrationInformer()),
        );
    }
}
