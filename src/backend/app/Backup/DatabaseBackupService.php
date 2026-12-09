<?php

namespace App\Backup;

use App\Audit\AuditRecordCategory;
use App\Authorization\RoleCapabilityPolicy;
use App\Database\MigrationRunner;
use App\Database\Schema;
use App\Store\StoreWriteGate;
use DomainException;
use PDO;
use Throwable;

/**
 * The single shared Database Backup workflow behind both the Administrator and
 * the Super Administrator (#69). One workflow, one exporter, one history: the
 * two roles differ only in what the role capability policy lets them do.
 */
final class DatabaseBackupService implements ScheduledBackupRunner
{
    public const OUTCOME_READY = 'ready';
    public const OUTCOME_IN_PROGRESS = 'already_in_progress';
    public const HISTORY_LIMIT = 30;

    public const IN_PROGRESS_LINE = 'A database backup is already being prepared. Wait for it to finish before starting another one.';

    public function __construct(
        private PDO $pdo,
        private RoleCapabilityPolicy $policy,
        private ?string $artifactDirectory = null,
        private ?PDO $coordinationConnection = null,
        private ?string $uploadDirectory = null
    ) {
    }

    public function coordinator(): BackupCoordinator
    {
        return new BackupCoordinator($this->pdo, $this->artifactDirectory, $this->coordinationConnection);
    }

    /**
     * Create one consistent, encrypted database and uploads package and leave a private
     * temporary artifact ready for the requester's download.
     */
    public function create(int $actorUserId, string $actorRole, $requestLease = null): array
    {
        $this->authorizeActor($actorUserId, $actorRole);
        return $this->capture($actorUserId, $actorRole, $requestLease);
    }

    /**
     * The existing scheduled script shares the same capture, coordination, and
     * encrypted package format instead of keeping a second exporter.
     */
    public function createForSystem(?string $filename = null): array
    {
        return $this->capture(null, null, null, $filename);
    }

    private function capture(?int $actorUserId, ?string $actorRole, $requestLease = null, ?string $filename = null): array
    {
        StorePackageFormat::assertRuntime();
        if (RecoveryStore::isPaused()) {
            throw new DomainException('Database recovery is in progress. Finish recovery before creating another backup.');
        }
        $coordinator = $this->coordinator();

        $operationKey = $coordinator->claim((int)$actorUserId, (string)($actorRole ?? 'scheduled'));
        if ($operationKey === null) {
            return [
                'status' => self::OUTCOME_IN_PROGRESS,
                'message' => self::IN_PROGRESS_LINE,
            ];
        }

        $token = bin2hex(random_bytes(24));
        $filename = $filename ?? self::downloadFilename();
        $artifactPath = $coordinator->artifactDirectory() . '/' . $token . '.rmpkg';
        $snapshotAt = gmdate('Y-m-d H:i:s');
        $sqlPath = $coordinator->artifactDirectory() . '/' . $token . '.capture';
        $requestLock = null;
        $keyFingerprint = null;

        try {
            // Drain HTTP writers, including uploaded-file mutations outside the SQL gate.
            if ($requestLease !== null) {
                if (!is_resource($requestLease) || get_resource_type($requestLease) !== 'stream'
                    || realpath((string)(stream_get_meta_data($requestLease)['uri'] ?? '')) !== realpath(RecoveryStore::path('requests.lock'))
                    || !flock($requestLease, LOCK_EX | LOCK_NB)) {
                    throw new DomainException('The existing Store write pause is invalid.');
                }
            } else { $requestLock = RecoveryStore::exclusive(); }
            $coordinator->beginCapture((int)$actorUserId);
            if (Schema::tableExists($this->pdo, 'ml_jobs')
                && $this->pdo->query("SELECT 1 FROM ml_jobs WHERE status IN ('queued','running') LIMIT 1")->fetchColumn()) {
                throw new DomainException('Stop and drain forecasting/background workers before capturing a Store package.');
            }
            $capture = (new DatabaseSnapshotWriter($this->pdo, static function () use ($coordinator, $operationKey): void {
                $coordinator->heartbeat($operationKey);
            }))->write($sqlPath, StorePackageFormat::MAX_CONTENT_BYTES, ['backup_operations', 'store_write_gate', 'schema_migrations', 'cashier_login_sessions']);
            $available = disk_free_space(dirname($sqlPath));
            if ($available === false || $available < 2 * StorePackageFormat::MAX_BYTES) {
                throw new DomainException('Private backup storage needs at least 120 MB of free disk space.');
            }
            $schema = SqlBackupFormat::schema($this->pdo);
            $sql = (string)file_get_contents($sqlPath);
            $files = [];
            $storage = $this->uploadDirectory ?? dirname(__DIR__, 2) . '/storage';
            $references = StorePackageFormat::references(SqlBackupFormat::rows($sql, $schema));
            if (count($references) > StorePackageFormat::MAX_FILES) {
                throw new DomainException('The backup exceeds the limit of 5,000 referenced uploads.');
            }
            if (is_link($storage)) {
                throw new DomainException('The backup upload directory cannot be a link.');
            }
            $contentBytes = strlen($sql);
            foreach ($references as $reference) {
                $path = $storage . '/' . $reference;
                $directory = realpath($storage . '/' . dirname($reference));
                $real = realpath($path);
                if ($real === false || $directory === false || is_link($path) || is_link(dirname($path))
                    || dirname($real) !== $directory || !is_file($real) || filesize($real) > StorePackageFormat::MAX_IMAGE_BYTES) {
                    throw new DomainException('A required upload is missing or unsafe: ' . $reference);
                }
                $contentBytes += (int)filesize($real);
                if ($contentBytes > StorePackageFormat::MAX_CONTENT_BYTES) {
                    throw new DomainException('The database and required uploads exceed the 40 MB content limit.');
                }
                $files[$reference] = (string)file_get_contents($real);
            }
            $originPath = RecoveryStore::path('installation-id');
            if (!is_file($originPath)) RecoveryStore::write('installation-id', bin2hex(random_bytes(16)));
            $package = StorePackageFormat::encode(
                $sql,
                $files,
                $schema,
                trim((string)file_get_contents($originPath)),
                (string)$this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
                [
                    'migrations' => $this->appliedMigrationKeys(),
                    'key_fingerprint' => BackupKeyStore::currentFingerprint(),
                ]
            );
            $handle = fopen($artifactPath, 'xb');
            if ($handle === false) throw new DomainException('The encrypted package could not be opened.');
            chmod($artifactPath, 0600);
            try {
                if (fwrite($handle, $package) !== strlen($package) || !fflush($handle) || !fsync($handle)) {
                    throw new DomainException('The encrypted package could not be saved completely.');
                }
            } finally { fclose($handle); }
            $capture['size'] = strlen($package);
            $capture['files'] = count($files);
            unset($package, $sql, $files);
            $verified = StorePackageFormat::decode(
                (string)file_get_contents($artifactPath),
                $schema,
                null,
                $this->appliedMigrationKeys()
            );
            $snapshotAt = $verified['manifest']['snapshot_at'];
            $keyFingerprint = $verified['key_fingerprint'];
            unset($verified);
            $coordinator->discard($sqlPath);
            $coordinator->releaseCapture();
        } catch (Throwable $exception) {
            $coordinator->abortCapture();
            $coordinator->discard($artifactPath);
            $coordinator->discard($sqlPath);
            $coordinator->fail($operationKey, $exception->getMessage());
            throw $exception;
        } finally {
            if (is_resource($requestLock)) fclose($requestLock);
        }

        try {
            $coordinator->markCaptured(
                $operationKey,
                $token,
                $artifactPath,
                $filename,
                (int)$capture['size'],
                StorePackageFormat::KEY_VERSION,
                StorePackageFormat::CIPHER,
                $snapshotAt
            );
            $coordinator->complete($operationKey);

            $backupId = $this->recordHistory(
                $filename,
                $actorUserId === null ? 'scheduled' : 'manual',
                (int)$capture['size'],
                'completed',
                $actorUserId,
                sprintf(
                    'Encrypted Store package captured. %d table(s), %d record(s). Browser delivery is not confirmed.',
                    (int)$capture['tables'],
                    (int)$capture['rows']
                ),
                $snapshotAt,
                StorePackageFormat::KEY_VERSION,
                StorePackageFormat::CIPHER,
                $actorRole,
                $keyFingerprint,
                $artifactPath,
                $actorUserId === null ? 'scheduled' : 'manual'
            );

        } catch (Throwable $exception) {
            $coordinator->discard($artifactPath);
            $coordinator->fail($operationKey, 'The encrypted package could not be published.');
            throw $exception;
        }

        return [
            'status' => self::OUTCOME_READY,
            'message' => 'Your encrypted Store package is ready to download. Save it off-server and keep its recovery key separately.',
            'backup_id' => $backupId,
            'filename' => $filename,
            'token' => $token,
            'path' => $artifactPath,
            'size' => (int)$capture['size'],
            'snapshot_at' => $snapshotAt,
            'tables' => (int)$capture['tables'],
            'rows' => (int)$capture['rows'],
            'cipher' => StorePackageFormat::CIPHER,
            'key_fingerprint' => $keyFingerprint,
        ];
    }

    /** Applied ledger keys are recorded even though the rows are excluded from the package. */
    private function appliedMigrationKeys(): array
    {
        if (!Schema::tableExists($this->pdo, 'schema_migrations')) {
            return [];
        }
        $runner = new MigrationRunner($this->pdo, dirname(__DIR__, 2) . '/database/migrations');
        // The ledger also carries opaque legacy keys seeded by schema.sql; only
        // migration files this installation knows belong in the package manifest.
        $available = array_flip(array_map(static fn(array $migration): string => (string)$migration['key'], $runner->available()));
        return array_values(array_filter(
            $runner->appliedKeys(),
            static fn(mixed $key): bool => is_string($key) && isset($available[$key])
        ));
    }

    /**
     * Resolve a private temporary download to a real path. The reference is
     * bound to the requester that created it, so a leaked or guessed token
     * never exposes Store data to another account.
     */
    public function resolveDownload(string $token, int $actorUserId, string $actorRole): array
    {
        $this->authorizeActor($actorUserId, $actorRole);
        $token = trim($token);
        if ($token === '' || preg_match('/^[0-9a-f]{48}$/', $token) !== 1) {
            throw new DomainException('That backup download is no longer available. Create a new backup to download it again.');
        }

        $stmt = $this->pdo->prepare(
            "SELECT operation_key, artifact_path, artifact_token, filename, file_size, requested_by
               FROM backup_operations
              WHERE artifact_token = ? AND state = 'completed' AND active_slot IS NULL
              ORDER BY started_at DESC LIMIT 1"
        );
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row === []) {
            throw new DomainException('That backup download is no longer available. Create a new backup to download it again.');
        }
        if ((int)$row['requested_by'] !== $actorUserId) {
            throw new DomainException('That backup download belongs to another requester. Create your own backup to download it.');
        }

        $path = (string)$row['artifact_path'];
        $expectedPath = $this->coordinator()->artifactDirectory() . '/' . $token . '.rmpkg';
        if (!is_file($path) || realpath($path) !== realpath($expectedPath)) {
            throw new DomainException('That backup download is no longer available. Create a new backup to download it again.');
        }

        return [
            'path' => $path,
            'filename' => (string)$row['filename'],
            'size' => (int)$row['file_size'],
            'operation_key' => (string)$row['operation_key'],
        ];
    }

    /**
     * Remove a delivered artifact. Called only after the response has been
     * streamed, so cleanup can never delete a file mid-download.
     */
    public function discardAfterDelivery(string $path): void
    {
        $this->coordinator()->discard($path);
    }

    /**
     * Limited backup history. The Administrator sees only Store-operational
     * backup metadata with safe messages; restore rows and the restricted
     * recovery detail stay with the Super Administrator.
     */
    public function history(string $actorRole, int $limit = self::HISTORY_LIMIT): array
    {
        $this->authorize($actorRole);
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT bh.backup_id, bh.filename, bh.backup_type, bh.file_size, bh.status, bh.created_at,
                       bh.snapshot_at, bh.requested_by_role, bh.envelope_version, bh.cipher, bh.notes, u.display_name,
                       bh.key_fingerprint, bh.artifact_path, bh.trigger_source, bh.verified_at, bh.removed_at
                  FROM backup_history bh
                  LEFT JOIN users u ON u.user_id = bh.performed_by';
        $parameters = [];
        if (!$this->policy->allows($actorRole, RoleCapabilityPolicy::PLATFORM_GOVERNANCE)) {
            $sql .= ' WHERE bh.backup_type = ?';
            $parameters[] = 'manual';
        }
        $sql .= ' ORDER BY bh.created_at DESC LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parameters);
        $isSuperAdministrator = $this->policy->allows($actorRole, RoleCapabilityPolicy::PLATFORM_GOVERNANCE);

        return array_map(static function (array $row) use ($isSuperAdministrator): array {
            $isOperationalCreate = (string)$row['backup_type'] === 'manual';
            $artifactPath = (string)($row['artifact_path'] ?? '');
            $result = [
                'backup_id' => (int)$row['backup_id'],
                'filename' => (string)$row['filename'],
                'backup_type' => (string)$row['backup_type'],
                'backup_type_label' => self::backupTypeLabel((string)$row['backup_type']),
                'file_size' => (int)($row['file_size'] ?? 0),
                'status' => (string)$row['status'],
                'created_at' => (string)$row['created_at'],
                'snapshot_at' => $row['snapshot_at'] === null ? null : (string)$row['snapshot_at'],
                'requested_by' => (string)($row['display_name'] ?? 'Scheduled task'),
                'requested_by_role' => (string)($row['requested_by_role'] ?? ''),
                'trigger_source' => $row['trigger_source'] === null ? null : (string)$row['trigger_source'],
                'artifact_exists' => $artifactPath !== '' && is_file($artifactPath),
                'artifact_state' => self::artifactState($row, $artifactPath),
                'format' => $row['envelope_version'] === StorePackageFormat::KEY_VERSION
                    ? 'Encrypted Store package'
                    : ($row['envelope_version'] === SqlBackupFormat::VERSION
                    ? 'SQL (unencrypted)'
                    : ($row['envelope_version'] === null ? 'Plain SQL (legacy)' : 'Encrypted (legacy)')),
                // Restricted recovery detail stays with the Super Administrator,
                // and a completed row never claims the file was retained on the
                // owner's device.
                'notes' => $isSuperAdministrator || !$isOperationalCreate
                    ? (string)($row['notes'] ?? '')
                    : self::administratorNote($row),
            ];
            if ($isSuperAdministrator) {
                $result['key_fingerprint'] = $row['key_fingerprint'] === null ? null : (string)$row['key_fingerprint'];
            }
            return $result;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function status(): array
    {
        return StoreWriteGate::status($this->pdo);
    }

    public function recordHistory(
        string $filename,
        string $type,
        int $size,
        string $status,
        ?int $userId,
        ?string $notes = null,
        ?string $snapshotAt = null,
        ?string $version = null,
        ?string $cipher = null,
        ?string $actorRole = null,
        ?string $keyFingerprint = null,
        ?string $artifactPath = null,
        ?string $triggerSource = null,
        ?string $verifiedAt = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO backup_history
                (filename, backup_type, file_size, status, performed_by, notes, snapshot_at, envelope_version, cipher, requested_by_role,
                 key_fingerprint, artifact_path, trigger_source, verified_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$filename, $type, $size, $status, $userId, $notes, $snapshotAt, $version, $cipher, $actorRole,
            $keyFingerprint, $artifactPath, $triggerSource, $verifiedAt]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Record a scheduled skip/failure without the 13-argument positional call. */
    public function recordScheduledHistory(string $filename, string $status, ?string $notes, ?string $when = null): int
    {
        return $this->recordHistory(
            $filename,
            'scheduled',
            0,
            $status,
            null,
            $notes,
            $when,
            StorePackageFormat::KEY_VERSION,
            null,
            'scheduled',
            null,
            null,
            'scheduled',
            $when
        );
    }

    /** Turn an already-recorded completed capture into its failed outcome. */
    public function markHistoryFailed(int $backupId, string $notes, ?string $triggerSource = null): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE backup_history
                SET status = 'failed', notes = ?, artifact_path = NULL,
                    trigger_source = COALESCE(?, trigger_source)
              WHERE backup_id = ?"
        );
        $stmt->execute([$notes, $triggerSource, $backupId]);
    }

    /** Bind a retained artifact (scheduled destination) to an existing history row. */
    public function updateHistoryArtifact(int $backupId, string $path, ?string $fingerprint = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE backup_history SET artifact_path = ?, key_fingerprint = COALESCE(?, key_fingerprint) WHERE backup_id = ?'
        );
        $stmt->execute([$path, $fingerprint, $backupId]);
    }

    public function logActivity(int $actorUserId, string $action, array $metadata = []): void
    {
        if (!function_exists('log_activity')) {
            return;
        }
        log_activity(
            $this->pdo,
            $actorUserId,
            $action,
            'Backup & Restore',
            null,
            null,
            null,
            null,
            AuditRecordCategory::classify('Backup & Restore', $action),
            $metadata
        );
    }

    public function authorizeActor(int $actorUserId, string $actorRole): array
    {
        $this->authorize($actorRole);
        $stmt = $this->pdo->prepare('SELECT u.*, r.role_name FROM users u JOIN roles r ON r.role_id=u.role_id WHERE u.user_id=?');
        $stmt->execute([$actorUserId]);
        $actor = $stmt->fetch(PDO::FETCH_ASSOC);
        $roles = $actor ? [(string)$actor['role_name']] : [];
        if ($actor && \App\Database\Schema::tableExists($this->pdo, 'user_roles')) {
            $stmt = $this->pdo->prepare('SELECT r.role_name FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id WHERE ur.user_id=?');
            $stmt->execute([$actorUserId]);
            $roles = array_merge($roles, $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        if (!$actor || $actor['status'] !== 'active' || !in_array($actorRole, $roles, true)) {
            throw new DomainException('An active account in the selected administrator Workspace is required.');
        }
        return $actor;
    }

    public function authorize(string $actorRole): void
    {
        $context = function_exists('current_authorization_context') ? current_authorization_context() : null;
        if (!$this->policy->allows($actorRole, RoleCapabilityPolicy::MANAGE_DATABASE_BACKUP, null, $context)) {
            throw new DomainException('Your role cannot create or download a Database Backup.');
        }
    }

    public static function downloadFilename(): string
    {
        return 'retailmind-backup-' . date('m-d-Y-His') . '-' . bin2hex(random_bytes(3)) . '.rmpkg';
    }

    /**
     * Bounded cleanup for interrupted requests. Safe to call at any time: it
     * only removes artifacts that are old enough that no live delivery could
     * still be streaming them.
     */
    public function cleanupStrandedArtifacts(int $olderThanSeconds = 3600): int
    {
        return $this->coordinator()->discardStrandedArtifacts($olderThanSeconds);
    }

    private static function administratorNote(array $row): string
    {
        if ((string)$row['status'] !== 'completed') {
            return 'The backup was not created. Ask your Super Administrator for the stored failure details.';
        }
        return 'Backup created on the server. This does not confirm the file was saved on your device.';
    }

    private static function backupTypeLabel(string $type): string
    {
        return match ($type) {
            'manual' => 'Manual',
            'scheduled' => 'Scheduled',
            'restore' => 'Restore',
            default => ucfirst($type),
        };
    }

    public static function artifactLabel(string $state): string
    {
        return match ($state) {
            'available' => 'Available on server',
            'no_server_copy' => 'No server copy',
            'removed' => 'Removed after replacement',
            'missing' => 'Missing',
            default => 'Not retained',
        };
    }

    public static function artifactClass(string $state): string
    {
        return match ($state) {
            'available' => 'tag-success',
            'missing' => 'tag-warning',
            default => 'tag-soft',
        };
    }

    private static function artifactState(array $row, string $path): string
    {
        if ($path === '') {
            return 'not_retained';
        }
        if (($row['removed_at'] ?? null) !== null) {
            return 'removed';
        }
        if (is_file($path)) {
            return 'available';
        }
        return $row['backup_type'] === 'manual' ? 'no_server_copy' : 'missing';
    }
}
