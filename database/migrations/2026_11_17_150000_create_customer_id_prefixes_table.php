<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Additive migration only: no existing customer rows are modified.
        Schema::create('customer_id_prefixes', function (Blueprint $table) {
            $table->id();
            $table->string('prefix', 8)->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('customer_id_prefixes')->insert([
            ['prefix' => 'HFL', 'created_by' => null, 'created_at' => $now, 'updated_at' => $now],
            ['prefix' => 'SDL', 'created_by' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_id_prefixes');
    }
};
