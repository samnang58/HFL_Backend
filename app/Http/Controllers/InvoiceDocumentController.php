<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\User;
use App\Support\CanonicalDatabaseId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class InvoiceDocumentController extends ApiController
{
    private function authorizeInvoice(Request $request, $id): string
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->is_active, 403);
        abort_unless(config('hfl_documents.enabled') === true, 503);
        // Production admission requires an approved malware scanning workflow.
        abort_unless(app()->environment('local', 'testing'), 503);

        $key = CanonicalDatabaseId::normalize($id);
        abort_if($key === null, 404);

        $invoice = Invoice::where('is_test', false)->findOrFail($key);

        abort_unless((string) $invoice->getKey() === $key, 404);

        return $key;
    }

    private function disk(string $name)
    {
        abort_unless(in_array($name, [
            'hfl_private', 'hfl_spaces_private',
        ], true), 503);

        $cfg = config('filesystems.disks.'.$name);
        abort_unless(
            is_array($cfg)
            && ($cfg['visibility'] ?? null) === 'private'
            && ($cfg['directory_visibility'] ?? null) === 'private'
            && ($cfg['throw'] ?? null) === true,
            503
        );

        if ($name === 'hfl_private') {
            abort_unless(
                app()->environment('local', 'testing')
                && ($cfg['driver'] ?? null) === 'local'
                && ($cfg['root'] ?? null) === storage_path('app/private/hfl-documents')
                && ($cfg['serve'] ?? null) === false,
                503
            );
        } else {
            $region = $cfg['region'] ?? '';
            $endpoint = $cfg['endpoint'] ?? '';
            $bucket = $cfg['bucket'] ?? '';

            abort_unless(
                ($cfg['driver'] ?? null) === 's3'
                && ($cfg['use_path_style_endpoint'] ?? null) === false
                && is_string($region)
                && preg_match('/\A[a-z]{3}[0-9]+\z/', $region)
                && $endpoint === "https://{$region}.digitaloceanspaces.com"
                && is_string($bucket)
                && preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket)
                && is_string($cfg['key'] ?? null)
                && trim($cfg['key']) !== ''
                && is_string($cfg['secret'] ?? null)
                && trim($cfg['secret']) !== '',
                503
            );
        }

        try {
            return Storage::disk($name);
        } catch (\Throwable $e) {
            abort(503, 'Private document storage unavailable.');
        }
    }

    public function index(Request $request, $id)
    {
        $key = $this->authorizeInvoice($request, $id);

        return $this->ok(
            DB::table('invoice_documents')
                ->where('invoice_id', $key)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(25, ['id', 'size_bytes', 'created_at'])
        );
    }

    public function store(Request $request, $id)
    {
        $key = $this->authorizeInvoice($request, $id);

        $request->validate([
            'document' => 'required|file|mimes:pdf|max:10240',
        ]);

        $file = $request->file('document');
        $source = $file->getRealPath();

        abort_unless(
            file_get_contents($source, false, null, 0, 5) === '%PDF-',
            422
        );

        $checksum = hash_file('sha256', $source);

        abort_if($checksum === false, 500);

        $uuid = (string) Str::uuid();
        $directory = 'invoices/'.$key;

        $name = config('hfl_documents.disk');
        abort_unless(is_string($name), 503);

        $disk = $this->disk($name);

        try {
            $stored = $disk->putFileAs(
                $directory,
                $file,
                $uuid.'.pdf',
                ['visibility' => 'private']
            );

            if ($stored !== $directory.'/'.$uuid.'.pdf') {
                throw new \RuntimeException('Unexpected storage result.');
            }
        } catch (\Throwable $e) {
            abort(503, 'Private document storage unavailable.');
        }

        DB::table('invoice_documents')->insert([
            'id' => $uuid,
            'invoice_id' => $key,
            'uploaded_by' => $request->user()->getKey(),
            'disk' => $name,
            'size_bytes' => $file->getSize(),
            'sha256' => $checksum,
            'created_at' => now(),
        ]);

        return $this->ok(['id' => $uuid], 'Document stored.');
    }

    public function download(Request $request, $id, string $document)
    {
        $key = $this->authorizeInvoice($request, $id);

        $record = DB::table('invoice_documents')
            ->where('invoice_id', $key)
            ->where('id', $document)
            ->first();

        abort_if($record === null, 404);

        $path = 'invoices/'.$key.'/'.$record->id.'.pdf';
        $disk = $this->disk($record->disk);

        try {
            $exists = $disk->exists($path);
        } catch (\Throwable $e) {
            abort(503, 'Private document storage unavailable.');
        }
        abort_unless($exists, 404);

        // Verify the complete object before sending any bytes to the client.
        abort_unless((int) $record->size_bytes > 0
            && (int) $record->size_bytes <= 10485760, 503);
        try {
            $stream = $disk->readStream($path);
            if (!is_resource($stream)) {
                throw new \RuntimeException('Document stream unavailable.');
            }
            try {
                $bytes = stream_get_contents($stream, 10485761);
            } finally {
                fclose($stream);
            }
        } catch (\Throwable $e) {
            abort(503, 'Private document storage unavailable.');
        }

        abort_unless(is_string($bytes)
            && strlen($bytes) === (int) $record->size_bytes
            && hash_equals($record->sha256, hash('sha256', $bytes)),
            503, 'Document integrity verification failed.');

        return response()->streamDownload(static function () use ($bytes) {
            echo $bytes;
        }, 'invoice-document.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
