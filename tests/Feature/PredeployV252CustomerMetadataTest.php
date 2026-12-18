<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV252CustomerMetadataTest extends TestCase
{
    use RefreshDatabase;

    public function test_filtered_page_preserves_global_customer_statistics_and_groups(): void
    {
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic Admin',
            'email' => 'customer-meta@example.invalid',
            'password' => Hash::make('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]));
        foreach ([
            ['META01', 'Active', 'Wholesale', 'Company'],
            ['META02', 'Inactive', 'Retail', null],
            ['META03', null, null, '   '],
            ['HFLTESTMETA', 'Active', 'Hidden', 'Test Company'],
        ] as [$id, $status, $group, $company]) {
            DB::table('customers')->insert([
                'customer_id' => $id, 'full_name' => 'Synthetic Customer',
                'status' => $status, 'customer_group' => $group, 'company_name' => $company,
            ]);
        }
        $this->getJson('/api/v1/customers?paginate=1&per_page=1&customer_group=Wholesale')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.stats.total', 3)
            ->assertJsonPath('data.stats.active', 2)
            ->assertJsonPath('data.stats.inactive', 1)
            ->assertJsonPath('data.stats.companies', 1)
            ->assertJsonPath('data.groups', ['General', 'Retail', 'Wholesale']);
        $this->getJson('/api/v1/customers?paginate=1&search=NOTFOUND')
            ->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.stats.total', 3);
        $this->getJson('/api/v1/customers')->assertOk()->assertJsonCount(3, 'data');
    }
}
