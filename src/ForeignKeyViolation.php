<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;

/**
 * Whether a failed insert of a link failed on the foreign key to the file.
 *
 * `yiisoft/db` raises one `IntegrityException` for every constraint — the
 * unique link key, a NOT NULL column, the foreign key — so the driver's own
 * answer is read. Nothing is asked of the database again: looking the file up
 * a second time answers from the snapshot of a REPEATABLE READ transaction,
 * which still shows the file the foreign key has just found missing.
 *
 * | Engine | A link to a missing file is |
 * |---|---|
 * | MySQL, MariaDB | driver code 1452 (`ER_NO_REFERENCED_ROW_2`) naming `file_id` |
 * | PostgreSQL | SQLSTATE `23503` (`foreign_key_violation`) naming `file_id` |
 * | SQLite | driver code 19 with `FOREIGN KEY constraint failed` |
 *
 * Only identifiers are matched in the message on MySQL and PostgreSQL — the
 * column, which is also part of the constraint's name; they translate the
 * sentence around it, never the names. SQLite names nothing, and this table
 * has one foreign key.
 *
 * Anything else, a driver this class does not know included, is not a missing
 * file as far as it is concerned: the exception then passes through unchanged.
 *
 * @internal
 */
final readonly class ForeignKeyViolation
{
    private const int MYSQL_NO_REFERENCED_ROW = 1452;
    private const string PGSQL_FOREIGN_KEY_VIOLATION = '23503';
    private const int SQLITE_CONSTRAINT = 19;

    private const int SQLSTATE = 0;
    private const int DRIVER_CODE = 1;
    private const int MESSAGE = 2;

    private function __construct() {}

    public static function caused(ConnectionInterface $db, IntegrityException $e): bool
    {
        // PDO's errorInfo: SQLSTATE, the driver's own code, the driver's message
        $info = $e->errorInfo ?? [];

        return match ($db->getDriverName()) {
            'mysql' => self::answers($info, self::DRIVER_CODE, self::MYSQL_NO_REFERENCED_ROW)
                && self::names($info, '/file_id/'),
            'pgsql' => self::answers($info, self::SQLSTATE, self::PGSQL_FOREIGN_KEY_VIOLATION)
                && self::names($info, '/file_id/'),
            'sqlite' => self::answers($info, self::DRIVER_CODE, self::SQLITE_CONSTRAINT)
                && self::names($info, '/\AFOREIGN KEY constraint failed\z/'),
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
