<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HflR2PreflightTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.s3' => [
            'driver' => 's3',
            'bucket' => 'hfl-r2-staging',
            'region' => 'auto',
            'endpoint' => 'https://aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => true,
            'key' => 'synthetic-test-key',
            'secret' => 'synthetic-test-secret',
            'visibility' => 'private',
        ]]);
        Http::fake();
        Storage::shouldReceive('disk')->never();
    }

    public function test_valid_configuration_performs_no_network_or_storage_action_by_default(): void
    {
        $this->app->instance('env', 'staging');

        $this->artisan('hfl:r2-preflight')
            ->expectsOutput('Configuration only: no network request made.')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_production_is_rejected_even_with_execute_flag(): void
    {
        $this->app->instance('env', 'production');

        $this->artisan('hfl:r2-preflight', ['--execute' => true])
            ->expectsOutput('R2 preflight is staging-only.')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_wrong_bucket_is_rejected_before_storage_resolution(): void
    {
        $this->app->instance('env', 'staging');
        config(['filesystems.disks.s3.bucket' => 'hfl-production-storage']);

        $this->artisan('hfl:r2-preflight', ['--execute' => true])->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_untrusted_endpoint_or_public_url_is_rejected(): void
    {
        $this->app->instance('env', 'staging');

        config(['filesystems.disks.s3.endpoint' => 'https://aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.r2.cloudflarestorage.com.example.invalid']);
        $this->artisan('hfl:r2-preflight', ['--execute' => true])->assertExitCode(1);

        config([
            'filesystems.disks.s3.endpoint' => 'https://aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.r2.cloudflarestorage.com',
            'filesystems.disks.s3.url' => 'https://example.invalid',
        ]);
        $this->artisan('hfl:r2-preflight', ['--execute' => true])->assertExitCode(1);
        Http::assertNothingSent();
    }
}
