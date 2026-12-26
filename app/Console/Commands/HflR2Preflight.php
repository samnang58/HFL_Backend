<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Staging only. Use a separate private bucket named hfl-r2-staging.
 * Configure the existing s3 disk: AWS_DEFAULT_REGION=auto,
 * AWS_USE_PATH_STYLE_ENDPOINT=true, AWS_BUCKET=hfl-r2-staging,
 * AWS_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com.
 * Keep AWS_URL unset and put scoped credentials in server secrets, never Git.
 * Do not repoint a disk containing existing application objects.
 */
final class HflR2Preflight extends Command
{
    protected $signature = 'hfl:r2-preflight {--execute : Perform one synthetic staging object probe}';

    protected $description = 'Validate private Cloudflare R2 staging configuration and optionally probe storage';

    public function handle(): int
    {
        if (! app()->environment('staging')) {
            $this->error('R2 preflight is staging-only.');

            return self::FAILURE;
        }

        $config = config('filesystems.disks.s3', []);
        if (! is_array($config)
            || ($config['driver'] ?? null) !== 's3'
            || ($config['bucket'] ?? null) !== 'hfl-r2-staging'
            || ($config['region'] ?? null) !== 'auto'
            || ($config['use_path_style_endpoint'] ?? false) !== true
            || ! preg_match('~^https://[a-f0-9]{32}\.r2\.cloudflarestorage\.com/?$~D', (string) ($config['endpoint'] ?? ''))
            || empty($config['key']) || empty($config['secret'])
            || ! empty($config['url']) || ! empty($config['temporary_url'])
            || ($config['visibility'] ?? 'private') !== 'private') {
            $this->error('Invalid R2 staging configuration. Check the private bucket, endpoint, region, and scoped credentials.');

            return self::FAILURE;
        }

        $this->info('R2 staging configuration valid.');
        if (! $this->option('execute')) {
            $this->info('Configuration only: no network request made.');

            return self::SUCCESS;
        }

        $key = 'hfl/preflight/'.Str::uuid().'.txt';
        $payload = 'Synthetic HFL R2 preflight '.Str::uuid();
        $disk = null;
        $passed = false;

        try {
            $disk = Storage::disk('s3');
            if (! $disk->put($key, $payload, ['ContentType' => 'text/plain', 'CacheControl' => 'private, no-store'])
                || $disk->get($key) !== $payload) {
                throw new \RuntimeException('Object round trip failed.');
            }

            $url = $disk->temporaryUrl($key, now()->addSeconds(120));
            if (parse_url($url, PHP_URL_SCHEME) !== 'https'
                || parse_url($url, PHP_URL_HOST) !== parse_url($config['endpoint'], PHP_URL_HOST)
                || parse_url($url, PHP_URL_USER) !== null
                || parse_url($url, PHP_URL_PORT) !== null) {
                throw new \RuntimeException('Unexpected signed URL origin.');
            }

            $response = Http::connectTimeout(5)->timeout(15)
                ->withOptions(['allow_redirects' => false])->get($url);
            if (! $response->successful() || $response->body() !== $payload) {
                throw new \RuntimeException('Signed download failed.');
            }
            $passed = true;
        } catch (\Throwable) {
            $this->error('R2 probe failed. Check staging configuration and object permissions.');
        } finally {
            if ($disk !== null) {
                try {
                    if (! $disk->delete($key) || $disk->exists($key)) {
                        throw new \RuntimeException('Cleanup failed.');
                    }
                } catch (\Throwable) {
                    $passed = false;
                    $this->error('Synthetic object cleanup could not be verified.');
                }
            }
        }

        if (! $passed) {
            return self::FAILURE;
        }

        $this->info('Synthetic write, read, signed download and cleanup passed.');
        $this->info('Public bucket access must also be disabled in the Cloudflare dashboard.');

        return self::SUCCESS;
    }
}
