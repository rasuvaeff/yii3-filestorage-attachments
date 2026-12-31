<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Tests\Integration;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Id\Uuid7IdGenerator;
use Rasuvaeff\Yii3Filestorage\Mime\FinfoMimeTypeDetector;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3FilestorageAttachments\Attachment;
use Rasuvaeff\Yii3FilestorageAttachments\Attachments;
use Rasuvaeff\Yii3FilestorageAttachments\ExactFileId;
use Rasuvaeff\Yii3FilestorageAttachments\Exception\FileNotAttachableException;
use Rasuvaeff\Yii3FilestorageAttachments\ForeignKeyViolation;
use Rasuvaeff\Yii3FilestorageAttachments\Migration\M260814000000CreateFilestorageAttachmentTable;
use Rasuvaeff\Yii3FilestorageAttachments\Migration\M261127000000AddFilestorageAttachmentFileForeignKey;
use Rasuvaeff\Yii3FilestorageAttachments\Migration\M261128000000MakeFilestorageAttachmentKeysCaseSensitive;
use Rasuvaeff\Yii3FilestorageAttachments\Migration\M261227000000AddFilestorageAttachmentFileIdIndex;
use Rasuvaeff\Yii3FilestorageDb\DbRepository;
use Rasuvaeff\Yii3FilestorageDb\Exception\FileIdConflictException;
use Rasuvaeff\Yii3FilestorageDb\Migration\M260807000000CreateFilestorageFileTable;
use Rasuvaeff\Yii3FilestorageDb\Migration\M260807000001CreateFilestorageBlobTables;
use Rasuvaeff\Yii3FilestorageDb\Migration\M261127000000AddFilestorageFileStorePathIndex;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The attachment migrations and the file cascade on MySQL, MariaDB and
 * PostgreSQL.
 *
 * Every other test runs on SQLite. MySQL parses the column-level
 * `REFERENCES ... ON DELETE CASCADE` of the table migration and ignores it,
 * so removing a file there left its links behind while every SQLite test
 * stayed green. MariaDB 10.5+ creates the constraint from the same clause,
 * like PostgreSQL — the follow-up migration then finds it and does nothing. This applies all migrations, seeds a link that outlived its
 * file the way such an installation has them, and checks that the follow-up
 * migration removes it and that a file removed through core takes its links
 * along.
 *
 * Runs only when `FILESTORAGE_TEST_DB` names a live server; the ungated
 * `database-integration` matrix job in CI supplies all three.
 */
#[Test]
#[CoversNothing]
final class CrossDatabaseMigrationTest
{
    private const string ATTACHMENTS = 'filestorage_attachment';
    private const array TABLES = [
        self::ATTACHMENTS,
        'filestorage_blob_reservation',
        'filestorage_blob',
        'filestorage_file',
    ];

    public function removingAFileRemovesItsLinksOnTheConfiguredDatabase(): void
    {
        $database = getenv('FILESTORAGE_TEST_DB');

        if (!in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true)) {
            Assert::true($database === false || $database === '');

            return;
        }

        $db = $this->connection($database);
        $db->open();

        try {
            $this->dropTables($db);

            $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
            $files = new M260807000000CreateFilestorageFileTable();
            $blobs = new M260807000001CreateFilestorageBlobTables();
            $pathIndex = new M261127000000AddFilestorageFileStorePathIndex();
            $table = new M260814000000CreateFilestorageAttachmentTable();
            $foreignKey = new M261127000000AddFilestorageAttachmentFileForeignKey();
            $keys = new M261128000000MakeFilestorageAttachmentKeysCaseSensitive();
            $files->up($builder);
            $blobs->up($builder);
            $pathIndex->up($builder);
            $table->up($builder);

            $repository = new DbRepository($db);
            $attachments = new Attachments(db: $db, files: $repository);
            $storage = $this->storage($repository);

            $kept = $this->add($storage);
            $attachments->attach(file: $kept, ownerType: 'post', ownerId: '1');
            $orphan = $this->seedOrphanLink(db: $db, storage: $storage, attachments: $attachments, database: $database);

            $foreignKey->up($builder);

            Assert::same($this->fileForeignKeys($db), 1);
            Assert::same($this->links($db, $orphan), 0, 'the link of a file deleted earlier survived');
            Assert::same($this->links($db, $kept->id), 1, 'a live link was deleted');

            $removed = $this->add($storage);
            $attachments->attach(file: $removed, ownerType: 'post', ownerId: '1');
            Assert::same($this->links($db, $removed->id), 1);
            Assert::true($storage->remove($removed->id));
            Assert::same($this->links($db, $removed->id), 0, 'removing a file left its link behind');

            // down() undoes only what up() added; up() again finds no orphans
            // and reuses the index MySQL created for the first constraint
            $foreignKey->down($builder);
            Assert::same($this->fileForeignKeys($db), $database === 'mysql' ? 0 : 1);
            $foreignKey->up($builder);
            Assert::same($this->fileForeignKeys($db), 1);
            Assert::same($this->links($db, $kept->id), 1);

            $keys->up($builder);
            $this->ownersDifferingOnlyInCaseAreApart($attachments, $storage);
            $this->ownersDifferingOnlyInTrailingSpaceAreApart($attachments, $storage);
            $this->fileIdsDifferingOnlyInCaseAreApart($database, $db, $attachments, $repository);
            $this->theFileIdIndexServesTheLookupTheCascadeMakes($database, $db, $builder);
            $this->aFileThatCannotBeAttachedIsOneException($database, $db, $attachments, $repository);
            $this->aLinkCommittedAfterTheSnapshotIsADuplicate($database, $db, $attachments, $storage);
            $this->concurrentSyncsOfAnEmptyRoleDoNotAddUp($database, $db, $attachments, $storage);
            $keys->down($builder);

            $foreignKey->down($builder);
            $table->down($builder);
            $pathIndex->down($builder);
            $blobs->down($builder);
            $files->down($builder);

            foreach (self::TABLES as $name) {
                Assert::null($db->getTableSchema($name, true), "{$name} was not dropped");
            }
        } finally {
            $this->dropTables($db);
            $db->close();
        }
    }

    /**
     * MySQL's default collation compares `aB` and `Ab` (and `Post` and
     * `post`) as equal: one owner saw, and `detachOwner()` removed, the other's
     * links, and the unique key refused the second owner's first link.
     */
    private function ownersDifferingOnlyInCaseAreApart(Attachments $attachments, Storage $storage): void
    {
        $first = $this->add($storage);
        $second = $this->add($storage);

        Assert::true($attachments->attach($first, 'post', 'aB'));
        Assert::true($attachments->attach($second, 'post', 'Ab'), 'a case variant is another owner');
        Assert::true($attachments->attach($first, 'Post', 'aB'), 'a case variant is another owner type');
        Assert::true($attachments->attach($first, 'post', 'aB', 'Cover'));
        Assert::true($attachments->attach($first, 'post', 'aB', 'cover'), 'a case variant is another role');

        Assert::same(
            array_map(static fn(Attachment $a): string => $a->file->id, $attachments->forOwner('post', 'Ab')),
            [$second->id],
        );
        Assert::same($attachments->detachOwner('post', 'Ab'), 1);
        Assert::same(\count($attachments->forOwner('post', 'aB')), 3);
        Assert::same($attachments->detachOwner('Post', 'aB'), 1);
        Assert::same($attachments->detachOwner('post', 'aB'), 3);
    }

    /**
     * `utf8mb4_bin` is PAD SPACE: owner `42 ` was owner `42` — the other's
     * links listed and detached, the first link of the second refused as
     * "already linked". MySQL 8's default collation is NO PAD, so on MySQL the
     * case fix had introduced this match.
     */
    private function ownersDifferingOnlyInTrailingSpaceAreApart(Attachments $attachments, Storage $storage): void
    {
        $first = $this->add($storage);
        $second = $this->add($storage);

        Assert::true($attachments->attach($first, 'post', '42'));
        Assert::true($attachments->attach($second, 'post', '42 '), 'a trailing space is another owner');
        Assert::true($attachments->attach($first, 'post ', '42'), 'a trailing space is another owner type');
        Assert::true($attachments->attach($first, 'post', '42', 'default '), 'a trailing space is another role');

        Assert::same(
            array_map(static fn(Attachment $a): string => $a->file->id, $attachments->forOwner('post', '42 ')),
            [$second->id],
        );
        Assert::same($attachments->detachOwner('post', '42 '), 1);
        Assert::same(\count($attachments->forOwner('post', '42')), 2);
        Assert::same($attachments->detachOwner('post ', '42'), 1);
        Assert::same($attachments->detachOwner('post', '42'), 2);
    }

    /**
     * `file_id` and the file table's primary key keep the default collation —
     * a foreign key needs both sides alike — and on MySQL and MariaDB that
     * one ignores case and accents (on MariaDB trailing spaces too). A file
     * handed over with the id `ABC` was attached as the file `abc`, and
     * detaching `ABC` removed the link of `abc`. The id is compared byte for
     * byte now; PostgreSQL always did.
     *
     * @param 'mysql'|'mariadb'|'pgsql' $database
     */
    private function fileIdsDifferingOnlyInCaseAreApart(
        string $database,
        ConnectionInterface $db,
        Attachments $attachments,
        DbRepository $repository,
    ): void {
        $ids = static fn(array $listed): array => array_map(static fn(Attachment $a): string => $a->file->id, $listed);
        $lower = $this->file('abc');
        $repository->save($lower);
        Assert::true($attachments->attach($lower, 'post', 'case'));

        foreach (['ABC', 'Abc', 'ábc', 'abc '] as $id) {
            // never saved: there is no such file, only one whose id folds to it
            $other = $this->file($id);
            $label = "\"{$id}\" is not \"abc\"";
            $refusal = sprintf('File "%s" is not visible in the current scope', $id);

            foreach (['case', 'elsewhere'] as $ownerId) {
                $refused = null;

                try {
                    $attachments->attach($other, 'post', $ownerId);
                } catch (InvalidArgumentException $exception) {
                    $refused = $exception->getMessage();
                }

                Assert::same($refused, $refusal, $label);
            }

            $refused = null;

            try {
                $attachments->sync([$other], 'post', 'case');
            } catch (InvalidArgumentException $exception) {
                $refused = $exception->getMessage();
            }

            Assert::same($refused, $refusal, $label);
            Assert::false($attachments->detach($other, 'post', 'case'), $label);
            Assert::same($attachments->forOwner('post', 'elsewhere'), [], $label);
            Assert::same($ids($attachments->forOwner('post', 'case')), ['abc'], $label);
        }

        if ($database !== 'pgsql') {
            // A row MySQL and MariaDB accept — their foreign key compares by
            // the collation as well — and the kind attach() used to write.
            // It is not a link of the file `abc`, and only its own spelling
            // removes it.
            $link = ['scope_id' => '', 'owner_type' => 'post', 'owner_id' => 'legacy', 'role' => 'default', 'file_id' => 'ABC'];
            $db->createCommand()->insert(self::ATTACHMENTS, $link)->execute();

            Assert::same($attachments->forOwner('post', 'legacy'), []);
            Assert::false($attachments->detach($lower, 'post', 'legacy'));

            // The key refuses `abc` beside that row, and attach() answers
            // "already linked". No other file is meant by it: the primary key
            // of the file table folds the id as well, so `ABC` cannot exist
            // beside `abc`, and the foreign key ties the row to `abc`.
            Assert::false($attachments->attach($lower, 'post', 'legacy'));
            $conflict = null;

            try {
                $repository->save($this->file('ABC'));
            } catch (FileIdConflictException $exception) {
                $conflict = $exception;
            }

            Assert::notNull($conflict, 'the files `abc` and `ABC` exist side by side');

            // the binary comparison rides beside the key predicate: the link
            // is still found through the unique key, not by scanning the table
            /** @var array<string, mixed>|null $plan */
            $plan = $db->createCommand('EXPLAIN ' . $db->createCommand()->delete(
                self::ATTACHMENTS,
                ExactFileId::condition($db, $link, 'ABC'),
            )->getRawSql())->queryOne();
            Assert::same($plan['key'] ?? null, 'uq_filestorage_attachment_link');

            Assert::true($attachments->detach($this->file('ABC'), 'post', 'legacy'));
        }

        Assert::true($attachments->detach($lower, 'post', 'case'));
        Assert::true($repository->delete('abc'));
    }

    /**
     * The caller's transaction reads first, so its snapshot does not hold the
     * link another connection commits next. Looking the link up answered "no",
     * and `attach()` threw.
     */
    private function aLinkCommittedAfterTheSnapshotIsADuplicate(
        string $database,
        ConnectionInterface $db,
        Attachments $attachments,
        Storage $storage,
    ): void {
        $file = $this->add($storage);
        $other = $this->connection($database);
        $other->open();

        try {
            $theirs = new Attachments(db: $other, files: new DbRepository($other));
            $attached = $db->transaction(static function () use ($attachments, $theirs, $file): bool {
                Assert::same($attachments->forOwner('post', 'snapshot'), []);
                Assert::true($theirs->attach($file, 'post', 'snapshot'));

                return $attachments->attach($file, 'post', 'snapshot');
            }, $database === 'pgsql' ? null : 'REPEATABLE READ');

            Assert::false($attached);
            Assert::same($attachments->detachOwner('post', 'snapshot'), 1);
        } finally {
            $other->close();
        }
    }

    /**
     * PostgreSQL: a sync that has not committed keeps a second one of the same
     * role waiting, also when the role is empty. Another role is not held up.
     */
    private function concurrentSyncsOfAnEmptyRoleDoNotAddUp(
        string $database,
        ConnectionInterface $db,
        Attachments $attachments,
        Storage $storage,
    ): void {
        if ($database !== 'pgsql') {
            return;
        }

        $first = $this->add($storage);
        $second = $this->add($storage);
        $other = $this->connection($database);
        $other->open();

        try {
            $other->createCommand("SET lock_timeout = '200ms'")->execute();
            $theirs = new Attachments(db: $other, files: new DbRepository($other));
            $waited = $db->transaction(static function () use ($attachments, $theirs, $first, $second): bool {
                $attachments->sync([$first], 'post', 'race');
                Assert::same($theirs->sync([$second], 'post', 'race', 'cover'), ['added' => 1, 'removed' => 0]);

                try {
                    $theirs->sync([$second], 'post', 'race');
                } catch (Exception $exception) {
                    return ($exception->errorInfo[0] ?? null) === '55P03';
                }

                return false;
            });

            Assert::true($waited, 'the second sync did not wait for the first');
            Assert::same($theirs->sync([$second], 'post', 'race'), ['added' => 1, 'removed' => 1]);
            Assert::same($attachments->detachOwner('post', 'race'), 2);
        } finally {
            $other->close();
        }
    }

    private function file(string $id): File
    {
        return File::create(
            id: $id,
            storeName: 'upload',
            groupName: 'common',
            relativePath: 'g/' . bin2hex($id),
            originalName: 'a.txt',
            size: 1,
            createdAt: new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'),
        );
    }

    /**
     * Removing a file cascades to its links by `file_id`, and no index led
     * with that column: `idx_…_file` is `(scope_id, file_id)`, the unique key
     * has it last. PostgreSQL then reads the whole table for every removed
     * file. MySQL and MariaDB never did — InnoDB indexes a foreign key itself
     * — so there the migration finds that index and adds nothing.
     *
     * 2,000 links of 200 files, so the planner has something to choose
     * between: on an empty table a sequential scan is the right plan with any
     * index.
     *
     * @param 'mysql'|'mariadb'|'pgsql' $database
     */
    private function theFileIdIndexServesTheLookupTheCascadeMakes(
        string $database,
        ConnectionInterface $db,
        MigrationBuilder $builder,
    ): void {
        $migration = new M261227000000AddFilestorageAttachmentFileIdIndex();
        $this->seedLinks($db, files: 200, linksPerFile: 10);
        if ($database === 'pgsql') {
            $db->createCommand('ANALYZE ' . self::ATTACHMENTS)->execute();
        }

        $statements = [
            'SELECT * FROM ' . self::ATTACHMENTS . " WHERE file_id = 'bulk-7'",
            'DELETE FROM ' . self::ATTACHMENTS . " WHERE file_id = 'bulk-7'",
        ];
        $indexesBefore = $this->indexes($db);
        $before = array_map(fn(string $sql): string => $this->plan($database, $db, $sql), $statements);

        $migration->up($builder);
        if ($database === 'pgsql') {
            $db->createCommand('ANALYZE ' . self::ATTACHMENTS)->execute();
        }
        $indexesAfter = $this->indexes($db);
        $after = array_map(fn(string $sql): string => $this->plan($database, $db, $sql), $statements);

        if ($database === 'pgsql') {
            Assert::same(
                array_diff_key($indexesAfter, $indexesBefore),
                ['idx_filestorage_attachment_file_id' => ['file_id']],
            );
            foreach ($statements as $i => $statement) {
                Assert::string($before[$i])->contains('Seq Scan on ' . self::ATTACHMENTS, $statement);
                Assert::string($before[$i])->notContains('Index', $statement);
                Assert::string($after[$i])->contains('idx_filestorage_attachment_file_id', $statement);
                Assert::string($after[$i])->notContains('Seq Scan', $statement);
            }
        } else {
            // the index InnoDB keeps for the foreign key already leads with
            // `file_id`; a second one would only cost every write
            Assert::same($indexesAfter, $indexesBefore);
            foreach ($statements as $i => $statement) {
                Assert::same($indexesBefore[$before[$i]][0] ?? null, 'file_id', $statement);
                Assert::same($after[$i], $before[$i], $statement);
            }
        }

        // a second run finds an index leading with file_id and adds nothing
        $migration->up($builder);
        Assert::same($this->indexes($db), $indexesAfter);

        // the cascade it serves: the files go, and their links with them
        $db->createCommand('DELETE FROM filestorage_file WHERE id LIKE :ids', [':ids' => 'bulk-%'])->execute();
        Assert::same(
            (int) $db->createCommand(
                'SELECT COUNT(*) FROM ' . self::ATTACHMENTS . ' WHERE owner_type = :type',
                [':type' => 'bulk'],
            )->queryScalar(),
            0,
        );

        // down() drops what up() added — nothing on MySQL and MariaDB
        $migration->down($builder);
        Assert::same($this->indexes($db), $indexesBefore);
    }

    private function seedLinks(ConnectionInterface $db, int $files, int $linksPerFile): void
    {
        $fileRows = [];
        $linkRows = [];
        for ($file = 0; $file < $files; ++$file) {
            $fileRows[] = [
                "bulk-{$file}", 'upload', 'common', "bulk/{$file}", 'a.txt', 1, '{}',
                '2026-01-01T00:00:00.000000+00:00', '2026-01-01T00:00:00.000000+00:00',
            ];
            for ($link = 0; $link < $linksPerFile; ++$link) {
                $linkRows[] = ['', 'bulk', "owner-{$link}", 'default', "bulk-{$file}"];
            }
        }

        $db->createCommand()->insertBatch(
            'filestorage_file',
            $fileRows,
            ['id', 'store_name', 'group_name', 'relative_path', 'original_name', 'size', 'metadata', 'created_at', 'updated_at'],
        )->execute();
        $db->createCommand()->insertBatch(
            self::ATTACHMENTS,
            $linkRows,
            ['scope_id', 'owner_type', 'owner_id', 'role', 'file_id'],
        )->execute();
    }

    /**
     * @return array<string, list<string>> Index name => its columns, in order.
     */
    private function indexes(ConnectionInterface $db): array
    {
        $indexes = [];
        foreach ($db->getSchema()->getTableIndexes(self::ATTACHMENTS, true) as $index) {
            $indexes[$index->name] = array_values($index->columnNames);
        }
        ksort($indexes);

        return $indexes;
    }

    /**
     * The plan as text on PostgreSQL; on MySQL and MariaDB the name of the
     * index the statement is answered through (`''` for none).
     */
    private function plan(string $database, ConnectionInterface $db, string $statement): string
    {
        if ($database === 'pgsql') {
            return implode("\n", array_map(
                static fn(mixed $line): string => (string) $line,
                $db->createCommand('EXPLAIN ' . $statement)->queryColumn(),
            ));
        }

        /** @var array<string, mixed>|null $row */
        $row = $db->createCommand('EXPLAIN ' . $statement)->queryOne();

        return (string) ($row['key'] ?? '');
    }

    /**
     * "This file cannot be attached" is `FileNotAttachableException` whichever
     * way the package found out — and the second way is engine-specific: the
     * file is removed between the look-up and the insert, the foreign key
     * refuses the link, and each driver reports that in its own words
     * (MySQL and MariaDB code 1452, PostgreSQL SQLSTATE 23503). A trigger
     * removes the file at exactly that moment. A duplicate link is not that
     * failure, on any engine.
     *
     * @param 'mysql'|'mariadb'|'pgsql' $database
     */
    private function aFileThatCannotBeAttachedIsOneException(
        string $database,
        ConnectionInterface $db,
        Attachments $attachments,
        DbRepository $repository,
    ): void {
        $ghost = null;

        try {
            $attachments->attach($this->file('ghost'), 'post', 'race');
        } catch (FileNotAttachableException $e) {
            $ghost = $e;
        }

        Assert::same($ghost?->getMessage(), 'File "ghost" is not visible in the current scope');
        Assert::null($ghost?->getPrevious());

        // the classifier on what the server itself answers
        $link = ['scope_id' => '', 'owner_type' => 'post', 'owner_id' => 'race', 'role' => 'default'];
        $raw = static function (array $row) use ($db): ?IntegrityException {
            try {
                $db->createCommand()->insert(self::ATTACHMENTS, $row)->execute();
            } catch (IntegrityException $e) {
                return $e;
            }

            return null;
        };
        $kept = $this->file('race-kept');
        $repository->save($kept);
        Assert::true($attachments->attach($kept, 'post', 'race'));
        $missing = $raw($link + ['file_id' => 'no-such-file']);
        $duplicate = $raw($link + ['file_id' => 'race-kept']);
        Assert::notNull($missing);
        Assert::notNull($duplicate);
        Assert::true(ForeignKeyViolation::caused($db, $missing), $missing?->getMessage());
        Assert::false(ForeignKeyViolation::caused($db, $duplicate), $duplicate?->getMessage());

        // the race itself, through attach() and through sync()
        if ($database === 'pgsql') {
            $db->createCommand(
                'CREATE FUNCTION fs_vanish() RETURNS trigger AS $$ BEGIN '
                . 'DELETE FROM filestorage_file WHERE id = NEW.file_id; RETURN NEW; END $$ LANGUAGE plpgsql',
            )->execute();
            $db->createCommand(
                'CREATE TRIGGER fs_vanish BEFORE INSERT ON ' . self::ATTACHMENTS
                . ' FOR EACH ROW EXECUTE FUNCTION fs_vanish()',
            )->execute();
        } else {
            $db->createCommand(
                'CREATE TRIGGER fs_vanish BEFORE INSERT ON ' . self::ATTACHMENTS
                . ' FOR EACH ROW DELETE FROM filestorage_file WHERE id = NEW.file_id',
            )->execute();
        }

        try {
            foreach (
                [
                    'attach' => static fn(File $file): mixed => $attachments->attach($file, 'post', 'race-2'),
                    'sync' => static fn(File $file): mixed => $attachments->sync([$file], 'post', 'race-2'),
                ] as $how => $write
            ) {
                $file = $this->file("race-{$how}");
                $repository->save($file);
                $refused = null;

                try {
                    $write($file);
                } catch (FileNotAttachableException $e) {
                    $refused = $e;
                }

                Assert::same(
                    $refused?->getMessage(),
                    "File \"race-{$how}\" is no longer there: it was removed while it was being attached",
                    $how,
                );
                Assert::instanceOf($refused?->getPrevious(), IntegrityException::class, $how);
                Assert::same($attachments->forOwner('post', 'race-2'), [], $how);
            }
        } finally {
            $db->createCommand(
                $database === 'pgsql'
                    ? 'DROP TRIGGER fs_vanish ON ' . self::ATTACHMENTS
                    : 'DROP TRIGGER fs_vanish',
            )->execute();
            if ($database === 'pgsql') {
                $db->createCommand('DROP FUNCTION fs_vanish()')->execute();
            }
        }

        Assert::true($attachments->detach($kept, 'post', 'race'));
        $db->createCommand('DELETE FROM filestorage_file WHERE id LIKE :ids', [':ids' => 'race-%'])->execute();
    }

    /**
     * On MySQL the table migration left no constraint, so removing a file
     * keeps its link: the state an existing installation is in. PostgreSQL
     * and MariaDB 10.5+ have the constraint from the start and refuse such a
     * row outright.
     */
    private function seedOrphanLink(
        ConnectionInterface $db,
        Storage $storage,
        Attachments $attachments,
        string $database,
    ): string {
        $file = $this->add($storage);
        $attachments->attach(file: $file, ownerType: 'post', ownerId: '1');

        if ($database === 'mysql') {
            Assert::same($this->fileForeignKeys($db), 0);
            Assert::true($storage->remove($file->id));
            Assert::same($this->links($db, $file->id), 1);

            return $file->id;
        }

        Assert::same($this->fileForeignKeys($db), 1);
        Assert::true($storage->remove($file->id));
        Assert::same($this->links($db, $file->id), 0);

        try {
            $db->createCommand()->insert(self::ATTACHMENTS, [
                'scope_id' => '',
                'owner_type' => 'post',
                'owner_id' => '1',
                'role' => 'default',
                'file_id' => 'missing',
            ])->execute();
            Assert::fail("{$database} accepted a link to a missing file");
        } catch (IntegrityException) {
        }

        return 'missing';
    }

    private function add(Storage $storage): File
    {
        $http = new Psr17Factory();

        return $storage->add(Upload::fromStream($http->createStream('hello'), 'a.txt', $http));
    }

    private function links(ConnectionInterface $db, string $fileId): int
    {
        return (int) $db->createCommand(
            sprintf('SELECT COUNT(*) FROM %s WHERE file_id = :id', self::ATTACHMENTS),
            [':id' => $fileId],
        )->queryScalar();
    }

    private function fileForeignKeys(ConnectionInterface $db): int
    {
        $count = 0;
        foreach ($db->getSchema()->getTableForeignKeys(self::ATTACHMENTS, true) as $key) {
            if ($key->foreignTableName === 'filestorage_file' && $key->columnNames === ['file_id']) {
                Assert::same(strtoupper((string) $key->onDelete), 'CASCADE');
                ++$count;
            }
        }

        return $count;
    }

    private function storage(DbRepository $repository): Storage
    {
        $clock = new StaticClock(new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'));

        return new Storage(
            stores: new StoreRegistry([new InMemoryStore('upload', new Psr17Factory(), $clock)]),
            repository: $repository,
            pathGenerator: new RandomPathGenerator(),
            mimeTypeDetector: new FinfoMimeTypeDetector(),
            idGenerator: new Uuid7IdGenerator($clock),
            policies: new PolicyRegistry(),
            deliveryPolicies: new DeliveryPolicyRegistry(),
            clock: $clock,
            defaultUrlTtl: new DateInterval('PT1H'),
        );
    }

    private function dropTables(ConnectionInterface $db): void
    {
        foreach (self::TABLES as $table) {
            $db->createCommand(sprintf('DROP TABLE IF EXISTS %s', $table))->execute();
        }
    }

    private function connection(string $database): ConnectionInterface
    {
        $cache = new SchemaCache(psrCache: new MemorySimpleCache());
        $mysqlPort = $database === 'mariadb'
            ? (getenv('FILESTORAGE_TEST_MARIADB_PORT') ?: '3307')
            : (getenv('FILESTORAGE_TEST_MYSQL_PORT') ?: '3306');
        $pgsqlPort = getenv('FILESTORAGE_TEST_PGSQL_PORT') ?: '5432';

        return $database !== 'pgsql'
            ? new MysqlConnection(
                driver: new MysqlDriver(
                    dsn: sprintf('mysql:host=127.0.0.1;port=%s;dbname=filestorage;charset=utf8mb4', $mysqlPort),
                    username: 'root',
                    password: 'filestorage',
                ),
                schemaCache: $cache,
            )
            : new PgsqlConnection(
                driver: new PgsqlDriver(
                    dsn: sprintf('pgsql:host=127.0.0.1;port=%s;dbname=filestorage', $pgsqlPort),
                    username: 'postgres',
                    password: 'filestorage',
                ),
                schemaCache: $cache,
            );
    }
}
