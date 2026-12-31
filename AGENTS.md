# AGENTS.md — yii3-filestorage-attachments

Guidance for AI agents working on this package. Read before changing code.

`rasuvaeff/yii3-filestorage-attachments` stores owner-to-file links for
`rasuvaeff/yii3-filestorage` without an Active Record dependency. The public
namespace is `Rasuvaeff\Yii3FilestorageAttachments`; the main API is
`Attachments`, `Attachment`, `AttachmentTableName`,
`Exception\FileNotAttachableException` and the migrations under
`src/Migration/`. `ExactCollation`, `ExactFileId`, `ForeignKeyViolation`
and `DuplicateLink` are `@internal`.

The package depends on `yii3-filestorage-db` and uses its scoped
`DbRepository`. It owns only the attachment table and its `Attachments` service;
it does not bind core storage contracts or the application's scope provider.

## Golden rules

1. **Verification is mandatory.** Never claim done without fresh green
   `make build` and `make test-integration`.
2. **No suppressions.** No `@psalm-suppress` and no baseline. Fix root causes.
3. **Owner cleanup is explicit.** A polymorphic `owner_type`/`owner_id` pair
   cannot have a meaningful database foreign key. Call `detachOwner()` from
   the application or Active Record lifecycle when an owner is deleted.
4. **Preserve the public contract.** Update both README files, `llms.txt` and
   tests with every API change.

## Commands

No PHP/Composer is available on the host. Use Docker via `make`:

```bash
make build
make test-integration
make cs-fix
make psalm
make rector
make mutation
make release-check
```

`tests/Integration/CrossDatabaseMigrationTest` runs only when
`FILESTORAGE_TEST_DB=mysql|pgsql` names a live server (database `filestorage`,
password `filestorage`; ports via `FILESTORAGE_TEST_MYSQL_PORT` /
`FILESTORAGE_TEST_PGSQL_PORT`). `composer:2` has neither `pdo_mysql` nor
`pdo_pgsql` — use an image with them (`FROM composer:2` +
`docker-php-ext-install pdo_mysql pdo_pgsql`) and `--network host`:

```bash
docker run -d --name fsa-mysql -p 127.0.0.1:13306:3306 \
  -e MYSQL_DATABASE=filestorage -e MYSQL_ROOT_PASSWORD=filestorage mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app \
  -e FILESTORAGE_TEST_DB=mysql -e FILESTORAGE_TEST_MYSQL_PORT=13306 \
  <php-with-pdo-image> vendor/bin/testo --suite=Integration
```

`composer.lock` is gitignored for this library. `examples/` is part of the
public contract and must stay runnable.

## Invariants and migration rules

- Code uses `declare(strict_types=1)`, explicit types, named arguments and
  `#[\Override]` where applicable.
- Validation patterns anchor with `\z`, never `$`; the latter accepts a final
  newline in PCRE.
- Migrations live under `src/Migration/`, use typed table-name value objects,
  and are built through `Injector::make()`.
- `scope_id` is non-null. The empty string represents single-tenant mode;
  SQL `NULL` would let unique indexes admit duplicate unscoped links.
- The empty string is for an **unbound** provider only. A bound provider
  returning null throws `MissingScopeException` (from `-db`); never map it to
  `''`.
- MySQL/MariaDB compare the link key case-insensitively unless
  `M261128000000MakeFilestorageAttachmentKeysCaseSensitive` ran; any new key
  column needs the same binary NO PAD collation there too
  (`utf8mb4_0900_bin` / MariaDB `utf8mb4_nopad_bin`, never `utf8mb4_bin`, which
  ignores trailing spaces; `file_id` excepted — the FK needs the file table's
  collation).
- **A file id is matched byte for byte, without a migration.** `file_id`
  cannot take a binary collation (see above), so the code compares exactly
  instead: `attach()` checks that the file the repository found has exactly
  the id it was handed (`-db` 0.4.0's `find()` answers for `ABC` with the row
  `abc` on MySQL/MariaDB; 0.4.1 is exact by itself), `detach()` builds its
  predicate through `ExactFileId::condition()` (`CAST(file_id AS BINARY) =
  :id` beside the key predicate on the MySQL driver — the unique key is still
  what `EXPLAIN` shows), and `sync()`/`forOwner()` rely on
  `DbRepository::findMany()`, which decides in PHP. A new statement that
  picks a link by `file_id` goes through `ExactFileId` too. Under mutation
  (SQLite only) the case-folding repository is reproduced by rebuilding the
  file table with `COLLATE NOCASE` on `id`
  (`AttachmentsTest::makeFileIdsIgnoreCase()`), and the MySQL statement is
  read off `QueryLog` behind an `ImpersonatingConnection`.
- **An existing link is recognised by the driver's answer.**
  `DuplicateLink::caused()` reads the code and the name of the unique key; a
  look-up after the failed insert missed the winner's row under REPEATABLE READ
  and a row that `detach()` had removed. `linkExists()` is only the fallback
  for a key with another name.
- **`sync()` takes `pg_advisory_xact_lock` first on PostgreSQL.** The delete
  waits for a concurrent sync but works from its own snapshot, so without the
  lock both sets stay. The lock must stay the first statement of the
  transaction.
- **"This file cannot be attached" is one exception.**
  `FileNotAttachableException` (an `InvalidArgumentException` and a
  `FilestorageException`) for both ways of finding out: the scoped look-up of
  `attach()`/`sync()` did not see the file, or the insert failed on the file
  foreign key because the file was removed in between. The second is decided
  by `ForeignKeyViolation::caused()` from the driver's own answer — MySQL and
  MariaDB code 1452, PostgreSQL SQLSTATE 23503, both naming `file_id`; SQLite
  code 19 with `FOREIGN KEY constraint failed` — never by looking the file up
  again: under REPEATABLE READ that read answers from a snapshot which still
  shows the file. The order in the `catch` matters: `isLinked()` first (the
  exact link is idempotent), then the classifier, then the driver's exception
  as it is. Owner strings stay plain `InvalidArgumentException`. The race is
  reproduced with a `BEFORE INSERT` trigger that deletes the file — in the
  unit suite on SQLite and in `CrossDatabaseMigrationTest` on the servers.
- **The package depends on the concrete `DbRepository`, on purpose:**
  `usesConnection()`, `FileTableName` and the foreign key to its table. Do not
  abstract that away. `tablePrefix` here is not inherited from `-db`.
- The file FK is inline because SQLite cannot add a foreign key with a later
  `ALTER TABLE`. MySQL parses that inline `REFERENCES` and **ignores** it
  (MariaDB 10.5+ creates the key, like PostgreSQL), so `M261127000000AddFilestorageAttachmentFileForeignKey` adds the
  constraint wherever the table has none (deleting orphaned links first). Never
  edit an applied migration; fix schema with a new one. Run the
  `yii3-filestorage-db` migration first.
- **An index must lead with `file_id`.** The cascade from `filestorage_file`
  looks links up by `file_id` alone; `(scope_id, file_id)` and the unique key
  (where it is last) do not serve that on PostgreSQL 17 or SQLite, and the
  lookup scanned the table. `M261227000000AddFilestorageAttachmentFileIdIndex`
  adds `idx_<table>_file_id` unless an index already leads with the column —
  one rule instead of a driver branch: InnoDB (MySQL, MariaDB) creates such an
  index for the foreign key, so there the migration is a no-op and a second
  index would only cost writes. `CrossDatabaseMigrationTest` asserts the plans
  on 2,000 seeded links (an empty table is a sequential scan with any index);
  the unit test reads SQLite's `EXPLAIN QUERY PLAN` on the 0.6.1 schema
  (`new SqliteDatabase(fileIdIndex: false)`). A new migration's timestamp must
  be later than every one in `yii3-filestorage-db` too: both namespaces are
  applied as one ordered list.
- **Everything here must run on MySQL and PostgreSQL, not only SQLite.**
  `tests/Integration/CrossDatabaseMigrationTest` applies all migrations and
  removes a file through core on all three servers; CI runs it in the ungated
  `database-integration` matrix job (`mysql integration`,
  `mariadb integration`, `pgsql integration`).
  Mutation runs on SQLite only, so the FK-adding path is unit-tested on a table
  recreated without the constraint.
- The package binds only its own `Attachments` service and table name. It never
  binds `StorageInterface`, `RepositoryInterface` or
  `FileScopeProviderInterface`; those keys belong to other packages or the app.

## When you finish

Run the build and integration gates, `git diff --check`, and update EN/RU docs,
examples and changelog as appropriate.
