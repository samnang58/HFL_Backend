<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PrivateInvoiceDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_storage_defaults_are_private_and_disabled(): void
    {
        $this->assertFalse(config('hfl_documents.enabled'));
        $this->assertSame(
            'private',
            config('filesystems.disks.hfl_private.visibility')
        );
        $this->assertSame(
            'private',
            config('filesystems.disks.hfl_spaces_private.visibility')
        );
        $this->assertTrue(
            config('filesystems.disks.hfl_spaces_private.throw')
        );
        $this->assertTrue(class_exists(\Aws\S3\S3Client::class));
        $this->assertTrue(class_exists(
            \League\Flysystem\AwsS3V3\AwsS3V3Adapter::class
        ));
    }

    public function test_private_document_access_and_isolation(): void
    {
        Storage::fake('hfl_private');

        $invoice = DB::table('invoices')->insertGetId([
            'invoice_no' => 'PRIVATE-PROBE-1',
            'is_test' => false,
        ]);

        $other = DB::table('invoices')->insertGetId([
            'invoice_no' => 'PRIVATE-PROBE-2',
            'is_test' => false,
        ]);

        $url = "/api/v1/invoices/{$invoice}/documents";

        $this->getJson($url)->assertUnauthorized();

        $user = User::create([
            'name' => 'Synthetic Staff',
            'email' => 'documents@example.invalid',
            'password' => bcrypt('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        $this->getJson($url)->assertStatus(503);

        config([
            'hfl_documents.enabled' => true,
            'hfl_documents.disk' => 'hfl_private',
        ]);

        $this->postJson($url, [
            'document' => UploadedFile::fake()
                ->createWithContent('invalid.pdf', 'Not a PDF'),
        ])->assertUnprocessable();

        $bytes = "%PDF-1.4\n% Synthetic document fixture\n%%EOF\n";

        $result = $this->postJson($url, [
            'document' => UploadedFile::fake()
                ->createWithContent('invoice.pdf', $bytes),
        ])->assertSuccessful();

        $id = $result->json('data.id');

        $this->assertNotEmpty($id);

        Storage::disk('hfl_private')->assertExists(
            "invoices/{$invoice}/{$id}.pdf"
        );

        $this->assertDatabaseHas('invoice_documents', [
            'id' => $id,
            'invoice_id' => $invoice,
            'uploaded_by' => $user->id,
            'sha256' => hash('sha256', $bytes),
        ]);

        $this->getJson($url)->assertSuccessful();

        $download = $this->get($url.'/'.$id)
            ->assertSuccessful()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertDownload('invoice-document.pdf');

        $this->assertSame($bytes, $download->streamedContent());

        $this->getJson(
            "/api/v1/invoices/{$other}/documents/{$id}"
        )->assertNotFound();

        $reader = User::create([
            'name' => 'Read-only fixture',
            'email' => 'reader@example.invalid',
            'password' => bcrypt('synthetic-only'),
            'role' => 'Sales',
            'permissions' => ['invoice.view'],
            'is_active' => true,
        ]);
        Sanctum::actingAs($reader);
        $this->getJson($url)->assertSuccessful();
        $this->postJson($url, [])->assertForbidden();

        $reader->permissions = [];
        $reader->save();
        Sanctum::actingAs($reader);
        $this->getJson($url)->assertForbidden();
        $this->getJson($url.'/'.$id)->assertForbidden();

        Sanctum::actingAs($user);
        Storage::disk('hfl_private')->put(
            "invoices/{$invoice}/{$id}.pdf", str_repeat('x', strlen($bytes))
        );
        $this->getJson($url.'/'.$id)->assertStatus(503);

        config(['hfl_documents.disk' => 'public']);
        $this->postJson($url, [
            'document' => UploadedFile::fake()
                ->createWithContent('invoice.pdf', $bytes),
        ])->assertStatus(503);

        config(['hfl_documents.disk' => 'hfl_spaces_private']);
        config(['filesystems.disks.hfl_spaces_private.endpoint' => 'http://invalid.example']);
        $this->postJson($url, [
            'document' => UploadedFile::fake()
                ->createWithContent('invoice.pdf', $bytes),
        ])->assertStatus(503);

        $this->app->instance('env', 'production');
        try {
            $this->getJson($url)->assertStatus(503);
        } finally {
            $this->app->instance('env', 'testing');
        }
    }
}
