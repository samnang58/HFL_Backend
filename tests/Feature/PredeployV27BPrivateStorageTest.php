<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV27BPrivateStorageTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private string $bytes = "%PDF-1.4\n% Synthetic storage fixture\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        $invoice = DB::table('invoices')->insertGetId([
            'invoice_no' => 'STORAGE-V27B-PROBE', 'is_test' => false,
        ]);
        $this->url = "/api/v1/invoices/{$invoice}/documents";
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic storage staff',
            'email' => 'storage-v27b@example.invalid',
            'password' => bcrypt('synthetic-only'),
            'role' => 'Super Admin', 'is_active' => true,
        ]));
        config(['hfl_documents.enabled' => true, 'hfl_documents.disk' => 'hfl_private']);
    }

    private function upload()
    {
        return $this->postJson($this->url, [
            'document' => UploadedFile::fake()->createWithContent('invoice.pdf', $this->bytes),
        ]);
    }

    private function storedUrl(): string
    {
        Storage::fake('hfl_private');
        $id = $this->upload()->assertSuccessful()->json('data.id');
        return $this->url.'/'.$id;
    }

    public function test_unsafe_local_configuration_is_rejected_before_storage_resolution(): void
    {
        $original = config('filesystems.disks.hfl_private');
        Storage::shouldReceive('disk')->never();
        foreach ([
            'driver' => 's3', 'root' => public_path('storage'),
            'visibility' => 'public', 'directory_visibility' => 'public',
            'serve' => true, 'throw' => false,
        ] as $key => $value) {
            config(['filesystems.disks.hfl_private' => array_replace($original, [$key => $value])]);
            $this->upload()->assertStatus(503);
        }
        $this->assertDatabaseCount('invoice_documents', 0);
    }

    public function test_unsafe_spaces_configuration_is_rejected_without_network(): void
    {
        $original = array_replace(config('filesystems.disks.hfl_spaces_private'), [
            'region' => 'sgp1', 'endpoint' => 'https://sgp1.digitaloceanspaces.com',
            'bucket' => 'synthetic-fixture', 'key' => 'synthetic-key', 'secret' => 'synthetic-secret',
        ]);
        config(['hfl_documents.disk' => 'hfl_spaces_private']);
        Storage::shouldReceive('disk')->never();
        foreach ([
            'driver' => 'local', 'visibility' => 'public',
            'directory_visibility' => 'public', 'throw' => false,
            'use_path_style_endpoint' => true, 'endpoint' => 'http://invalid.example',
        ] as $key => $value) {
            config(['filesystems.disks.hfl_spaces_private' => array_replace($original, [$key => $value])]);
            $this->upload()->assertStatus(503);
        }
        $this->assertDatabaseCount('invoice_documents', 0);
    }

    public function test_storage_resolution_failure_returns_generic_service_unavailable(): void
    {
        Storage::shouldReceive('disk')->once()->with('hfl_private')
            ->andThrow(new \RuntimeException('SYNTHETIC-INTERNAL-STORAGE-DETAIL'));
        $this->upload()->assertStatus(503)
            ->assertJsonPath('message', 'Private document storage unavailable.')
            ->assertDontSee('SYNTHETIC-INTERNAL-STORAGE-DETAIL');
        $this->assertDatabaseCount('invoice_documents', 0);
    }

    public function test_object_lookup_failure_is_not_a_missing_document(): void
    {
        $url = $this->storedUrl();
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('exists')->once()->andThrow(new \RuntimeException('SYNTHETIC-LOOKUP-DETAIL'));
        $disk->shouldReceive('readStream')->never();
        Storage::shouldReceive('disk')->once()->with('hfl_private')->andReturn($disk);
        $this->getJson($url)->assertStatus(503)
            ->assertJsonPath('message', 'Private document storage unavailable.')
            ->assertDontSee('SYNTHETIC-LOOKUP-DETAIL');
        $this->assertDatabaseCount('invoice_documents', 1);
    }

    public function test_missing_object_remains_not_found(): void
    {
        $url = $this->storedUrl();
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('exists')->once()->andReturn(false);
        $disk->shouldReceive('readStream')->never();
        Storage::shouldReceive('disk')->once()->with('hfl_private')->andReturn($disk);
        $this->getJson($url)->assertNotFound();
        $this->assertDatabaseCount('invoice_documents', 1);
    }
}
