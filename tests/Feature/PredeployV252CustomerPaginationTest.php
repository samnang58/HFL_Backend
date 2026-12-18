<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV252CustomerPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        $user = User::create([
            'name' => 'Synthetic Sales Owner',
            'email' => 'pagination-probe@example.invalid',
            'password' => Hash::make('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]);
        Sanctum::actingAs($user);
        return $user;
    }

    private function customer(string $id, array $fields = []): int
    {
        return DB::table('customers')->insertGetId(array_merge([
            'customer_id' => $id,
            'full_name' => 'Synthetic Customer',
            'customer_group' => 'General',
            'status' => 'Active',
        ], $fields));
    }

    public function test_default_page_is_bounded_and_order_is_stable(): void
    {
        $this->staff();
        $ids = [];
        for ($i = 1; $i <= 55; $i++) {
            $ids[] = $this->customer('PAGE' . str_pad((string) $i, 4, '0', STR_PAD_LEFT));
        }
        $this->customer('HFLTESTPAGE');
        $expected = array_reverse($ids);

        $first = $this->getJson('/api/v1/customers?paginate=1')
            ->assertOk()->assertJsonPath('data.total', 55)
            ->assertJsonPath('data.per_page', 50)
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonCount(50, 'data.data');
        $second = $this->getJson('/api/v1/customers?paginate=1&page=2')
            ->assertOk()->assertJsonCount(5, 'data.data');
        $this->assertSame(array_slice($expected, 0, 50), array_column($first->json('data.data'), 'id'));
        $this->assertSame(array_slice($expected, 50), array_column($second->json('data.data'), 'id'));
    }

    public function test_search_and_filters_apply_before_pagination(): void
    {
        $owner = $this->staff();
        $match = $this->customer('FILTER01', [
            'customer_group' => 'Wholesale', 'status' => 'Inactive',
            'sales_owner_id' => $owner->id,
        ]);
        $this->customer('FILTER02', ['customer_group' => 'Wholesale']);
        $this->customer('FILTER03', ['status' => 'Inactive', 'sales_owner_id' => $owner->id]);
        $this->customer('HFLTESTFILTER', [
            'customer_group' => 'Wholesale', 'status' => 'Inactive',
            'sales_owner_id' => $owner->id,
        ]);
        $query = http_build_query([
            'paginate' => 1, 'search' => 'Synthetic Sales Owner',
            'customer_group' => 'Wholesale', 'status' => 'Inactive',
            'sales_owner_id' => $owner->id, 'per_page' => 1,
        ]);
        $this->getJson('/api/v1/customers?' . $query)
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $match);
    }

    public function test_search_treats_wildcards_as_literal_characters(): void
    {
        $this->staff();
        $match = $this->customer('LITERAL01', ['full_name' => 'Probe%_!Name']);
        $this->customer('LITERAL02', ['full_name' => 'ProbeABCName']);
        $this->getJson('/api/v1/customers?' . http_build_query([
            'paginate' => 1, 'search' => '%_!',
        ]))->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $match);
    }

    public function test_legacy_null_group_and_status_keep_display_defaults(): void
    {
        $this->staff();
        $match = $this->customer('NULLDEFAULT', ['customer_group' => null, 'status' => null]);
        $this->customer('OTHERDEFAULT', ['customer_group' => 'Wholesale']);
        $this->getJson('/api/v1/customers?paginate=1&customer_group=General&status=Active')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $match);
    }

    public function test_invalid_pagination_and_search_are_rejected(): void
    {
        $this->staff();
        foreach ([
            'paginate=1&per_page=101', 'paginate=1&per_page=0',
            'paginate=1&page=0', 'paginate=1&page=100001',
            'paginate=1&search[]=bad', 'paginate=1&status=unknown',
            'paginate=unexpected',
        ] as $query) {
            $this->getJson('/api/v1/customers?' . $query)->assertUnprocessable();
        }
    }

    public function test_legacy_array_contract_is_preserved(): void
    {
        $this->staff();
        $id = $this->customer('LEGACY001');
        $this->customer('HFLTESTLEGACY');
        $this->getJson('/api/v1/customers')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/customers?paginate=0')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_guest_cannot_access_paginated_customer_data(): void
    {
        $this->getJson('/api/v1/customers?paginate=1')->assertUnauthorized();
    }
}
