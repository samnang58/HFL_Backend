<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('china_waybill_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('status', 20)->default('queued');

            // Active runs share one unique slot.
            // Terminal runs release it by setting it to null.
            $table->string('active_slot', 32)
                ->nullable()
                ->default('waybill')
                ->unique();

            $table->string('source', 20);
            $table->unsignedBigInteger('requested_by')->nullable();

            $table->json('filters');
            $table->json('result')->nullable();

            $table->string('failure_code', 64)->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['requested_by', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('china_waybill_runs');
    }
};
