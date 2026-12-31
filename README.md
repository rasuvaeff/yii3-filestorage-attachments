# Yii3 Filestorage Attachments

`rasuvaeff/yii3-filestorage-attachments` provides a small database-backed
owner-to-file link service for Yii3 Filestorage. It covers the common
polymorphic attachment case without requiring Active Record.

## Install

```bash
composer require rasuvaeff/yii3-filestorage-attachments
```

The package requires `rasuvaeff/yii3-filestorage` `^1.0` and
`rasuvaeff/yii3-filestorage-db` `^1.0`. It works on the databases `-db`
supports, a closed list: SQLite, MySQL 8.0.17+, MariaDB 10.4+ and PostgreSQL
(CI runs MySQL 8.4, MariaDB 11.8 and PostgreSQL 17). Run the `-db` migrations
first, then register this package's migration namespace:

```php
MigrationService::class => [
    'setSourceNamespaces()' => [[
        'Rasuvaeff\\Yii3FilestorageDb\\Migration',
        'Rasuvaeff\\Yii3FilestorageAttachments\\Migration',
    ]],
],
```

The config plugin supplies `AttachmentTableName` and `Attachments`. It does not
bind `FileScopeProviderInterface`; applications with tenants bind that contract
once, and the same provider is used by `yii3-filestorage-db`.

## Usage

```php
$attachments->attach(
    file: $file,
    ownerType: 'order',
    ownerId: (string) $orderId,
    role: 'invoice',
);

$invoices = $attachments->forOwner(
    ownerType: 'order',
    ownerId: (string) $orderId,
    role: 'invoice',
);

$attachments->detach(
    file: $file,
    ownerType: 'order',
    ownerId: (string) $orderId,
    role: 'invoice',
);
```

An owner is three strings, compared byte for byte and limited in bytes, not
characters:

| Argument | At most | Notes |
|---|---|---|
| `ownerType` | 128 bytes | Non-empty, no NUL byte |
| `ownerId` | 191 bytes | Non-empty, no NUL byte |
| `role` | 64 bytes | Non-empty, no NUL byte; `'default'` when left out |

Anything else is an `InvalidArgumentException` before the database is asked.
A file that cannot be attached is a different mistake and has its own
exception, `Exception\FileNotAttachableException` (an
`InvalidArgumentException` too, and a member of core's `FilestorageException`
family): `attach()` and `sync()` throw it when the file is not visible in the
current scope — it does not exist, belongs to another tenant, or was handed
over under another spelling of its id — and when the file was removed between
that check and the insert, in which case the driver's exception is its
previous one.

`attach()` is idempotent and returns `false` when the exact link already
exists. `forOwner()` returns `list<Attachment>` in insertion order; omit
`role` to list every role. `detachOwner()` removes every role and file link for
an owner and must be called by the application or an Active Record lifecycle
when that owner is deleted.

"Exactly one invoice per order" is `sync()` — replacing a role's file set in
one transaction, so a crash cannot leave two invoices where one was meant:

```php
$result = $attachments->sync(
    files: [$newInvoice],
    ownerType: 'order',
    ownerId: (string) $orderId,
    role: 'invoice',
);
// ['added' => 1, 'removed' => 1]
```

Links whose file is not in the list are removed, missing ones added — both
inside one database transaction. Surviving links keep their insertion order
(the list's order is not a sort order; there is deliberately no sort column),
and every file must be visible in the current scope before anything is
written.

Concurrency: syncs of one role run one after another, and the last one to
commit decides the set.

- **PostgreSQL**: `sync()` holds an advisory lock for the role until the
  transaction ends. If you call it inside your own transaction, use READ
  COMMITTED (the default); at REPEATABLE READ it works from the snapshot your
  transaction started with and does not see the other call's links.
- **MySQL, MariaDB**: the delete locks the role's rows. Two concurrent syncs of
  an empty role usually end with one of them failing with a deadlock (error
  1213). Nothing of it is written; retry the call. That is REPEATABLE READ, the
  default. At READ COMMITTED an empty role has no rows to lock and both sets
  stay: serialize such callers yourself.

The table has a real foreign key to `filestorage_file`, so deleting a file row
automatically removes its links. There is deliberately no generic foreign key
to owner tables.

> **SQLite prerequisite:** SQLite enforces `ON DELETE CASCADE` only when every
> connection enables `PRAGMA foreign_keys = ON`. The package does not configure
> connections injected into it — do this in your application's connection
> setup. PostgreSQL enforces the cascade by default.

> **PostgreSQL and SQLite: the cascade needs an index on `file_id`.**
> `M261227000000AddFilestorageAttachmentFileIdIndex` (0.6.2) adds
> `idx_<table>_file_id` on `(file_id)`. Before it no index led with that
> column — `idx_<table>_file` is `(scope_id, file_id)`, the unique key has it
> last — so removing a file read the whole link table to find its links. Run
> `migrate:up` after upgrading. The migration adds nothing where an index
> already leads with `file_id`: on MySQL and MariaDB, which index a foreign
> key themselves, and wherever you created one by hand. On PostgreSQL a plain
> `CREATE INDEX` blocks writes to the table while it builds; for a large busy
> table create it first with `CREATE INDEX CONCURRENTLY
> idx_filestorage_attachment_file_id ON filestorage_attachment (file_id)` —
> the migration then only records itself.

> **MySQL:** it ignores the column-level `REFERENCES` of the table
> migration, so the constraint comes from the follow-up migration
> `M261127000000AddFilestorageAttachmentFileForeignKey`. Before adding it, that
> migration **deletes links whose file no longer exists** — on an installation
> that ran the table migration earlier, every file removed since left its links
> behind. The migration output prints how many rows it deleted (`Deleted N
> rows`); back up the table first if you need them. It cannot be atomic: MySQL
> commits the `DELETE` before the `ALTER TABLE`, so if adding the constraint
> fails, the deleted links stay deleted. On SQLite, PostgreSQL and MariaDB
> 10.5+ — which creates the foreign key from the column clause — it finds the
> constraint and does nothing.

> **MySQL/MariaDB compare case-insensitively by default.** Owners `aB` and `Ab`
> were one owner there: `forOwner()` listed, and `detachOwner()` removed, the
> other's links. `M261128000000MakeFilestorageAttachmentKeysCaseSensitive`
> (0.6.0) switches `scope_id`, `owner_type`, `owner_id` and `role` to a binary
> NO PAD collation — `utf8mb4_0900_bin` on MySQL 8.0.17+, `utf8mb4_nopad_bin`
> on MariaDB — so case, accents and trailing spaces count: owners `42` and
> `42 ` are two owners (`utf8mb4_bin` is PAD SPACE and would make them one).
> MySQL older than 8.0.17 has no such collation and the migration throws there.
> Run `migrate:up` after upgrading; it rebuilds the table and blocks writes to
> it meanwhile (see `UPGRADE.md`). It does nothing on SQLite and PostgreSQL,
> which already compare exactly.

> **File ids are compared byte for byte.** `file_id` keeps the collation of
> `filestorage_file.id` — a foreign key needs both sides alike — and on MySQL
> and MariaDB that collation ignores case and accents. A `File` handed to
> `attach()` with the id `ABC` was linked as the file `abc`, and
> `detach()` of `ABC` removed the link of `abc`. Since 0.6.1 `attach()` and
> `sync()` refuse a file whose id is not exactly a visible file's
> (`FileNotAttachableException`), `detach()` removes only the link with exactly
> that id, and `forOwner()` never lists a link under another spelling of a
> file's id. No migration is involved. On those servers two file ids that
> differ only in case still cannot both exist (see `yii3-filestorage-db`); the
> bundled id generators produce lowercase UUIDs, so only a custom generator
> can run into it.

## Table names and scope

Set `rasuvaeff/yii3-filestorage-attachments.attachmentTable` and `tablePrefix`
in application params when the defaults conflict. The migration and runtime
service resolve the same typed `AttachmentTableName`.

`tablePrefix` is this package's own: the `tablePrefix` of
`rasuvaeff/yii3-filestorage-db` is **not** inherited. An installation that
prefixes the file tables has to set the same prefix here too, or the link
table is created without it:

```php
// config/common/params.php
'rasuvaeff/yii3-filestorage-db' => ['tablePrefix' => 'app_'],
'rasuvaeff/yii3-filestorage-attachments' => ['tablePrefix' => 'app_'],
```

The foreign key follows `-db`'s file table name on its own — the migration
takes it from `FileTableName`.

With no scope provider, links use an internal empty scope key. With a bound
`FileScopeProviderInterface`, every operation is restricted to its current
scope and a file must be visible in that scope before it can be attached. A
bound provider that returns `null` is a tenant that did not resolve: every
method throws `yii3-filestorage-db`'s `MissingScopeException` rather than fall
back to the empty key (before 0.6.0 it did, and the file lookup ran without a
tenant predicate). `forOwner()` reads the owner's files in one scoped query
(`DbRepository::findMany()`), not one per link.

## Verification

```bash
make build
make test-integration
make rector
```

The integration suite applies the real `yii3-filestorage-db` and attachments
migrations on SQLite and exercises the documented migration path. The same
suite runs against MySQL or PostgreSQL when `FILESTORAGE_TEST_DB` names one (CI
does both); the image needs `pdo_mysql`/`pdo_pgsql`, which `composer:2` lacks:

```bash
docker run --rm --network host -v "$PWD":/app -w /app \
  -e FILESTORAGE_TEST_DB=mysql -e FILESTORAGE_TEST_MYSQL_PORT=3306 \
  <php-image-with-pdo_mysql-and-pdo_pgsql> vendor/bin/testo --suite=Integration
```
