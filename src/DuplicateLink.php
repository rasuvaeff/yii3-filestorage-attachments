<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;

/**
 * Whether a failed insert of a link failed on the unique key of the links.
 *
 * Decided by the driver's own answer, like {@see ForeignKeyViolation}. Looking
 * the link up afterwards does not work: under REPEATABLE READ the look-up
 * answers from a snapshot that does not hold the row of the writer that won,
 * and a concurrent `detach()` can remove that row in between.
 *
 * | Engine | A link that is there already is |
 * |---|---|
 * | MySQL, MariaDB | driver code 1062 (`ER_DUP_ENTRY`) naming the key `uq_…_link` and an entry that ends with this file id |
 * | PostgreSQL | SQLSTATE `23505` (`unique_violation`) naming the constraint `uq_…_link` |
 * | SQLite | driver code 19 with `UNIQUE constraint failed: ` and the columns of that key |
 *
 * The file id is checked on MySQL and MariaDB because the key ignores its case
 * there: a link of `ABC` refuses one of `abc`, and is not that link.
 *
 * @internal
 */
final readonly class DuplicateLink
{
    private const int MYSQL_DUPLICATE_ENTRY = 1062;
    private const string PGSQL_UNIQUE_VIOLATION = '23505';
    private const int SQLITE_CONSTRAINT = 19;

    private const int SQLSTATE = 0;
    private const int DRIVER_CODE = 1;
    private const int MESSAGE = 2;

    private function __construct() {}

    public static function caused(
        ConnectionInterface $db,
        IntegrityException $e,
        AttachmentTableName $table,
        string $fileId,
    ): bool {
        // PDO's errorInfo: SQLSTATE, the driver's own code, the driver's message
        $info = $e->errorInfo ?? [];
        $key = preg_quote($table->uniqueKeyName(), '/');

        return match ($db->getDriverName()) {
            // 'filestorage_attachment.uq_…' on MySQL 8, 'uq_…' on MariaDB
            'mysql' => self::answers($info, self::DRIVER_CODE, self::MYSQL_DUPLICATE_ENTRY)
                && self::names($info, '/-' . preg_quote($fileId, '/') . "' for key '(?:[^']+\\.)?{$key}'/"),
            'pgsql' => self::answers($info, self::SQLSTATE, self::PGSQL_UNIQUE_VIOLATION)
                && self::names($info, "/\"{$key}\"/"),
            'sqlite' => self::answers($info, self::DRIVER_CODE, self::SQLITE_CONSTRAINT)
                && self::names($info, '/\AUNIQUE constraint failed: [^\s,]+\.scope_id, .+\.file_id\z/'),
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $info
     */
    private static function answers(array $info, int $index, int|string $expected): bool
    {
        return \array_key_exists($index, $info) && $info[$index] === $expected;
    }

    /**
     * @param array<array-key, mixed> $info
     * @param non-empty-string $pattern
     */
    private static function names(array $info, string $pattern): bool
    {
        return isset($info[self::MESSAGE]) && \is_string($info[self::MESSAGE])
            && preg_match($pattern, $info[self::MESSAGE]) === 1;
    }
}
