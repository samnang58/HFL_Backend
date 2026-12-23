<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('telegram_customer_links', function (Blueprint $table) {
            $table->foreignId('verified_customer_id')->nullable()->unique()
                ->constrained('customers')->nullOnDelete();
        });
        Schema::create('telegram_customer_link_codes', function (Blueprint $table) {
            $table->foreignId('customer_pk')->primary()->constrained('customers')->cascadeOnDelete();
            $table->string('code_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_customer_link_codes');
        Schema::table('telegram_customer_links', function (Blueprint $table) {
            $table->dropForeign(['verified_customer_id']);
            $table->dropUnique(['verified_customer_id']);
            $table->dropColumn('verified_customer_id');
        });
    }
};
