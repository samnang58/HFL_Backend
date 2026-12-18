<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV29DCustomerMetadataTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): void
    {
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic Admin',
            'email' => 'v29d@example.invalid',
            'password' => Hash::make('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]));
    }

    public function test_empty_customer_metadata_has_zero_counts_and_no_groups(): void
    {
        $this->signIn();
        $this->getJson('/api/v1/customers?paginate=1')
            ->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.stats', [
                'total' => 0, 'active' => 0, 'inactive' => 0, 'companies' => 0,
            ])->assertJsonPath('data.groups', []);
    }

    public function test_grouped_summary_preserves_scope_totals_and_uses_one_metadata_query(): void
    {
        $this->signIn();
        foreach ([
            ['V29D01', 'Active', 'Retail', 'Company'],
            ['V29D02', 'Inactive', 'Retail', ''],
            ['V29D03', null, null, '   '],
            ['V29D04', 'active', 'General', null],
            ['V29D05', 'Inactive', '', 'Other company'],
            ['HFLTESTV29D', 'Active', 'Hidden', 'Test company'],
        ] as [$id, $status, $group, $company]) {
            DB::table('customers')->insert([
                'customer_id' => $id, 'full_name' => 'Synthetic',
                'status' => $status, 'customer_group' => $group, 'company_name' => $company,
            ]);
        }
        $queries = [];
        DB::listen(function (QueryExecuted $event) use (&$queries): void {
            $sql = strtolower(str_replace(['`', '"'], '', $event->sql));
            if (preg_match('/\bfrom\s+customers\b/', $sql)) {
                $queries[] = $sql;
            }
        });
        $this->getJson('/api/v1/customers?paginate=1&per_page=1&customer_group=Retail')
            ->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.stats', [
                'total' => 5, 'active' => 3, 'inactive' => 2, 'companies' => 2,
            ])->assertJsonPath('data.groups', ['General', 'Retail']);
        // Metadata aggregate + filtered paginator count + page select.
        $this->assertCount(3, $queries);
        $this->assertCount(1, array_filter($queries, fn ($sql) => str_contains($sql, 'group by')));
        $this->getJson('/api/v1/customers?paginate=1&search=NOTFOUND')
            ->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.stats.total', 5)
            ->assertJsonPath('data.groups', ['General', 'Retail']);
    }
}
