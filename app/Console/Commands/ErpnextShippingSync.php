<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;
use RuntimeException;

class ErpnextShippingSync extends Command
{
    protected $signature = 'erpnext:sync-shipping
        {--init : Only initialize dedicated staging tables}
        {--status : Only display staging synchronization status}
        {--max=150 : Maximum document GETs in this run}
        {--types= : Optional comma-separated names from the configured allowlist}';

    protected $description = 'Incremental ERPNext Customer/Shipping API mirror into staging ONLY';

    private const STAGE = 'hfl_logistics_staging';
    private const DOCS = 'hfl_logistics_staging.erpnext_live_shipping_docs';
    private const PROGRESS = 'hfl_logistics_staging.erpnext_shipping_sync_progress';
    private const TYPES = [
        'Customer', 'Contact', 'Address', 'HFL Package',
        'HFL Package History', 'File',
    ];

    public function handle(): int
    {
        // HFL_STEP606_ERP_SHIPPING_GUARD
        if (
            config('hfl_erpnext_auto.enabled', false) !== true
            || config('erpnext_sync.enabled', false) !== true
        ) {
            return 0;
        }

        if (!\App\Services\LegacyErpnextDatabaseGuard::allowed()) {
            $this->error('Legacy ERPNext tools require an approved local database configuration.');
            return self::FAILURE;
        }

        if (!in_array(DB::connection()->getDatabaseName(), ['hfl_logistics', 'hfl_logistics_clean'], true)) {
            $this->error('BLOCKED: DB_DATABASE must be hfl_logistics.');
            return self::FAILURE;
        }
        $host = (string)config('database.connections.mysql.host');
        if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            $this->error('BLOCKED: this installer is local-Mac staging only.');
            return self::FAILURE;
        }
        if (!DB::table('information_schema.schemata')
            ->where('schema_name', self::STAGE)->exists()) {
            $this->error('BLOCKED: expected staging database does not exist.');
            return self::FAILURE;
        }
        if ($this->option('init')) {
            $this->initTables();
            $this->info('STAGING TABLES READY; active business tables UNCHANGED.');
            return self::SUCCESS;
        }
        if (!$this->tablesExist()) {
            $this->error('Run php artisan erpnext:sync-shipping --init first.');
            return self::FAILURE;
        }
        if ($this->option('status')) {
            foreach (DB::table(self::PROGRESS)->orderBy('doctype')->get() as $row) {
                $count = DB::table(self::DOCS)->where('doctype', $row->doctype)->count();
                $this->line(sprintf('%s: stored=%d, completed_until=%s, in_progress=%s, last_name=%s',
                    $row->doctype, $count, $row->completed_until,
                    $row->window_until ?: 'no', $row->last_name ?: ''));
            }
            $this->info('STAGING STATUS ONLY; active HFL business tables UNCHANGED.');
            return self::SUCCESS;
        }

        $key = trim((string)config('erpnext_sync.api_key'));
        $secret = trim((string)config('erpnext_sync.api_secret'));
        if ($key === '' || $secret === '') {
            $this->error('Set ERPNEXT_API_KEY and ERPNEXT_API_SECRET in backend/.env (never send secrets in chat).');
            return self::FAILURE;
        }
        $url = rtrim((string)config('erpnext_sync.base_url'), '/');
        if (!preg_match('~^https://[a-zA-Z0-9.-]+(?::443)?$~', $url)) {
            $this->error('BLOCKED: ERPNEXT_BASE_URL must be an HTTPS hostname, with no path.');
            return self::FAILURE;
        }
        $tz = (string)config('erpnext_sync.site_timezone', 'Asia/Phnom_Penh');
        try { new \DateTimeZone($tz); }
        catch (Throwable $e) { $this->error('Invalid ERPNEXT_SITE_TIMEZONE'); return self::FAILURE; }

        $maxRaw = (string)$this->option('max');
        if (!ctype_digit($maxRaw) || (int)$maxRaw < 1 || (int)$maxRaw > 2000) {
            $this->error('--max must be 1..2000.');
            return self::FAILURE;
        }
        $budget = (int)$maxRaw;
        $types = self::TYPES;
        if (($names = trim((string)$this->option('types'))) !== '') {
            $types = array_map('trim', explode(',', $names));
            if ($types === [] || count($types) !== count(array_unique($types))) {
                $this->error('Duplicate or empty --types.'); return self::FAILURE;
            }
            foreach ($types as $type) {
                if (!in_array($type, self::TYPES, true)) {
                    $this->error('Unrecognized doctype: ' . $type); return self::FAILURE;
                }
            }
        }

        $lock = DB::selectOne("SELECT GET_LOCK('hfl_erpnext_shipping_staging_sync', 0) AS acquired");
        if ((int)($lock->acquired ?? 0) !== 1) {
            $this->error('Already running. No concurrent sync started.');
            return self::FAILURE;
        }
        $this->line('ERPNext HTTPS API -> staging ONLY; read-only to ERPNext; no active DB writes.');
        $failures = 0;
        try {
            foreach ($types as $type) {
                if ($budget <= 0) { break; }
                try {
                    $used = $this->syncType($type, $url, $key, $secret, $tz, $budget);
                    $budget -= $used;
                    $this->info("{$type}: document GETs={$used}; remaining run budget={$budget}");
                } catch (Throwable $e) {
                    ++$failures;
                    // Never echo raw response or credential-bearing request details.
                    $this->error($type . ': sync did not complete; check ERPNext permission/HTTP and rerun. ('
                        . get_class($e) . ')');
                }
            }
        } finally {
            DB::selectOne("SELECT RELEASE_LOCK('hfl_erpnext_shipping_staging_sync') AS released");
        }
        if ($failures) {
            $this->error("INCOMPLETE: {$failures} source type(s) failed; checkpoints were not advanced on failures.");
            return self::FAILURE;
        }
        $this->info('SYNC RUN COMPLETE. STAGING ONLY; live operational HFL tables NOT MODIFIED.');
        return self::SUCCESS;
    }

    private function tablesExist(): bool
    {
        return DB::table('information_schema.tables')
            ->where('table_schema', self::STAGE)
            ->where('table_name', 'erpnext_live_shipping_docs')->exists()
            && DB::table('information_schema.tables')
            ->where('table_schema', self::STAGE)
            ->where('table_name', 'erpnext_shipping_sync_progress')->exists();
    }

    private function initTables(): void
    {
        DB::statement("CREATE TABLE IF NOT EXISTS `hfl_logistics_staging`.`erpnext_live_shipping_docs` (
            `doctype` VARCHAR(120) NOT NULL,
            `erpnext_name` VARCHAR(255) NOT NULL,
            `source_modified` VARCHAR(40) NOT NULL,
            `payload_json` LONGTEXT NOT NULL,
            `payload_sha256` CHAR(64) NOT NULL,
            `synced_at` DATETIME NOT NULL,
            PRIMARY KEY (`doctype`, `erpnext_name`),
            KEY `idx_doctype_modified` (`doctype`, `source_modified`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::statement("CREATE TABLE IF NOT EXISTS `hfl_logistics_staging`.`erpnext_shipping_sync_progress` (
            `doctype` VARCHAR(120) NOT NULL PRIMARY KEY,
            `completed_until` VARCHAR(40) NOT NULL,
            `window_from` VARCHAR(40) NULL,
            `window_until` VARCHAR(40) NULL,
            `last_name` VARCHAR(255) NOT NULL DEFAULT '',
            `updated_at` DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function getJson(string $url, string $key, string $secret, array $params = []): array
    {
        $response = Http::withHeaders([
                'Authorization' => 'token ' . $key . ':' . $secret,
                'Accept' => 'application/json',
            ])->timeout(35)->connectTimeout(10)->retry(2, 800)
            ->get($url, $params);
        if (!$response->successful()) {
            throw new RuntimeException('ERPNext API HTTP ' . $response->status());
        }
        $payload = $response->json();
        if (!is_array($payload) || !isset($payload['data'])) {
            throw new RuntimeException('ERPNext response missing data');
        }
        return $payload;
    }

    private function syncType(string $type, string $url, string $key, string $secret, string $tz, int $budget): int
    {
        $now = now($tz)->format('Y-m-d H:i:s');
        $initialSince = (string)config('erpnext_sync.initial_since', '2000-01-01 00:00:00');
        if (!preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $initialSince)) {
            throw new RuntimeException('Invalid initial_since timestamp');
        }
        DB::table(self::PROGRESS)->insertOrIgnore([
            'doctype' => $type,
            'completed_until' => $initialSince,
            'window_from' => null, 'window_until' => null, 'last_name' => '',
            'updated_at' => $now,
        ]);
        $used = 0;
        while ($budget > 0) {
            $state = DB::table(self::PROGRESS)->where('doctype', $type)->first();
            if (!$state) { throw new RuntimeException('Missing checkpoint'); }
            if (!$state->window_until) {
                $upper = now($tz)->subMinutes(2)->format('Y-m-d H:i:s');
                // Re-scan a small overlap to handle late API writes and clock precision.
                $lower = (new \DateTimeImmutable($state->completed_until, new \DateTimeZone($tz)))
                    ->sub(new \DateInterval('PT15M'))->format('Y-m-d H:i:s');
                if ($upper <= $state->completed_until) { break; }
                DB::table(self::PROGRESS)->where('doctype', $type)->update([
                    'window_from' => $lower,
                    'window_until' => $upper,
                    'last_name' => '',
                    'updated_at' => $now,
                ]);
                $state = DB::table(self::PROGRESS)->where('doctype', $type)->first();
            }
            $filters = [
                [$type, 'modified', '>=', $state->window_from],
                [$type, 'modified', '<=', $state->window_until],
            ];
            if ($state->last_name !== '') {
                $filters[] = [$type, 'name', '>', $state->last_name];
            }
            $list = $this->getJson($url . '/api/resource/' . rawurlencode($type),
                $key, $secret, [
                    'fields' => json_encode(['name', 'modified'], JSON_THROW_ON_ERROR),
                    'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                    'order_by' => 'name asc',
                    'limit_page_length' => min(100, $budget),
                    'limit_start' => 0,
                ])['data'];
            if (!is_array($list) || !array_is_list($list)) {
                throw new RuntimeException('ERPNext listing not a list');
            }
            if ($list === []) {
                DB::table(self::PROGRESS)->where('doctype', $type)->update([
                    'completed_until' => $state->window_until,
                    'window_from' => null, 'window_until' => null,
                    'last_name' => '', 'updated_at' => now($tz)->format('Y-m-d H:i:s'),
                ]);
                break;
            }
            $rows = [];
            $lastName = $state->last_name;
            foreach ($list as $item) {
                $name = (string)($item['name'] ?? '');
                if ($name === '' || $name === $lastName) {
                    throw new RuntimeException('Invalid or out-of-order ERPNext name');
                }
                $full = $this->getJson($url . '/api/resource/' . rawurlencode($type)
                    . '/' . rawurlencode($name), $key, $secret)['data'];
                if (!is_array($full) || ($full['name'] ?? null) !== $name) {
                    throw new RuntimeException('Mismatch in full document name');
                }
                $modified = (string)($full['modified'] ?? '');
                if ($modified === '') {
                    throw new RuntimeException('Full document missing modified timestamp');
                }
                if ($modified <= $state->window_until) {
                    $json = json_encode($full, JSON_UNESCAPED_UNICODE |
                        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $rows[] = [
                        'doctype' => $type,
                        'erpnext_name' => $name,
                        'source_modified' => $modified,
                        'payload_json' => $json,
                        'payload_sha256' => hash('sha256', $json),
                        'synced_at' => now($tz)->format('Y-m-d H:i:s'),
                    ];
                }
                $lastName = $name;
            }
            DB::transaction(function () use ($type, $rows, $lastName, $tz): void {
                foreach ($rows as $row) {
                    // Do not replace a newer document with a stale API fetch.
                    $existing = DB::table(self::DOCS)
                        ->where('doctype', $type)
                        ->where('erpnext_name', $row['erpnext_name'])
                        ->lockForUpdate()->first(['source_modified']);
                    if (!$existing || (string)$existing->source_modified <= $row['source_modified']) {
                        DB::table(self::DOCS)->updateOrInsert([
                            'doctype' => $type, 'erpnext_name' => $row['erpnext_name'],
                        ], $row);
                    }
                }
                DB::table(self::PROGRESS)->where('doctype', $type)->update([
                    'last_name' => $lastName,
                    'updated_at' => now($tz)->format('Y-m-d H:i:s'),
                ]);
            });
            $used += count($list);
            $budget -= count($list);
        }
        return $used;
    }
}
