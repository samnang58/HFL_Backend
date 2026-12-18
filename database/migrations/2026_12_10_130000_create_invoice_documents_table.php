<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignId('invoice_id')
                ->constrained('invoices')->restrictOnDelete();

            $table->foreignId('uploaded_by')
                ->constrained('users')->restrictOnDelete();

            $table->string('disk', 32);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('invoice_documents')->exists()) {
            throw new RuntimeException(
                'Preserve invoice documents before rollback.'
            );
        }

        Schema::dropIfExists('invoice_documents');
    }
};
