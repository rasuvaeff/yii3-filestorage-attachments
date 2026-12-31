# Changelog

All notable changes to this package are documented here.

## 1.0.1 — 2026-12-31

- **Fixed:** concurrent `sync()` calls of one role on PostgreSQL kept the files of both: two invoices for one order, and both calls succeeded. They now run one after another under an advisory lock, for an empty role too (#34).
- **Fixed:** `attach()` and `sync()` recognise an existing link by the driver's answer. They looked the link up after the failed insert, and threw `IntegrityException` instead of returning `false` when the call ran inside a transaction of the caller on MySQL or MariaDB, or when a concurrent `detach()` removed the link in between (#34).
- Documentation: two concurrent `sync()` calls of an empty role on MySQL and MariaDB usually end with a deadlock at REPEATABLE READ; both sets stay only at READ COMMITTED.

## 1.0.0 — 2026-12-27

No API change since 0.7.0: this release starts the SemVer promise.

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^1.0` and `rasuvaeff/yii3-filestorage-db` `^1.0`.

## 0.7.0 — 2026-12-26

The API freeze before 1.0. Breaking; see `UPGRADE.md`.

- **Changed (breaking):** requires `rasuvaeff/yii3-filestorage` `^0.11` and `rasuvaeff/yii3-filestorage-db` `^0.5`.
- **Changed (breaking):** "the file cannot be attached" is one exception, the new `Exception\FileNotAttachableException` (`extends \InvalidArgumentException implements FilestorageException`). `attach()` and `sync()` throw it when the file is not visible in the current scope — it was a bare `InvalidArgumentException` — and when the file was removed between that check and the insert, which used to surface as the driver's `IntegrityException` (now the previous exception). The foreign-key failure is recognised by the driver's own answer: MySQL and MariaDB code 1452, PostgreSQL SQLSTATE 23503, SQLite `FOREIGN KEY constraint failed`. Any other integrity violation still passes through, and a bad owner type, owner id or role is still a plain `InvalidArgumentException`.
- Docs: the owner limits (owner type 128 bytes, owner id 191, role 64, no NUL byte); `tablePrefix` of `-db` is not inherited and has to be set here too; the supported databases are a closed list — SQLite, MySQL 8.0.17+, MariaDB 10.4+, PostgreSQL.

## 0.6.2 — 2026-12-26

- **Upgrading:** run `migrate:up` — see `UPGRADE.md`.
- **Fixed:** no index led with `file_id` — `idx_<table>_file` is `(scope_id, file_id)` and the unique key has it last — so on PostgreSQL and SQLite the `ON DELETE CASCADE` lookup read the whole link table for every removed file. New migration `M261227000000AddFilestorageAttachmentFileIdIndex` adds `idx_<table>_file_id` on `(file_id)`. It adds nothing where an index already leads with `file_id`: MySQL and MariaDB index a foreign key themselves (a second index would only cost writes), and an index created by hand counts too — so the migration is safe to re-run. `down()` drops only the index it names. `EXPLAIN` on PostgreSQL 17 for `SELECT`/`DELETE … WHERE file_id = ?` over 2,000 links: `Seq Scan` before, `Bitmap Index Scan on idx_filestorage_attachment_file_id` after; SQLite: `SCAN` before, `SEARCH … USING INDEX` after.

## 0.6.1 — 2026-12-26

- **Fixed:** on MySQL and MariaDB a file id was compared by the default collation of `file_id` and `filestorage_file.id`, which ignores case and accents (MariaDB's also trailing spaces). `attach()` of a `File` with the id `ABC` linked the file `abc` under an id it does not have, and `detach()` of `ABC` removed the link of `abc`. `attach()` now requires the visible file's id to be exactly the one handed over (`InvalidArgumentException` otherwise, as for any invisible file) — also with `yii3-filestorage-db` 0.4.0, whose `find()` answers for the other spelling — and `detach()` adds `CAST(file_id AS BINARY) = :id` on the MySQL driver; the link is still found through the unique key (`EXPLAIN` on MySQL 8.4 and MariaDB 11.8). `sync()` and `forOwner()` were exact already and are now pinned on all three servers. No migration: `M261128000000MakeFilestorageAttachmentKeysCaseSensitive` leaves `file_id` alone because the foreign key needs the file table's collation. PostgreSQL and SQLite compared exactly already.
- Tests: `forOwner()` is pinned to one file query for all of an owner's links (it has read them with a single `findMany()` since 0.6.0; nothing counted the statements).

## 0.6.0 — 2026-11-28

Pre-1.0 review fixes (#20).

- **Changed:** requires `yiisoft/db-migration` `^2.1.1`: 2.1.0 does not report how many rows `MigrationBuilder::delete()` removed, and the FK migration's documented "Deleted N rows" line comes from it.

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.10` and `rasuvaeff/yii3-filestorage-db` `^0.4`. No API change here; built and tested against both (Unit, Integration on SQLite, MySQL 8.4, MariaDB 11.8, PostgreSQL 17).
- **Changed (security):** a bound `FileScopeProviderInterface` returning `null` makes every `Attachments` method throw `Rasuvaeff\Yii3FilestorageDb\Exception\MissingScopeException`. Before, it fell back to the single-tenant scope key `''`, and `attach()`'s file lookup ran without a tenant predicate, so a file of another tenant could be linked.
- **Fixed:** on MySQL/MariaDB the default collation compared `scope_id`, `owner_type`, `owner_id` and `role` case- and accent-insensitively: owner `Ab` saw and `detachOwner()` removed the links of owner `aB`, and the unique key refused `Ab`'s first link, which `attach()` reported as "already linked". New migration `M261128000000MakeFilestorageAttachmentKeysCaseSensitive` switches the four columns to a binary NO PAD collation — `utf8mb4_0900_bin` on MySQL 8.0.17+, `utf8mb4_nopad_bin` on MariaDB, a `RuntimeException` on older MySQL — so case, accents and trailing spaces count (`utf8mb4_bin` is PAD SPACE: owner `42 ` would have been owner `42`, a match MySQL 8's NO PAD default never made). No-op on SQLite/PostgreSQL. Run `migrate:up` after upgrading; on MySQL/MariaDB it rebuilds the table and blocks writes meanwhile — see `UPGRADE.md`.
- `ExactCollation` (`@internal`) picks the collation; the migration only asks the server for `VERSION()` and whether `utf8mb4_0900_bin` exists.
- `forOwner()` reads the linked files with one scoped `DbRepository::findMany()` query instead of one `find()` per link; `sync()` checks the visibility of the whole set the same way (the first invisible file is still the one named).
- Docs: MariaDB 10.5+ creates the file foreign key from the table migration's column-level `REFERENCES` (only MySQL ignores it); README EN/RU, llms.txt, the skill and `M261127000000AddFilestorageAttachmentFileForeignKey`'s docblock said both ignore it. The migration already found the key and did nothing there.
- CI: the `database-integration` matrix gained a `mariadb` leg (`mariadb:11.8`, check name `mariadb integration`); `CrossDatabaseMigrationTest` passes there and checks owners, owner types and roles differing in a trailing space.
- Docs: `M261127000000AddFilestorageAttachmentFileForeignKey` (0.5.0) deletes dangling links before adding the constraint, prints the count (`Deleted N rows`) and cannot be atomic on MySQL — a failed `ALTER` keeps the deletion. Now stated in README EN/RU, llms.txt and `UPGRADE.md`; a test pins the printed count.
- `extra.branch-alias.dev-master` is `0.6.x-dev`.

## 0.5.0 — 2026-11-27

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.9` and `rasuvaeff/yii3-filestorage-db` `^0.3`, so the package installs on the family's 0.9 line (core's 0.9.0 notes list the interface changes for store, repository and key-generator implementers; the attachment API is unchanged). This release no longer installs with core 0.8; stay on 0.4.0 for that.
- Run `migrate:up` after upgrading: `yii3-filestorage-db` 0.3.0 adds `M261127000000AddFilestorageFileStorePathIndex`. The test schema, `MigrationTest`, `CrossDatabaseMigrationTest` and `examples/attachments.php` now apply it with the other `-db` migrations.
- `extra.branch-alias.dev-master` is `0.5.x-dev` (was a stale `0.1.x-dev`).
- `.github/CODEOWNERS` added from the template.
- CI: the backward-compatibility step tolerates a report across a pre-1.0 minor declared in `CHANGELOG.md`, as the template does.

## 0.4.0 — 2026-11-27

- **Fixed:** on MySQL/MariaDB removing a file left its attachment links behind. They parse the table migration's column-level `REFERENCES ... ON DELETE CASCADE` and ignore it, so no foreign key existed. The new migration `M261127000000AddFilestorageAttachmentFileForeignKey` adds it wherever the table has none: it first **deletes links whose file no longer exists** (the migration output prints the count), then adds the cascading constraint. On SQLite and PostgreSQL, which already have the constraint, it does nothing. #17
- Requires `rasuvaeff/yii3-filestorage-db` `^0.2.1`, which fixes deduplicated removes on MySQL and PostgreSQL.
- `CrossDatabaseMigrationTest` runs the migrations and a file removal through core on MySQL 8.4 and PostgreSQL in a new ungated `database-integration` CI job.

## 0.3.1 — 2026-11-27

- Docs: the agent skill printed the `Attachments` class name with doubled backslashes.

## 0.3.0 — 2026-11-27

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.8.2` and `rasuvaeff/yii3-filestorage-db` `^0.2`, so the whole family installs on one line of the core. This release no longer installs with core 0.1; stay on 0.2.1 for those.

## 0.2.1 — 2026-11-19

- The agent skill now has front matter (`name`, `description`), so skill loaders can discover it (#12).
- `make test-integration`, which the README and `AGENTS.md` already referenced, now exists.
- Mutation testing now counts uncovered code (`--with-uncovered`, template mutator settings): overall MSI 95% against `minMsi` 94. Added tests for the migration schema (columns, unique and lookup indexes, `down()`), the connection-mismatch guard, rethrown integrity errors in `attach()` and `sync()`, and the `sync()` added count. No src changes.

## 0.2.0 — 2026-10-28

- `Attachments::sync()`: replace a role's file set in one transaction —
  "exactly one invoice per order" as a single call instead of attach-new +
  detach-old that can crash between them. #7

## 0.1.0 — 2026-08-14

- Add tenant-scoped polymorphic file attachments, roles, migrations and Yii3 wiring.
