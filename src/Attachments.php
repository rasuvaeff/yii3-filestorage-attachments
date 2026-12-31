<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments;

use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3FilestorageAttachments\Exception\FileNotAttachableException;
use Rasuvaeff\Yii3FilestorageDb\DbRepository;
use Rasuvaeff\Yii3FilestorageDb\Exception\MissingScopeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

/**
 * Stores polymorphic, tenant-scoped links between files and application owners.
 *
 * Attachments are idempotent on `(scope, owner type, owner id, role, file)`.
 * The owner side has no foreign key because it may be any application table;
 * call {@see detachOwner()} from the owner's lifecycle when it is deleted.
 *
 * @api
 */
final readonly class Attachments
{
    /** The SQLSTATE class of integrity constraint violations. */
    private const string CONSTRAINT_VIOLATION = '23';

    private string $table;

    /**
     * @throws InvalidArgumentException when the repository uses another connection
     */
    public function __construct(
        private ConnectionInterface $db,
        private DbRepository $files,
        AttachmentTableName $table = new AttachmentTableName(),
        private ?FileScopeProviderInterface $scopes = null,
    ) {
        if (!$files->usesConnection($db)) {
            throw new InvalidArgumentException('Attachments and file repository must use the same database connection');
        }

        $this->table = $table->value;
    }

    /**
     * Adds a link, returning false when the exact link already exists.
     *
     * The scoped repository lookup prevents a caller from linking a file row
     * belonging to another tenant, or one whose id differs from the file's
     * only in case. The unique index handles concurrent callers.
     *
     * @param non-empty-string $ownerType
     * @param non-empty-string $ownerId
     * @param non-empty-string $role
     *
     * @throws FileNotAttachableException When the file is not visible in the
     *         current scope, or was removed while it was being attached.
     * @throws InvalidArgumentException When the owner type, owner id or role
     *         is not acceptable.
     */
    public function attach(File $file, string $ownerType, string $ownerId, string $role = 'default'): bool
    {
        $this->validateOwner($ownerType, $ownerId, $role);
        // The id is compared here as well: on MySQL and MariaDB the file
        // table's primary key ignores case and accents, and a repository that
        // looks the row up with a plain `id = :id` (`-db` before 0.4.1) answers
        // for `ABC` with the file `abc` — the link would then attach that file
        // under an id it does not have.
        $found = $this->files->find($file->id);
        if (!$found instanceof File || $found->id !== $file->id) {
            throw $this->notVisible($file->id);
        }

        $row = [
            'scope_id' => $this->scopeKey(),
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'role' => $role,
            'file_id' => $file->id,
        ];

        try {
            // The savepoint keeps a caller-owned PostgreSQL transaction usable
            // when a concurrent writer wins the unique-key race.
            return $this->db->transaction(
                fn(): int => $this->db->createCommand()->insert($this->table, $row)->execute(),
            ) > 0;
        } catch (IntegrityException $exception) {
            // Do not turn a concurrent file deletion / FK failure into a fake
            // duplicate. Only the exact link is idempotent.
            if ($this->isLinked($row, $exception)) {
                return false;
            }

            throw $this->insertFailure($file->id, $exception);
        }
    }

    /**
     * Removes one link, returning false when it was absent.
     *
     * @param non-empty-string $ownerType
     * @param non-empty-string $ownerId
     * @param non-empty-string $role
     */
    public function detach(File $file, string $ownerType, string $ownerId, string $role = 'default'): bool
    {
        $this->validateOwner($ownerType, $ownerId, $role);

        // exactly this file's link: on MySQL and MariaDB `file_id = 'ABC'`
        // alone would also remove the link of the file `abc`
        return $this->db->createCommand()->delete($this->table, ExactFileId::condition(
            db: $this->db,
            link: [
                'scope_id' => $this->scopeKey(),
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'role' => $role,
                'file_id' => $file->id,
            ],
            fileId: $file->id,
        ))->execute() > 0;
    }

    /**
     * Replaces the file set of one owner's role in a single transaction:
     * links whose file is not in the list are removed, missing ones added.
     *
     * "Exactly one invoice per order" is this call — attach-new + detach-old
     * as two calls can crash between them and leave two invoices. Surviving
     * links keep their insertion order; the list's order is not a sort order
     * (there is deliberately no sort column).
     *
     * Concurrency: syncs of one role run one after another, and the last one
     * to commit decides the set. On PostgreSQL an advisory lock held until
     * the transaction ends does that; on MySQL and MariaDB the delete locks
     * the role's rows, and two syncs of an empty role usually end with one of
     * them failing with a deadlock (1213) — retry it. At READ COMMITTED an
     * empty role has nothing to lock there and both sets stay: serialize
     * those callers. A caller that opened
     * its own PostgreSQL transaction at REPEATABLE READ still works from the
     * snapshot it started with.
     *
     * @param list<File> $files Every file must be visible in the current
     *        scope — checked before anything is written, like {@see attach()}.
     * @param non-empty-string $ownerType
     * @param non-empty-string $ownerId
     * @param non-empty-string $role
     *
     * @return array{added: int, removed: int}
     *
     * @throws FileNotAttachableException When a file is not visible in the
     *         current scope — before anything is written — or was removed
     *         while the set was being written; the transaction is rolled back.
     * @throws InvalidArgumentException When the owner type, owner id or role
     *         is not acceptable.
     */
    public function sync(array $files, string $ownerType, string $ownerId, string $role = 'default'): array
    {
        $this->validateOwner($ownerType, $ownerId, $role);

        $keepIds = array_map(static fn(File $file): string => $file->id, $files);

        // one scoped query for the whole set; the first invisible file in the
        // caller's order is the one named
        $visible = [];
        foreach ($this->files->findMany($keepIds) as $found) {
            $visible[$found->id] = true;
        }
        foreach ($keepIds as $id) {
            if (!isset($visible[$id])) {
                throw $this->notVisible($id);
            }
        }

        return $this->db->transaction(function () use ($files, $keepIds, $ownerType, $ownerId, $role): array {
            $where = [
                'scope_id' => $this->scopeKey(),
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'role' => $role,
            ];
            $this->lockRole(array_values($where));

            $removed = $this->db->createCommand()->delete(
                $this->table,
                $keepIds === [] ? $where : ['and', $where, ['not in', 'file_id', $keepIds]],
            )->execute();

            // No existence pre-check: inserting a link that already exists
            // runs into the unique key, and the catch below treats the exact
            // surviving link as idempotent — the same contract attach() has.
            $added = 0;
            foreach ($files as $file) {
                $row = [
                    'scope_id' => $this->scopeKey(),
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'role' => $role,
                    'file_id' => $file->id,
                ];

                try {
                    // The savepoint keeps this transaction usable when a
                    // surviving link loses the unique-key race: on PostgreSQL
                    // an uncontained integrity error would abort the whole
                    // sync, and the idempotence check below could not even
                    // run.
                    $added += $this->db->transaction(
                        fn(): int => $this->db->createCommand()->insert($this->table, $row)->execute(),
                    );
                } catch (IntegrityException $exception) {
                    // A concurrent writer — or this very sync's surviving
                    // link — won the unique-key race; only the exact link is
                    // idempotent, everything else is real.
                    if (!$this->isLinked($row, $exception)) {
                        throw $this->insertFailure($file->id, $exception);
                    }
                }
            }

            return ['added' => $added, 'removed' => $removed];
        });
    }

    /**
     * Lists links in insertion order, optionally restricted to a role.
     * Missing file rows are skipped: a concurrent file delete can cascade the
     * link after the id query and before hydration.
     *
     * @param non-empty-string $ownerType
     * @param non-empty-string $ownerId
     * @param non-empty-string|null $role
     *
     * @return list<Attachment>
     */
    public function forOwner(string $ownerType, string $ownerId, ?string $role = null): array
    {
        $this->validateOwner($ownerType, $ownerId, $role);

        $where = [
            'scope_id' => $this->scopeKey(),
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
        ];
        if ($role !== null) {
            $where['role'] = $role;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = (new Query($this->db))
            ->from($this->table)
            ->where($where)
            ->orderBy(['id' => SORT_ASC])
            ->all();

        /** @var list<array{non-empty-string, non-empty-string}> $links file id and role, in insertion order */
        $links = [];
        foreach ($rows as $row) {
            $fileId = $row['file_id'] ?? null;
            $rowRole = $row['role'] ?? null;
            if (!is_string($fileId) || $fileId === '' || !is_string($rowRole) || $rowRole === '') {
                continue;
            }

            $links[] = [$fileId, $rowRole];
        }

        // One scoped statement for the whole page of links rather than one
        // per link. A file missing from the answer was deleted concurrently
        // (its link cascades) or is outside the scope; either way it is
        // skipped, as before. A file linked under two roles is asked for
        // twice; findMany() drops the repeat, and the map is keyed by id.
        // findMany() compares ids exactly, so a link whose `file_id` differs
        // from the file's id only in case (MySQL and MariaDB accept such a
        // row) is never listed as that file.
        $files = [];
        foreach ($this->files->findMany(array_column($links, 0)) as $file) {
            $files[$file->id] = $file;
        }

        $attachments = [];
        foreach ($links as [$fileId, $rowRole]) {
            $file = $files[$fileId] ?? null;
            if ($file instanceof File) {
                $attachments[] = new Attachment(
                    file: $file,
                    ownerType: $ownerType,
                    ownerId: $ownerId,
                    role: $rowRole,
                );
            }
        }

        return $attachments;
    }

    /**
     * Removes every role and file link for one owner.
     *
     * There is deliberately no generic database cascade for this operation:
     * the owner table is outside this package and may not even be relational.
     *
     * @param non-empty-string $ownerType
     * @param non-empty-string $ownerId
     */
    public function detachOwner(string $ownerType, string $ownerId): int
    {
        $this->validateOwner($ownerType, $ownerId, null);

        return $this->db->createCommand()->delete($this->table, [
            'scope_id' => $this->scopeKey(),
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
        ])->execute();
    }

    /**
     * `''` when no provider is bound — the single-tenant installation. A
     * bound provider returning null is a tenant that did not resolve, and is
     * refused rather than read as "no tenant": `''` would then be a pool every
     * unresolved request shares, exactly as `DbRepository` refuses it.
     *
     * @throws MissingScopeException
     */
    private function scopeKey(): string
    {
        if (!$this->scopes instanceof FileScopeProviderInterface) {
            return '';
        }

        return $this->scopes->currentScopeId() ?? throw new MissingScopeException(sprintf(
            '%s is bound but returned no scope, so attachments will not read or write links without a tenant. '
            . 'Establish the tenant first',
            FileScopeProviderInterface::class,
        ));
    }

    private function notVisible(string $fileId): FileNotAttachableException
    {
        return new FileNotAttachableException(sprintf('File "%s" is not visible in the current scope', $fileId));
    }

    /**
     * What a link insert that failed, and left no such link behind, means.
     * The foreign key refusing it is the file having been removed since the
     * look-up — the same answer as the look-up not finding it, said by the
     * same exception. Anything else is not about the file and stays the
     * driver's.
     */
    private function insertFailure(string $fileId, IntegrityException $exception): IntegrityException|FileNotAttachableException
    {
        if (!ForeignKeyViolation::caused($this->db, $exception)) {
            return $exception;
        }

        return new FileNotAttachableException(
            sprintf('File "%s" is no longer there: it was removed while it was being attached', $fileId),
            previous: $exception,
        );
    }

    /**
     * PostgreSQL only: the delete of `sync()` waits for a concurrent one, but
     * then works from the snapshot its statement started with. The links the
     * other sync inserted are not in it, so both sets stayed.
     *
     * @param list<string> $role
     */
    private function lockRole(array $role): void
    {
        if ($this->db->getDriverName() !== 'pgsql') {
            return;
        }

        $key = json_encode([$this->table, ...$role], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->db->createCommand('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [':key' => $key])->execute();
    }

    /**
     * Whether the insert failed because the very link is there.
     *
     * The driver's answer decides. The look-up is for a unique key under
     * another name, and only after a constraint violation: `yiisoft/db` also
     * raises `IntegrityException` for general errors, and after a failed
     * `RELEASE SAVEPOINT` the look-up would find the row of this very call.
     *
     * @param array<string, string> $row
     */
    private function isLinked(array $row, IntegrityException $exception): bool
    {
        if (DuplicateLink::caused($this->db, $exception, new AttachmentTableName($this->table))) {
            return true;
        }

        return str_starts_with((string) ($exception->errorInfo[0] ?? ''), self::CONSTRAINT_VIOLATION)
            && $this->linkExists($row);
    }

    /** @param array<string, string> $row */
    private function linkExists(array $row): bool
    {
        return (new Query($this->db))->from($this->table)->where($row)->exists();
    }

    private function validateOwner(string $ownerType, string $ownerId, ?string $role): void
    {
        if ($ownerType === '' || strlen($ownerType) > 128 || str_contains($ownerType, "\0")) {
            throw new InvalidArgumentException(sprintf('Invalid owner type "%s"', $ownerType));
        }
        if ($ownerId === '' || strlen($ownerId) > 191 || str_contains($ownerId, "\0")) {
            throw new InvalidArgumentException('Owner id must be non-empty and at most 191 bytes');
        }
        if ($role !== null && ($role === '' || strlen($role) > 64 || str_contains($role, "\0"))) {
            throw new InvalidArgumentException('Role must be non-empty and at most 64 bytes');
        }
    }
}
