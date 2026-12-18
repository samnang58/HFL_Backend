<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->string('pricing_type', 10)
                ->nullable()->default('GC')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('packages')->whereNull('pricing_type')->exists()) {
            throw new RuntimeException(
                'Resolve unclassified packages before pricing schema rollback.'
            );
        }

        Schema::table('packages', function (Blueprint $table) {
            $table->string('pricing_type', 10)
                ->nullable(false)->default('GC')->change();
        });
    }
};
