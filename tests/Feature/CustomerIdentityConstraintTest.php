<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class CustomerIdentityConstraintTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
            || Schema::hasTable('customers')
        ) {
            throw new RuntimeException('Isolated identity fixture required.');
        }

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('customer_id')->nullable();
            $table->string('username')->nullable();
        });
    }

    private function migration()
    {
        return require database_path(
            'migrations/2026_12_09_130000_enforce_customer_identity_uniqueness.php'
        );
    }

    private function insert(?string $id, ?string $username): void
    {
        DB::table('customers')->insert([
            'customer_id' => $id,
            'username' => $username,
        ]);
    }

    private function names(): array
    {
        return array_column(Schema::getIndexes('customers'), 'name');
    }

    private function assertNoNewIndexes(): void
    {
        $this->assertNotContains(
            'hfl12_customers_customer_id_unique', $this->names()
        );
        $this->assertNotContains(
            'hfl12_customers_username_unique', $this->names()
        );
    }

    public function test_valid_data_and_nullable_identifiers_are_preserved(): void
    {
        $this->insert('HFL-A', 'HFL-A');
        $this->insert(null, null);
        $this->insert(null, null);

        $before = DB::table('customers')->orderBy('id')->get()->toArray();

        $this->migration()->up();

        $this->assertContains(
            'hfl12_customers_customer_id_unique', $this->names()
        );
        $this->assertContains(
            'hfl12_customers_username_unique', $this->names()
        );
        $this->assertEquals(
            $before, DB::table('customers')->orderBy('id')->get()->toArray()
        );

        $this->insert(null, null);
        $this->assertDatabaseCount('customers', 4);
    }

    public function test_new_duplicate_customer_id_is_rejected(): void
    {
        $this->migration()->up();
        $this->insert('HFL-A', 'user-a');

        $this->expectException(QueryException::class);
        $this->insert('HFL-A', 'user-b');
    }

    public function test_new_duplicate_username_is_rejected(): void
    {
        $this->migration()->up();
        $this->insert('HFL-A', 'user-a');

        $this->expectException(QueryException::class);
        $this->insert('HFL-B', 'user-a');
    }

    public function test_legacy_duplicate_customer_id_blocks_migration(): void
    {
        $this->insert('HFL-A', 'user-a');
        $this->insert('HFL-A', 'user-b');

        $this->assertBlocked('Duplicate customer identity detected: customer_id.');
    }

    public function test_legacy_duplicate_username_blocks_migration(): void
    {
        $this->insert('HFL-A', 'user-a');
        $this->insert('HFL-B', 'user-a');

        $this->assertBlocked('Duplicate customer identity detected: username.');
    }

    public function test_cross_account_collision_blocks_migration(): void
    {
        $this->insert('HFL-A', 'user-a');
        $this->insert('HFL-B', 'HFL-A');

        $this->assertBlocked('Cross-account customer identity collision detected.');
    }

    private function assertBlocked(string $message): void
    {
        $before = DB::table('customers')->orderBy('id')->get()->toArray();

        try {
            $this->migration()->up();
            $this->fail('Conflicting identities were accepted.');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertNoNewIndexes();

        $this->assertEquals(
            $before, DB::table('customers')->orderBy('id')->get()->toArray()
        );
    }

    public function test_rollback_preserves_preexisting_unique_index(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->unique('customer_id', 'customers_customer_id_unique');
        });

        $this->insert('HFL-A', 'user-a');

        $this->migration()->up();

        $this->assertNotContains(
            'hfl12_customers_customer_id_unique', $this->names()
        );
        $this->assertContains(
            'hfl12_customers_username_unique', $this->names()
        );

        $this->migration()->down();

        $this->assertNoNewIndexes();
        $this->assertContains('customers_customer_id_unique', $this->names());
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_rollback_removes_only_new_indexes(): void
    {
        $this->insert('HFL-A', 'user-a');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertNoNewIndexes();
        $this->assertDatabaseCount('customers', 1);
    }
}
