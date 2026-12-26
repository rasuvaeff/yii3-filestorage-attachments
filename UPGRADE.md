# Upgrade

## 0.7 → 1.0

Nothing to change in code or data, no migration. Requires `rasuvaeff/yii3-filestorage` and
`rasuvaeff/yii3-filestorage-db` `^1.0`; raise the family together.

## 0.6.x → 0.7.0

Requires `rasuvaeff/yii3-filestorage` `^0.11` and `rasuvaeff/yii3-filestorage-db` `^0.5` — read their `UPGRADE.md`
first; `-db` has the manual steps of this wave (the deduplication params, a second `filestorage:deduplicate` run in
multi-tenant installations). No migration here.

1. **A file that cannot be attached is `Exception\FileNotAttachableException`.** `attach()` and `sync()` threw a bare
   `InvalidArgumentException` when the file was not visible in the current scope, and the driver's
   `Yiisoft\Db\Exception\IntegrityException` when the file was removed between that check and the insert. Both are
   the new exception now. It extends `InvalidArgumentException`, so `catch (InvalidArgumentException)` keeps
   working for the first case; **a `catch (IntegrityException)` written for the second no longer fires** — catch
   `FileNotAttachableException` (the driver's exception is its previous one). Any other integrity violation is
   still `IntegrityException`, and a bad owner type, owner id or role is still a plain `InvalidArgumentException`.
2. **Check the table prefix.** Nothing changed, but it is documented now: the `tablePrefix` of
   `rasuvaeff/yii3-filestorage-db` is not inherited. If you set one there, set the same value under
   `rasuvaeff/yii3-filestorage-attachments`.

## 0.6.1 → 0.6.2

Run `./yii migrate:up`. `M261227000000AddFilestorageAttachmentFileIdIndex` adds the index `idx_<table>_file_id` on
`(file_id)`, which the cascade from `filestorage_file` uses to find a removed file's links. Until now PostgreSQL and
SQLite read the whole link table for that.

- **MySQL and MariaDB:** nothing changes — InnoDB already keeps an index on the foreign key column, the migration
  finds it and only records itself.
- **PostgreSQL, large table:** a plain `CREATE INDEX` blocks writes to the table while it builds. Create the index
  first, outside the migration, and the migration will find it and add nothing:

  ```sql
  CREATE INDEX CONCURRENTLY idx_filestorage_attachment_file_id ON filestorage_attachment (file_id);
  ```

- The order against the code deploy does not matter: the code does not depend on the index.

## 0.5.x → 0.6.0

1. Requires `rasuvaeff/yii3-filestorage` `^0.10` and `rasuvaeff/yii3-filestorage-db` `^0.4` — see their CHANGELOGs and `-db`'s `UPGRADE.md` (it adds its own migration and the same null-scope refusal).
2. Run `./yii migrate:up`. On MySQL/MariaDB the new
   `M261128000000MakeFilestorageAttachmentKeysCaseSensitive` switches `scope_id`, `owner_type`, `owner_id` and
   `role` to a binary NO PAD collation — `utf8mb4_0900_bin` on MySQL 8.0.17+, `utf8mb4_nopad_bin` on MariaDB.
   Making the comparison stricter cannot fail on existing rows. After it, owner ids, types, roles and tenant ids
   that differ only in case, accents or trailing spaces are different values — if your application relied on
   `Order-1` (or `order-1 `) finding the links of `order-1`, normalise (and trim) the ids it passes.
   - **MySQL older than 8.0.17** has no NO PAD binary collation: the migration throws `RuntimeException` there.
   - **The table is locked for writes while it is rebuilt** (`ALGORITHM=COPY` for a collation change of indexed
     columns): `attach()`, `detach()` and `sync()` wait. Roughly one copy of `filestorage_attachment` — run it in a
     maintenance window on a large table.
   - **Row format `DYNAMIC` is required** (the default since MySQL 5.7.9 and MariaDB 10.2.2) for the rebuilt unique
     key; convert a `COMPACT` table with `ALTER TABLE filestorage_attachment ROW_FORMAT=DYNAMIC` first.
   - `down()` fails while the table holds links that differ only in case — or, on MariaDB, whose default collations
     are PAD SPACE, only in trailing spaces — because the old collation's unique key cannot hold them.
3. Multi-tenant applications: a bound `FileScopeProviderInterface` that returns `null` now makes every
   `Attachments` method throw `MissingScopeException` (it used to fall back to the single-tenant key `''`).
   Make sure the tenant is established wherever attachments are read or written.

## Before 0.5.0 → 0.5.0 (MySQL)

`M261127000000AddFilestorageAttachmentFileForeignKey` deletes links whose file no longer exists, then adds the
foreign key. MariaDB 10.5+ created the key from the table migration already; there the migration does nothing. The deletion is committed before the `ALTER TABLE` (MySQL commits DDL implicitly), so it is not
undone if the constraint cannot be added. To see what would go before running it:

```sql
SELECT COUNT(*) FROM filestorage_attachment a
LEFT JOIN filestorage_file f ON f.id = a.file_id
WHERE f.id IS NULL;
```

The migration prints the number it deleted (`Deleted N rows`).
