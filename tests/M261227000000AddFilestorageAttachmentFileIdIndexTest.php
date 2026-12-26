<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Tests;

use Rasuvaeff\Yii3FilestorageAttachments\AttachmentTableName;
use Rasuvaeff\Yii3FilestorageAttachments\Migration\M260814000000CreateFilestorageAttachmentTable;
use Rasuvaeff\Yii3FilestorageAttachments\Migration\M261227000000AddFilestorageAttachmentFileIdIndex;
use Rasuvaeff\Yii3FilestorageAttachments\Tests\Support\SqliteDatabase;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Removing a file cascades to its links through `file_id`, and before this
 * migration no index led with that column: `idx_…_file` is `(scope_id,
 * file_id)` and the unique key has it last. SQLite then scans the table for
 * every removed file, and so does PostgreSQL — checked there with `EXPLAIN` in
 * `Integration\CrossDatabaseMigrationTest`, where MySQL and MariaDB also show
 * that they need nothing: they index a foreign key themselves.
 */
#[Test]
#[Covers(M261227000000AddFilestorageAttachmentFileIdIndex::class)]
final class M261227000000AddFilestorageAttachmentFileIdIndexTest
{
    private const string INDEX = 'idx_filestorage_attachment_file_id';

    private SqliteDatabase $database;
    private MigrationBuilder $builder;

    #[BeforeTest]
    public function setUp(): void
    {
        // the schema as 0.6.1 left it
        $this->database = new SqliteDatabase(fileIdIndex: false);
        $this->builder = new MigrationBuilder(db: $this->database->db, informer: new NullMigrationInformer());
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->database->close();
    }

    public function upAddsAnIndexOnTheFileIdAlone(): void
    {
        Assert::same($this->indexesLeadingWithTheFileId('filestorage_attachment'), []);

        (new M261227000000AddFilestorageAttachmentFileIdIndex())->up($this->builder);

        Assert::same($this->indexesLeadingWithTheFileId('filestorage_attachment'), [self::INDEX => ['file_id']]);
        Assert::false($this->indexes('filestorage_attachment')[self::INDEX]['unique']);
    }

    /**
     * The statements a cascade and a "who uses this file" lookup come down
     * to. Before: every row is visited. After: only the file's own links.
     */
    #[DataProvider('lookupsByFileIdProvider')]
    public function theLookupByFileIdStopsScanningTheTable(string $statement, string $expected): void
    {
        $before = $this->plan($statement);

        (new M261227000000AddFilestorageAttachmentFileIdIndex())->up($this->builder);
        $after = $this->plan($statement);

        Assert::string($before)->contains('SCAN filestorage_attachment');
        Assert::string($before)->notContains('SEARCH');
        Assert::same($after, $expected);
    }

    public static function lookupsByFileIdProvider(): iterable
    {
        yield 'select' => [
            "SELECT * FROM filestorage_attachment WHERE file_id = 'file-1'",
            'SEARCH filestorage_attachment USING INDEX ' . self::INDEX . ' (file_id=?)',
        ];
        // a delete needs only the rowids, which the index holds
        yield 'delete' => [
            "DELETE FROM filestorage_attachment WHERE file_id = 'file-1'",
            'SEARCH filestorage_attachment USING COVERING INDEX ' . self::INDEX . ' (file_id=?)',
        ];
    }

    /**
     * Re-running is safe, and an index somebody created by hand — on a large
     * PostgreSQL table, `CREATE INDEX CONCURRENTLY` ahead of the migration —
     * is enough whatever it is called and whatever follows `file_id` in it.
     */
    public function anIndexAlreadyLeadingWithTheFileIdIsEnough(): void
    {
        $migration = new M261227000000AddFilestorageAttachmentFileIdIndex();
        $migration->up($this->builder);
        $migration->up($this->builder);

        Assert::same($this->indexesLeadingWithTheFileId('filestorage_attachment'), [self::INDEX => ['file_id']]);

        $migration->down($this->builder);
        $this->database->db
            ->createCommand('CREATE INDEX by_hand ON filestorage_attachment (file_id, role)')
            ->execute();
        // and it need not be the first one the schema lists
        $this->database->db->createCommand('CREATE INDEX later ON filestorage_attachment (role)')->execute();
        $migration->up($this->builder);

        Assert::same(
            $this->indexesLeadingWithTheFileId('filestorage_attachment'),
            ['by_hand' => ['file_id', 'role']],
        );
    }

    /**
     * The schema is read afresh: a cache filled before somebody created the
     * index by hand does not know it, and trusting it adds a second index on
     * the same column.
     */
    public function aStaleSchemaCacheIsNotTrusted(): void
    {
        $schema = $this->database->db->getSchema();
        $schema->getTableIndexes('filestorage_attachment');
        $this->database->db
            ->createCommand('CREATE INDEX by_hand ON filestorage_attachment (file_id)')
            ->execute();
        // the premise: the cache still describes the table without it
        $cached = array_map(
            static fn(object $index): string => (string) $index->name,
            $schema->getTableIndexes('filestorage_attachment'),
        );
        Assert::false(\in_array('by_hand', $cached, strict: true));

        (new M261227000000AddFilestorageAttachmentFileIdIndex())->up($this->builder);

        Assert::same($this->indexesLeadingWithTheFileId('filestorage_attachment'), ['by_hand' => ['file_id']]);
    }

    /**
     * `down()` drops the index this migration added and nothing else: not an
     * index created by hand, and not a thing when there is none.
     */
    public function downDropsOnlyTheIndexThisMigrationAdded(): void
    {
        $migration = new M261227000000AddFilestorageAttachmentFileIdIndex();
        $before = $this->indexes('filestorage_attachment');

        $migration->down($this->builder);
        Assert::same($this->indexes('filestorage_attachment'), $before);

        $migration->up($this->builder);
        Assert::true(\array_key_exists(self::INDEX, $this->indexes('filestorage_attachment')));
        $migration->down($this->builder);
        Assert::same($this->indexes('filestorage_attachment'), $before);

        $this->database->db
            ->createCommand('CREATE INDEX by_hand ON filestorage_attachment (file_id)')
            ->execute();
        $migration->down($this->builder);
        Assert::same($this->indexesLeadingWithTheFileId('filestorage_attachment'), ['by_hand' => ['file_id']]);
    }

    /**
     * Index names are unique per schema on PostgreSQL, so the name follows the
     * table's — and the migration acts on that table only.
     */
    public function theIndexFollowsTheTableName(): void
    {
        $table = new AttachmentTableName('app_attachments');
        (new M260814000000CreateFilestorageAttachmentTable($table))->up($this->builder);

        $migration = new M261227000000AddFilestorageAttachmentFileIdIndex($table);
        $migration->up($this->builder);

        Assert::same(
            $this->indexesLeadingWithTheFileId('app_attachments'),
            ['idx_app_attachments_file_id' => ['file_id']],
        );
        Assert::same($this->indexesLeadingWithTheFileId('filestorage_attachment'), []);

        $migration->down($this->builder);
        Assert::same($this->indexesLeadingWithTheFileId('app_attachments'), []);
    }

    /**
     * @return array<string, array{columns: list<string>, unique: bool}>
     */
    private function indexes(string $table): array
    {
        $indexes = [];
        foreach ($this->database->db->getSchema()->getTableIndexes($table, refresh: true) as $index) {
            $indexes[$index->name] = ['columns' => array_values($index->columnNames), 'unique' => $index->isUnique];
        }
        ksort($indexes);

        return $indexes;
    }

    /**
     * @return array<string, list<string>>
     */
    private function indexesLeadingWithTheFileId(string $table): array
    {
        $leading = [];
        foreach ($this->indexes($table) as $name => $index) {
            if (($index['columns'][0] ?? null) === 'file_id') {
                $leading[$name] = $index['columns'];
            }
        }

        return $leading;
    }

    private function plan(string $statement): string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->database->db->createCommand('EXPLAIN QUERY PLAN ' . $statement)->queryAll();

        return implode(' | ', array_map(static fn(array $row): string => (string) $row['detail'], $rows));
    }
}
