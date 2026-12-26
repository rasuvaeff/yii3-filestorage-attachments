<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Expression\Expression;

/**
 * The condition that matches a link's `file_id` byte for byte on every engine.
 *
 * `file_id` shares the collation of `filestorage_file.id` — a foreign key
 * requires that — and on MySQL and MariaDB that collation ignores case and
 * accents (on MariaDB trailing spaces too). `file_id = 'ABC'` there also
 * matches the link of the file `abc`, so detaching one file removed the link
 * of another. SQLite and PostgreSQL compare exactly already and get nothing
 * added.
 *
 * On the MySQL driver a binary comparison is added to the link's key
 * predicate. The key predicate is still what the server resolves through the
 * unique index; the cast only filters the row it finds. `CAST(... AS BINARY)`,
 * not the `BINARY` operator, which MySQL deprecated in 8.0.27.
 *
 * `M261128000000MakeFilestorageAttachmentKeysCaseSensitive` left this column
 * alone on purpose, and so does this: changing its collation means changing
 * the referenced primary key of another package's table with it.
 *
 * @internal
 */
final readonly class ExactFileId
{
    private const string PARAMETER = ':fs_exact_file_id';

    private function __construct() {}

    /**
     * @param array<string, string> $link The link's key columns, `file_id` among them.
     *
     * @return array<mixed>
     */
    public static function condition(ConnectionInterface $db, array $link, string $fileId): array
    {
        if ($db->getDriverName() !== 'mysql') {
            return $link;
        }

        return [
            'and',
            $link,
            new Expression(
                sprintf('CAST(%s AS BINARY) = %s', $db->getQuoter()->quoteColumnName('file_id'), self::PARAMETER),
                [self::PARAMETER => $fileId],
            ),
        ];
    }
}
