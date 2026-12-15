<?php
declare(strict_types=1);

require_once __DIR__.'/../lib/storage.php';
require_once __DIR__.'/../lib/warehouse-retirement.php';

/** Execute the reviewed retirement on the trusted production host only. */
final class GpWarehouseRetirementCommand
{
    private PDO $pdo;
    private GpWarehouseRetirement $retirement;

    /** Inject storage and the validated retirement service. */
    public function __construct(PDO $pdo, GpWarehouseRetirement $retirement)
    {
        $this->pdo = $pdo;
        $this->retirement = $retirement;
    }

    /** Inspect counts, or commit the exact inspected revision with a private backup. */
    public function execute(?int $expectedRevision, ?string $backupDir): array
    {
        $write = $expectedRevision !== null;
        try {
            if ($write) $this->pdo->beginTransaction();
            $row = $this->pdo->query('SELECT state_json, revision FROM ghadir_state WHERE id=1'.
                ($write ? ' FOR UPDATE' : ''))->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new RuntimeException('state_missing');
            $revision = (int)$row['revision'];
            $state = json_decode((string)$row['state_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($state)) throw new RuntimeException('invalid_state');
            $plan = $this->retirement->plan($state);
            ghadir_assert_retired_warehouses($plan['state']);
            if (!$write) return ['mode' => 'inspect', 'revision' => $revision] + $plan['counts'];
            if ($revision !== $expectedRevision) throw new RuntimeException('revision_changed');
            if ($plan['state'] === $state) {
                $this->pdo->commit();
                return ['mode' => 'already_retired', 'revision' => $revision] + $plan['counts'];
            }
            $this->backup((string)$row['state_json'], $backupDir);
            $encoded = json_encode($plan['state'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $checksum = hash('sha256', $encoded);
            $next = $revision + 1;
            $update = $this->pdo->prepare('UPDATE ghadir_state SET state_json=?, revision=?, checksum=?, updated_at=NOW() WHERE id=1 AND revision=?');
            $update->execute([$encoded, $next, $checksum, $revision]);
            if ($update->rowCount() !== 1) throw new RuntimeException('revision_changed');
            $audit = $this->pdo->prepare('INSERT INTO ghadir_state_audit (revision,checksum,bytes) VALUES (?,?,?)');
            $audit->execute([$next, $checksum, strlen($encoded)]);
            $this->pdo->commit();
            return ['mode' => 'applied', 'revision' => $next, 'backup_created' => true] + $plan['counts'];
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    private function backup(string $raw, ?string $directory): void
    {
        $dir = $directory !== null ? realpath($directory) : false;
        $root = realpath(__DIR__.'/..');
        $permissions = $dir !== false ? fileperms($dir) : false;
        // Never write sensitive snapshots into the served application directory.
        if ($dir === false || $root === false || $permissions === false ||
            !is_dir($dir) || ($permissions & 0077) !== 0 ||
            $dir === $root || strpos($dir, $root.DIRECTORY_SEPARATOR) === 0) {
            throw new RuntimeException('private_backup_directory_required');
        }
        $path = $dir.'/warehouse-retirement-'.bin2hex(random_bytes(16)).'.json';
        $oldMask = umask(0077);
        try {
            $handle = fopen($path, 'xb');
            if ($handle === false) throw new RuntimeException('backup_failed');
            try {
                if (fwrite($handle, $raw) !== strlen($raw) || !fflush($handle)) {
                    throw new RuntimeException('backup_failed');
                }
            } finally {
                fclose($handle);
            }
            if (!chmod($path, 0600) || hash_file('sha256', $path) !== hash('sha256', $raw)) {
                throw new RuntimeException('backup_failed');
            }
        } finally {
            umask($oldMask);
        }
    }
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
try {
    $mode = $argv[1] ?? '';
    $revision = null;
    if ($mode === '--apply' && $argc === 3 && ctype_digit($argv[2]) && (int)$argv[2] > 0) {
        $revision = (int)$argv[2];
    } elseif ($mode !== '--inspect' || $argc !== 2) {
        throw new RuntimeException('usage_inspect_or_apply_revision');
    }
    $cfg = require __DIR__.'/../config.php';
    $policy = json_decode((string)file_get_contents(__DIR__.'/../config/warehouse-retirement.yaml'), true, 512, JSON_THROW_ON_ERROR);
    $command = new GpWarehouseRetirementCommand(ghadir_mysql_pdo(), new GpWarehouseRetirement($policy));
    $backup = getenv('GP_WAREHOUSE_BACKUP_DIR');
    echo json_encode($command->execute($revision, $backup === false ? null : $backup), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    // Aggregate errors only: exception messages can contain private database details.
    fwrite(STDERR, "Warehouse retirement stopped; no partial transaction committed.".PHP_EOL);
    exit(1);
}
