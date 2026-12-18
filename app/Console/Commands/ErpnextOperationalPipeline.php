<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Local HFL ERPNext pipeline. Operational writes require an explicit --apply.
 * It uses the previously tested private incremental promoter (not the full importer).
 * Scheduler registration is disabled by default in config/hfl_erpnext_auto.php.
 */
final class ErpnextOperationalPipeline extends Command
{
    protected $signature = 'erpnext:sync-operational
        {--check : Validate local configuration without using the API or modifying databases}
        {--dry-run : Fetch incremental ERPNext docs into staging, then dry-run promotion (no operational writes)}
        {--apply : Fetch staging, ensure verified daily SQL backup, and promote operational changes}';

    protected $description = 'Guarded ERPNext -> staging -> HFL operational incremental pipeline';

    private const TYPES = ['Customer', 'Contact', 'Address', 'HFL Package', 'HFL Package History'];
    private const PIPELINE_LOCK = 'hfl_erpnext_operational_pipeline';
    private const PROGRESS = 'hfl_logistics_staging.erpnext_shipping_sync_progress';

    private const CONTAINER_REFERENCE_SYNC_ENABLED = true;

    public function handle(): int
    {
        $check = (bool) $this->option('check');
        $dry = (bool) $this->option('dry-run');
        $apply = (bool) $this->option('apply');
        if ((int) $check + (int) $dry + (int) $apply !== 1) {
            $this->error('Choose exactly one: --check, --dry-run, or --apply.');
            return self::FAILURE;
        }
            
        // --check remains a read-only configuration check. Both switches
        // must explicitly admit any staging fetch or operational promotion.
        if (!$check && (
            config('hfl_erpnext_auto.enabled', false) !== true
            || config('erpnext_sync.enabled', false) !== true
        )) {
            $this->error('ERPNext operational integration is disabled.');
            return self::FAILURE;
        }

        try {
            if (!\App\Services\LegacyErpnextDatabaseGuard::allowed()) {
                $this->error('Legacy ERPNext tools require an approved local database configuration.');
                return self::FAILURE;
            }

            $this->verifyEnvironment();
            if ($check) {
                $this->line('CHECK PASS: database guard, private promoter and mysqldump verified.');
                $this->line('SCHEDULE ENABLED: '.(config('hfl_erpnext_auto.enabled', false) ? 'YES' : 'NO'));
                $this->line('NO API CALLS; NO DATABASE CHANGES.');
                return self::SUCCESS;
            }

            $obtained = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::PIPELINE_LOCK]);
            if ((int) ($obtained->acquired ?? 0) !== 1) {
                $this->error('STOP: another ERPNext pipeline is running.');
                return self::FAILURE;
            }
            try {
                $this->line('PIPELINE: '.($apply ? 'APPLY' : 'STAGING + PROMOTION DRY RUN'));
                $this->syncAllTypes();
                $this->assertStagingComplete();
                if ($apply) {
                    $output = $this->runIncrementalPromoter(false);
                    $pending = $this->preflightPendingCount($output);
                    $this->line('PREFLIGHT PENDING DOCS: '.$pending);

                    if ($pending === 0 && (
                    !self::CONTAINER_REFERENCE_SYNC_ENABLED ||
                    $this->containerReferencePendingCount() === 0
                )) {
                        $this->info('PIPELINE SUCCESS: NO CHANGES TO PROMOTE.');
                        return self::SUCCESS;
                    }

                    $backup = $this->ensureVerifiedRecentBackup();
                    $this->line('VERIFIED SQL BACKUP: '.$backup);
                }
                if (!$apply || ($pending ?? 0) > 0) {
                    $this->runIncrementalPromoter($apply);
                }

                if ($apply && self::CONTAINER_REFERENCE_SYNC_ENABLED) {
                    $this->runContainerReferenceSync();
                }
                $this->info($apply ? 'PIPELINE SUCCESS: STAGING AND OPERATIONAL PROMOTION COMPLETE.'
                    : 'PIPELINE DRY RUN COMPLETE: NO OPERATIONAL WRITES.');
                return self::SUCCESS;
            } finally {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::PIPELINE_LOCK]);
            }
        } catch (Throwable $e) {
            // Do not log ERPNext response bodies or .env contents.
            $this->error('PIPELINE STOPPED: '.get_class($e).'. Review private configuration and diagnostics.');
            Log::error('HFL ERPNext pipeline stopped', ['exception_class' => get_class($e)]);
            return self::FAILURE;
        }
    }

    private function verifyEnvironment(): void
    {
        $db = (string) DB::connection()->getDatabaseName();
        $mysql = config('database.connections.mysql', []);
        if ($db !== 'hfl_logistics_clean' || ($mysql['driver'] ?? '') !== 'mysql') {
            throw new RuntimeException('Only hfl_logistics_clean MySQL is permitted.');
        }
        if (!in_array((string) ($mysql['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('Remote MySQL is not permitted.');
        }
        if (!class_exists(\App\Console\Commands\ErpnextShippingSync::class)) {
            throw new RuntimeException('Missing staging sync Artisan command.');
        }
        $promoter = $this->promoterPath();
        if (!is_file($promoter) || !is_readable($promoter)) {
            throw new RuntimeException('Private incremental promotion v1 file not found.');
        }
        $bin = (string) config('hfl_erpnext_auto.mysqldump_path', '/opt/homebrew/bin/mysqldump');
        if (!is_file($bin) || !is_executable($bin)) {
            throw new RuntimeException('mysqldump executable not found at configured path.');
        }
        if (!function_exists('proc_open') || !function_exists('hash_file')) {
            throw new RuntimeException('PHP proc_open/hash_file is required for verified SQL backups.');
        }
        $private = $this->privateDir();
        if (!is_dir($private) || !is_writable($private)) {
            throw new RuntimeException('Private migration directory missing or not writable.');
        }
    }

    private function privateDir(): string
    {
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            throw new RuntimeException('HOME environment variable not available.');
        }
        return rtrim($home, '/').'/Documents/HFL_Migration_Private';
    }

    private function promoterPath(): string
    {
        return $this->privateDir().'/hfl_incremental_promotion_v1.php';
    }

    private function syncAllTypes(): void
    {
        $max = (int) config('hfl_erpnext_auto.max_per_type', 150);
        if ($max < 1 || $max > 200) {
            throw new RuntimeException('max_per_type must be between 1 and 200.');
        }
        foreach (self::TYPES as $type) {
            $exit = Artisan::call('erpnext:sync-shipping', ['--types' => $type, '--max' => $max]);
            $output = Artisan::output();
            // Return only the safe progress summary from the sync command.
            foreach (explode("\n", $output) as $line) {
                if (str_contains($line, 'document GETs=') || str_contains($line, 'INCOMPLETE:') ||
                    str_contains($line, 'sync did not complete') || str_contains($line, 'BLOCKED:')) {
                    $this->line($line);
                }
            }
            if ($exit !== 0 || !str_contains($output, 'SYNC RUN COMPLETE')) {
                throw new RuntimeException('Staging API sync failed for '.$type.'; nothing promoted.');
            }
        }
    }

    private function assertStagingComplete(): void
    {
        foreach (self::TYPES as $type) {
            $checkpoint = DB::table(self::PROGRESS)->where('doctype', $type)->first();
            if (!$checkpoint || $checkpoint->window_until !== null ||
                trim((string) ($checkpoint->last_name ?? '')) !== '') {
                throw new RuntimeException('Staging still catching up: '.$type.'; promote deferred to next run.');
            }
        }
        $this->line('ALL STAGING CHECKPOINTS COMPLETE.');
    }

    private function runIncrementalPromoter(bool $apply): string
    {
        $prior = getenv('HFL_INCREMENTAL_APPLY');
        putenv('HFL_INCREMENTAL_APPLY='.($apply ? 'YES' : 'NO'));
        ob_start();
        try {
            // require is intentionally scoped to this function. It is the tested
            // idempotent promoter and is never rewritten by this installer.
            require $this->promoterPath();
            $output = (string) ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            if ($prior === false) putenv('HFL_INCREMENTAL_APPLY');
            else putenv('HFL_INCREMENTAL_APPLY='.$prior);
        }
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with($line, 'MODE:') ||
                str_starts_with($line, 'CHANGED SOURCE DOCS:') ||
                str_starts_with($line, 'CHANGED/UNMATCHED HISTORY DOCS:') ||
                str_starts_with($line, 'APPLIED:') ||
                str_starts_with($line, 'VERIFIED COUNTS:') ||
                str_starts_with($line, 'SUCCESS:') ||
                str_starts_with($line, 'DRY RUN COMPLETE.')) {
                $this->line($line);
            }
        }
        $expected = $apply ? 'SUCCESS: Incremental operational promotion committed.'
            : 'DRY RUN COMPLETE. DATABASE UNCHANGED.';
        if (!str_contains($output, $expected)) {
            throw new RuntimeException('Incremental promoter did not confirm success.');
        }
        return $output;
    }

    private function preflightPendingCount(string $output): int
    {
        if (!preg_match(
            '/^CHANGED SOURCE DOCS: (\{[^\r\n]+\})\r?$/m',
            $output,
            $sourceMatch
        )) {
            throw new RuntimeException('Preflight source counts missing.');
        }

        $sources = json_decode($sourceMatch[1], true);

        if (!is_array($sources) || count($sources) !== 4) {
            throw new RuntimeException('Invalid preflight source counts.');
        }

        $total = 0;
        foreach (['Customer', 'Contact', 'Address', 'HFL Package'] as $type) {
            if (!isset($sources[$type]) ||
                !is_int($sources[$type]) ||
                $sources[$type] < 0) {
                throw new RuntimeException('Invalid preflight count: '.$type);
            }

            $total += $sources[$type];
        }

        if (!preg_match(
            '/^CHANGED\/UNMATCHED HISTORY DOCS: ([0-9]+)\r?$/m',
            $output,
            $historyMatch
        )) {
            throw new RuntimeException('Preflight history count missing.');
        }

        $history = filter_var(
            $historyMatch[1],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );

        if ($history === false) {
            throw new RuntimeException('Invalid preflight history count.');
        }

        return $total + $history;
    }

    private function containerReferenceStagingSchema(): string
    {
        $parts = explode('.', self::PROGRESS);

        if (count($parts) !== 2) {
            throw new RuntimeException('Invalid staging identifier');
        }

        foreach ($parts as $part) {
            if (!preg_match(
                '/\A[A-Za-z_][A-Za-z0-9_]*\z/D',
                $part
            )) {
                throw new RuntimeException('Unsafe staging identifier');
            }
        }

        return $parts[0];
    }

    private function containerReferencePendingCount(): int
    {
        $plan = \App\Services\ErpnextContainerReferenceSync::plan(
            $this->containerReferenceStagingSchema()
        );

        if (
            !isset($plan['new_link_candidates']) ||
            !is_int($plan['new_link_candidates']) ||
            $plan['new_link_candidates'] < 0
        ) {
            throw new RuntimeException('Invalid container plan');
        }

        return $plan['new_link_candidates'];
    }

    private function runContainerReferenceSync(): void
    {
        if ($this->containerReferencePendingCount() === 0) {
            return;
        }

        $result = \App\Services\ErpnextContainerReferenceSync::apply(
            $this->containerReferenceStagingSchema()
        );

        $this->info(
            'Container references created: ' .
            (int) $result['created_containers'] .
            '; package links created: ' .
            (int) $result['created_links']
        );
    }

    private function ensureVerifiedRecentBackup(): string
    {
        $dir = $this->privateDir().'/DB_Backups';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create private backup directory.');
        }
        chmod($dir, 0700);
        $file = $this->createBackup($dir);
        if (!$this->verifyBackupHash($file)) {
            throw new RuntimeException('New SQL backup hash check failed.');
        }
        return $file;
    }

    private function verifyBackupHash(string $file): bool
    {
        $sidecar = $file.'.sha256';
        if (!is_file($sidecar)) return false;
        $expected = trim((string) file_get_contents($sidecar));
        if (!preg_match('/^[a-f0-9]{64}$/D', $expected)) return false;
        $actual = hash_file('sha256', $file);
        return is_string($actual) && hash_equals($expected, $actual);
    }

    private function createBackup(string $dir): string
    {
        // Fail closed when backup storage approaches the 10 GiB limit.
        $backupFiles = glob($dir.'/hfl_logistics_clean_autosync_*.sql');

        if ($backupFiles === false) {
            throw new RuntimeException(
                'Cannot inspect SQL backup storage.'
            );
        }

        $backupTotal = 0;
        $estimatedNext = 512 * 1024 * 1024;

        foreach ($backupFiles as $backupFile) {
            if (!is_file($backupFile)) {
                throw new RuntimeException(
                    'Unexpected SQL backup path.'
                );
            }

            $size = filesize($backupFile);

            if ($size === false) {
                throw new RuntimeException(
                    'Cannot determine SQL backup size.'
                );
            }

            $backupTotal += $size;
            $estimatedNext = max($estimatedNext, 2 * $size);
        }

        $backupCap = 10 * 1024 * 1024 * 1024;

        if ($backupTotal + $estimatedNext > $backupCap) {
            throw new RuntimeException(
                'SQL backup storage limit reached (10 GiB); review backups manually.'
            );
        }

        // Fail closed before mysqldump if disk headroom is insufficient.
        $free = disk_free_space($dir);
        $reserve = 20 * 1024 * 1024 * 1024;
        $working = 512 * 1024 * 1024;

        foreach (glob($dir.'/hfl_logistics_clean_autosync_*.sql') ?: [] as $existing) {
            if (is_file($existing)) {
                $bytes = filesize($existing);
                if ($bytes !== false) {
                    $working = max($working, 2 * $bytes);
                }
            }
        }

        if ($free === false || $free < $reserve + $working) {
            throw new RuntimeException(
                'Insufficient disk space for SQL backup; 20 GiB reserve required.'
            );
        }

        $cfg = config('database.connections.mysql', []);
        $user = (string) ($cfg['username'] ?? '');
        $password = (string) ($cfg['password'] ?? '');
        $host = (string) ($cfg['host'] ?? '');
        $port = (int) ($cfg['port'] ?? 3306);
        $socket = (string) ($cfg['unix_socket'] ?? '');
        foreach ([$user, $password, $host, $socket] as $part) {
            if (str_contains($part, "\n") || str_contains($part, "\r")) {
                throw new RuntimeException('Invalid database credential formatting.');
            }
        }
        if ($user === '' || $port < 1 || $port > 65535) {
            throw new RuntimeException('MySQL user/port not configured.');
        }
        $quote = static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"';
        $creds = "[client]\nuser=".$quote($user)."\npassword=".$quote($password)."\n";
        if ($socket !== '') $creds .= 'socket='.$quote($socket)."\n";
        else $creds .= 'host='.$quote($host)."\nport=".$port."\n";

        $optsFile = tempnam($dir, '.hfl_mysql_options_');
        if ($optsFile === false) throw new RuntimeException('Cannot create temporary credentials file.');
        chmod($optsFile, 0600);
        $stamp = date('Ymd_His');
        $file = $dir.'/hfl_logistics_clean_autosync_'.$stamp.'.sql';
        $tmpFile = $file.'.partial';
        $stderrFile = $dir.'/.hfl_dump_stderr_'.$stamp.'.txt';
        $done = false;
        try {
            if (file_put_contents($optsFile, $creds, LOCK_EX) !== strlen($creds)) {
                throw new RuntimeException('Could not write temporary mysql option file.');
            }
            $cmd = [
                (string) config('hfl_erpnext_auto.mysqldump_path', '/opt/homebrew/bin/mysqldump'),
                '--defaults-extra-file='.$optsFile,
                '--single-transaction', '--quick', '--skip-lock-tables', '--no-tablespaces',
                '--default-character-set=utf8mb4', 'hfl_logistics_clean',
            ];
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $tmpFile, 'w'],
                2 => ['file', $stderrFile, 'w'],
            ];
            $process = proc_open($cmd, $descriptors, $pipes, $dir);
            if (!is_resource($process)) {
                throw new RuntimeException('Failed to start mysqldump.');
            }
            fclose($pipes[0]);
            $code = proc_close($process);
            if ($code !== 0 || !is_file($tmpFile) || filesize($tmpFile) <= 1024) {
                throw new RuntimeException('mysqldump failed or produced an empty backup; see private dump error log.');
            }
            chmod($tmpFile, 0600);
            if (!rename($tmpFile, $file)) {
                throw new RuntimeException('Could not finalize SQL backup.');
            }
            $sha = hash_file('sha256', $file);
            if (!is_string($sha) || file_put_contents($file.'.sha256', $sha."\n", LOCK_EX) === false) {
                throw new RuntimeException('Could not write backup checksum.');
            }
            chmod($file.'.sha256', 0600);
            $done = true;
            return $file;
        } finally {
            @unlink($optsFile);
            if (!$done) @unlink($tmpFile);
            else @unlink($stderrFile);
        }
    }
}
