<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'china_waybill_runs',
            function (Blueprint $table): void {
                $table->string('progress_stage', 20)->nullable();
                $table->unsignedInteger('fetched_rows')->nullable();
                $table->unsignedSmallInteger('fetched_pages')->nullable();
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'china_waybill_runs',
            function (Blueprint $table): void {
                $table->dropColumn([
                    'progress_stage',
                    'fetched_rows',
                    'fetched_pages',
                ]);
            }
        );
    }
};
