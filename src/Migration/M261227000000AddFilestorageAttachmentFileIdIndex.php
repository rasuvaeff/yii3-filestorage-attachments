<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Migration;

use Rasuvaeff\Yii3FilestorageAttachments\AttachmentTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * Indexes `file_id` where nothing leads with it: on PostgreSQL and SQLite.
 *
 * Removing a file cascades to its links through `file_id`. The table's
 * indexes had that column second (`idx_…_file` is `(scope_id, file_id)`) or
 * last (the unique link key), so the cascade — and any "which owners use this
 * file" lookup — read the whole table for every removed file. MySQL and
 * MariaDB are not affected: InnoDB creates an index for a foreign key itself,
 * and a second one on the same column would only cost every write.
 *
 * So there is no branch per driver, only one question: does an index already
 * lead with `file_id`? If it does — InnoDB's, or one created by hand — `up()`
 * adds nothing, which also makes it safe to run twice. On a large PostgreSQL
 * table the plain `CREATE INDEX` here blocks writes while it builds; create
 * the index first with `CREATE INDEX CONCURRENTLY … (file_id)` and this
 * migration only records itself.
 *
 * `down()` drops the index this migration names and no other.
 *
 * @api
 */
final readonly class M261227000000AddFilestorageAttachmentFileIdIndex implements RevertibleMigrationInterface
{
    public function __construct(
        private AttachmentTableName $table = new AttachmentTableName(),
    ) {}

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        // refresh: a cached schema would not know an index created by hand
        foreach ($b->getDb()->getSchema()->getTableIndexes($this->table->value, refresh: true) as $index) {
            if (($index->columnNames[0] ?? null) === 'file_id') {
                return;
            }
        }

        $b->createIndex($this->table->value, $this->name(), 'file_id');
    }

    #[\Override]
    public function down(MigrationBuilder $b): void
    {
        // the builder skips an index that is not there, so this is a no-op
        // wherever up() found another index and added none
        $b->dropIndex($this->table->value, $this->name());
    }

    private function name(): string
    {
        return sprintf('idx_%s_file_id', $this->table->forIndexName());
    }
}
