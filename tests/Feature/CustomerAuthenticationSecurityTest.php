<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class CustomerAuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/customer';

    private const PASSWORD = 'Synthetic-Test-Password-2026';

    private function makeCustomer(
        string $suffix = '1001',
        string $status = 'Active'
    ): Customer {
        return Customer::create([
            'customer_id' => 'HFL' . $suffix,
            'customer_code' => 'HFL' . $suffix,
            'username' => 'synthetic-' . $suffix,
            'full_name' => 'Synthetic Customer ' . $suffix,
            'email' => 'customer-' . $suffix . '@example.com',
            'password' => Hash::make(self::PASSWORD),
            'status' => $status,
        ]);
    }

    private function login(Customer $customer)
    {
        return $this->postJson(self::BASE . '/login', [
            'username' => $customer->username,
            'password' => self::PASSWORD,
        ]);
    }

    private function token(Customer $customer): string
    {
        return $customer
            ->createToken('synthetic-security-test')
            ->plainTextToken;
    }

    public function test_valid_customer_can_login(): void
    {
        $customer = $this->makeCustomer();

        $response = $this->login($customer);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.customer.id', $customer->id)
            ->assertJsonStructure([
                'data' => ['token', 'customer'],
            ])
            ->assertJsonMissingPath('data.customer.password');

        $token = $response->json('data.token');

        $this->assertNotEmpty($token);
        $this->assertNotNull(
            PersonalAccessToken::findToken($token)
        );

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_issued_customer_token_expires_after_seven_days(): void
    {
        $this->freezeTime();

        $customer = $this->makeCustomer();

        $response = $this->login($customer)->assertOk();

        $token = $response->json('data.token');

        $storedToken = PersonalAccessToken::findToken($token);

        $this->assertNotNull($storedToken);
        $this->assertNotNull($storedToken->expires_at);

        $this->assertSame(
            now()->addDays(7)->toDateTimeString(),
            $storedToken->expires_at->toDateTimeString()
        );

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertOk();

        $this->travel(8)->days();

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_login_with_customer_id(): void
    {
        $customer = $this->makeCustomer();

        $this->postJson(self::BASE . '/login', [
            'username' => $customer->customer_id,
            'password' => self::PASSWORD,
        ])->assertOk()
          ->assertJsonPath('data.customer.id', $customer->id);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        $this->postJson(self::BASE . '/login', [
            'username' => $customer->username,
            'password' => 'incorrect-synthetic-password',
        ])->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unknown_customer_is_rejected(): void
    {
        $this->postJson(self::BASE . '/login', [
            'username' => 'nonexistent-synthetic-customer',
            'password' => self::PASSWORD,
        ])->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_inactive_customer_cannot_login(): void
    {
        $customer = $this->makeCustomer('1001', 'Inactive');

        $this->login($customer)->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_missing_credentials_are_rejected(): void
    {
        $this->postJson(self::BASE . '/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'username',
                'password',
            ]);
    }

    public function test_guest_cannot_access_customer_profile(): void
    {
        $this->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_invalid_token_cannot_access_profile(): void
    {
        $this->withToken('invalid-synthetic-token')
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_authenticated_customer_profile_hides_password(): void
    {
        $customer = $this->makeCustomer();

        $this->withToken($this->token($customer))
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonMissingPath('data.password');
    }

    public function test_inactive_customer_token_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        $token = $this->token($customer);

        $customer->update(['status' => 'Inactive']);

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(403);
    }

    public function test_expired_token_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        $token = $customer->createToken(
            'expired-synthetic-token',
            ['*'],
            now()->subMinute()
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_logout_revokes_customer_token(): void
    {
        $customer = $this->makeCustomer();

        $token = $this->token($customer);
        $otherToken = $this->token($customer);

        $this->withToken($token)
            ->postJson(self::BASE . '/logout')
            ->assertOk();

        $this->assertNull(
            PersonalAccessToken::findToken($token)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($otherToken)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_staff_token_cannot_access_customer_api(): void
    {
        $staff = User::create([
            'name' => 'Synthetic Staff',
            'email' => 'staff-test@example.com',
            'password' => Hash::make(self::PASSWORD),
            'role' => 'Super Admin',
            'permissions' => [],
            'is_active' => true,
        ]);

        $token = $staff->createToken(
            'synthetic-staff'
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(403);
    }

    public function test_customer_token_cannot_access_staff_dashboard(): void
    {
        $customer = $this->makeCustomer();

        $this->withToken($this->token($customer))
            ->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    public function test_customer_only_receives_own_shipments(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        foreach ([
            [$customerA, 'SYNTHETIC-TRACK-A'],
            [$customerB, 'SYNTHETIC-TRACK-B'],
        ] as [$customer, $tracking]) {
            DB::table('packages')->insert([
                'package_id' => $tracking,
                'code' => $tracking,
                'tracking_number' => $tracking,
                'customer_id' => $customer->customer_id,
                'product_name' => 'Synthetic Package',
                'status' => 'In Transit',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->withToken($this->token($customerA))
            ->getJson(
                self::BASE . '/shipments?customer_id=' .
                $customerB->customer_id
            )
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.tracking_number',
                'SYNTHETIC-TRACK-A'
            )
            ->assertJsonMissing([
                'tracking_number' => 'SYNTHETIC-TRACK-B',
            ]);
    }

    private function makeStaffToken(): string
    {
        $staff = User::create([
            'name' => 'Synthetic Security Admin',
            'email' => 'revocation-admin@example.com',
            'password' => Hash::make(self::PASSWORD),
            'role' => 'Super Admin',
            'permissions' => [],
            'is_active' => true,
        ]);

        return $staff->createToken(
            'synthetic-security-admin'
        )->plainTextToken;
    }

    public function test_password_change_revokes_only_target_customer_tokens(): void
    {
        $customer = $this->makeCustomer('1001');
        $otherCustomer = $this->makeCustomer('1002');

        $oldToken = $this->token($customer);
        $secondToken = $this->token($customer);
        $otherToken = $this->token($otherCustomer);
        $staffToken = $this->makeStaffToken();

        $newPassword = 'New-Synthetic-Password-2026';

        $this->withToken($staffToken)
            ->putJson('/api/v1/customers/' . $customer->id, [
                'full_name' => $customer->full_name,
                'password' => $newPassword,
            ])
            ->assertOk();

        $this->assertTrue(
            Hash::check($newPassword, $customer->fresh()->password)
        );

        $this->assertFalse(
            Hash::check(self::PASSWORD, $customer->fresh()->password)
        );

        $this->assertNull(
            PersonalAccessToken::findToken($oldToken)
        );

        $this->assertNull(
            PersonalAccessToken::findToken($secondToken)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($otherToken)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($staffToken)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($oldToken)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);

        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $otherCustomer->id);
    }

    public function test_account_deactivation_revokes_customer_tokens(): void
    {
        $customer = $this->makeCustomer();

        $oldToken = $this->token($customer);
        $secondToken = $this->token($customer);
        $staffToken = $this->makeStaffToken();

        $this->withToken($staffToken)
            ->putJson('/api/v1/customers/' . $customer->id, [
                'full_name' => $customer->full_name,
                'status' => 'Inactive',
            ])
            ->assertOk();

        $this->assertSame(
            'Inactive',
            $customer->fresh()->status
        );

        $this->assertNull(
            PersonalAccessToken::findToken($oldToken)
        );

        $this->assertNull(
            PersonalAccessToken::findToken($secondToken)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($staffToken)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($oldToken)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_ordinary_profile_update_preserves_customer_tokens(): void
    {
        $customer = $this->makeCustomer();

        $customerToken = $this->token($customer);
        $staffToken = $this->makeStaffToken();

        $this->withToken($staffToken)
            ->putJson('/api/v1/customers/' . $customer->id, [
                'full_name' => 'Updated Synthetic Customer',
            ])
            ->assertOk();

        $this->assertSame(
            'Updated Synthetic Customer',
            $customer->fresh()->full_name
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($customerToken)
        );

        $this->assertTrue(
            Hash::check(self::PASSWORD, $customer->fresh()->password)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($customerToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id);
    }

    private function createIsolationPackage(
        Customer $customer,
        string $tracking
    ): void {
        DB::table('packages')->insert([
            'package_id' => $tracking,
            'code' => $tracking,
            'tracking_number' => $tracking,
            'customer_id' => $customer->customer_id,
            'customer_name' => $customer->full_name,
            'product_name' => 'Synthetic Isolation Package',
            'shipping_mode' => 'Land',
            'status' => 'In Transit',
            'total_cbm' => 1.25,
            'total_weight' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_shipment_counts_are_isolated_by_customer(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $this->createIsolationPackage($customerA, 'ISO-COUNT-A1');
        $this->createIsolationPackage($customerA, 'ISO-COUNT-A2');
        $this->createIsolationPackage($customerB, 'ISO-COUNT-B1');

        $this->withToken($this->token($customerA))
            ->getJson(
                self::BASE . '/shipments/counts?customer_id=' .
                $customerB->customer_id
            )
            ->assertOk()
            ->assertJsonPath('data.all', 2)
            ->assertJsonPath('data.in_transit', 2);
    }

    public function test_customer_cannot_read_another_customer_shipment(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $this->createIsolationPackage($customerA, 'ISO-DETAIL-A');
        $this->createIsolationPackage($customerB, 'ISO-DETAIL-B');

        $token = $this->token($customerA);

        $this->withToken($token)
            ->getJson(self::BASE . '/shipments/ISO-DETAIL-A')
            ->assertOk();

        $this->withToken($token)
            ->getJson(self::BASE . '/shipments/ISO-DETAIL-B')
            ->assertStatus(404);

        $this->withToken($token)
            ->getJson(self::BASE . '/shipments/ISO-NONEXISTENT')
            ->assertStatus(404);
    }

    public function test_customer_cannot_track_another_customer_shipment(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $this->createIsolationPackage($customerA, 'ISO-TRACK-A');
        $this->createIsolationPackage($customerB, 'ISO-TRACK-B');

        $token = $this->token($customerA);

        $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/ISO-TRACK-A/tracking'
            )
            ->assertOk();

        $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/ISO-TRACK-B/tracking'
            )
            ->assertStatus(404);

        $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/ISO-NONEXISTENT/tracking'
            )
            ->assertStatus(404);
    }

    public static function invalidCustomerIdentifiers(): array
    {
        return [
            'null identifier' => [null],
            'empty identifier' => [''],
            'whitespace identifier' => ['   '],
            'padded identifier' => [' HFL1001 '],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCustomerIdentifiers')]
    public function test_invalid_customer_identifier_blocks_login_and_api_access(
        ?string $identifier
    ): void {
        $customer = $this->makeCustomer();

        // Simulate malformed historical data without using
        // the normal customer creation or update endpoints.
        DB::table('customers')
            ->where('id', $customer->id)
            ->update(['customer_id' => $identifier]);

        $customer->refresh();

        $this->assertFalse(
            $customer->hasUsableCustomerId()
        );

        $this->login($customer)
            ->assertStatus(401)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount(
            'personal_access_tokens',
            0
        );

        // Simulate a token issued before identifier validation
        // was introduced.
        $legacyToken = $this->token($customer);

        $this->app['auth']->forgetGuards();

        $this->withToken($legacyToken)
            ->getJson(self::BASE . '/me')
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $this->withToken($legacyToken)
            ->getJson(self::BASE . '/shipments')
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $this->withToken($legacyToken)
            ->getJson(self::BASE . '/shipments/counts')
            ->assertStatus(403);
    }

    public function test_cross_field_login_collision_is_rejected(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $secondPassword = 'Second-Synthetic-Password-2026';

        DB::table('customers')
            ->where('id', $customerB->id)
            ->update([
                'username' => $customerA->customer_id,
                'password' => Hash::make($secondPassword),
            ]);

        foreach ([self::PASSWORD, $secondPassword] as $password) {
            $this->postJson(self::BASE . '/login', [
                'username' => $customerA->customer_id,
                'password' => $password,
            ])
                ->assertStatus(401)
                ->assertJsonPath('success', false)
                ->assertJsonPath('message', 'Invalid credentials');
        }

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_duplicate_username_login_is_rejected(): void
    {
        // Preserve legacy-schema authentication coverage.
        if (
            !app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Legacy duplicate username fixture requires isolated SQLite.'
            );
        }

        $index = 'hfl12_customers_username_unique';

        $this->assertContains(
            $index,
            array_column(
                \Illuminate\Support\Facades\Schema::getIndexes('customers'),
                'name'
            )
        );

        $level = DB::transactionLevel();

        DB::beginTransaction();

        try {
            DB::statement(
                'DROP INDEX "hfl12_customers_username_unique"'
            );

            $customerA = $this->makeCustomer('1001');
            $customerB = $this->makeCustomer('1002');

            DB::table('customers')
                ->where('id', $customerB->id)
                ->update([
                    'username' => $customerA->username,
                ]);

            $this->login($customerA)
                ->assertStatus(401)
                ->assertJsonPath('message', 'Invalid credentials');

            $this->assertDatabaseCount('personal_access_tokens', 0);
        } finally {
            DB::rollBack($level);
        }

        $this->assertSame($level, DB::transactionLevel());

        $this->assertContains(
            $index,
            array_column(
                \Illuminate\Support\Facades\Schema::getIndexes('customers'),
                'name'
            )
        );
    }

    public function test_same_account_username_and_id_can_match(): void
    {
        $customer = $this->makeCustomer();

        DB::table('customers')
            ->where('id', $customer->id)
            ->update([
                'username' => $customer->customer_id,
            ]);

        $customer->refresh();

        $this->login($customer)
            ->assertOk()
            ->assertJsonPath('data.customer.id', $customer->id);

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_inactive_account_collision_is_also_rejected(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002', 'Inactive');

        DB::table('customers')
            ->where('id', $customerB->id)
            ->update([
                'username' => $customerA->customer_id,
            ]);

        $this->postJson(self::BASE . '/login', [
            'username' => $customerA->customer_id,
            'password' => self::PASSWORD,
        ])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Invalid credentials');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    private function registerCollisionTestPrefix(): void
    {
        DB::table('customer_id_prefixes')->insertOrIgnore([
            'prefix' => 'HFL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function createIdentifierCollisions(): array
    {
        return [
            'username matches another customer ID' => [
                'HFL2002', 'HFL1001', 'username',
            ],
            'customer ID matches another username' => [
                'HFL2001', 'new-synthetic', 'customer_id',
            ],
            'default username would collide' => [
                'HFL2001', null, 'customer_id',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('createIdentifierCollisions')]
    public function test_create_rejects_cross_field_collision(
        string $customerId,
        ?string $username,
        string $errorField
    ): void {
        $this->registerCollisionTestPrefix();

        $existing = $this->makeCustomer('1001');

        $existing->update([
            'username' => 'HFL2001',
        ]);

        $staffToken = $this->makeStaffToken();

        $this->withToken($staffToken)
            ->postJson('/api/v1/customers', [
                'customer_id' => $customerId,
                'username' => $username,
                'full_name' => 'Synthetic New Customer',
                'password' => self::PASSWORD,
                'status' => 'Active',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$errorField]);

        $this->assertDatabaseMissing('customers', [
            'customer_id' => $customerId,
        ]);

        $this->assertSame(
            'HFL2001',
            $existing->fresh()->username
        );
    }

    public function test_update_rejects_username_matching_other_customer_id(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $originalUsername = $customerB->username;

        $this->withToken($this->makeStaffToken())
            ->putJson('/api/v1/customers/' . $customerB->id, [
                'full_name' => $customerB->full_name,
                'username' => $customerA->customer_id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['username']);

        $this->assertSame(
            $originalUsername,
            $customerB->fresh()->username
        );
    }

    public function test_update_rejects_id_matching_other_customer_username(): void
    {
        $this->registerCollisionTestPrefix();

        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $customerA->update([
            'username' => 'HFL2001',
        ]);

        $originalId = $customerB->customer_id;

        $this->withToken($this->makeStaffToken())
            ->putJson('/api/v1/customers/' . $customerB->id, [
                'full_name' => $customerB->full_name,
                'customer_id' => 'HFL2001',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id']);

        $this->assertSame(
            $originalId,
            $customerB->fresh()->customer_id
        );
    }

    public function test_create_preserves_default_customer_username(): void
    {
        $this->registerCollisionTestPrefix();

        $this->withToken($this->makeStaffToken())
            ->postJson('/api/v1/customers', [
                'customer_id' => 'HFL2002',
                'username' => null,
                'full_name' => 'Synthetic Default Username',
                'password' => self::PASSWORD,
                'status' => 'Active',
            ])
            ->assertOk()
            ->assertJsonPath('data.customer_id', 'HFL2002')
            ->assertJsonPath('data.username', 'HFL2002')
            ->assertJsonMissingPath('data.password');

        $this->assertDatabaseHas('customers', [
            'customer_id' => 'HFL2002',
            'customer_code' => 'HFL2002',
            'username' => 'HFL2002',
        ]);
    }

    public function test_update_allows_own_customer_id_as_username(): void
    {
        $this->registerCollisionTestPrefix();

        $customer = $this->makeCustomer('1001');

        $this->withToken($this->makeStaffToken())
            ->putJson('/api/v1/customers/' . $customer->id, [
                'full_name' => $customer->full_name,
                'customer_id' => $customer->customer_id,
                'username' => $customer->customer_id,
            ])
            ->assertOk()
            ->assertJsonPath(
                'data.username',
                $customer->customer_id
            );

        $this->assertSame(
            $customer->customer_id,
            $customer->fresh()->username
        );
    }

    public static function customerSummaryEndpoints(): array
    {
        return [
            'bookings' => ['/bookings'],
            'reports' => ['/reports'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customerSummaryEndpoints')]
    public function test_customer_summary_only_contains_own_data(
        string $endpoint
    ): void {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $this->createIsolationPackage(
            $customerA,
            'SUMMARY-OWN-A1'
        );

        $this->createIsolationPackage(
            $customerA,
            'SUMMARY-OWN-A2'
        );

        $this->createIsolationPackage(
            $customerB,
            'SUMMARY-OTHER-B1'
        );

        $token = $this->token($customerA);

        $this->withToken($token)
            ->getJson(
                self::BASE . $endpoint . '?' .
                http_build_query([
                    'customer_id' => $customerB->customer_id,
                ])
            )
            ->assertOk()
            ->assertJsonPath('data.all', 2)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.in_transit', 2);

        $this->withToken($token)
            ->getJson(
                self::BASE . $endpoint .
                '?search=SUMMARY-OTHER-B1'
            )
            ->assertOk()
            ->assertJsonPath('data.all', 0)
            ->assertJsonPath('data.total', 0);

        $this->withToken($token)
            ->getJson(
                self::BASE . $endpoint .
                '?search=SUMMARY-OWN-A1'
            )
            ->assertOk()
            ->assertJsonPath('data.all', 1);

        $this->withToken($token)
            ->getJson(
                self::BASE . $endpoint .
                '?search=%25'
            )
            ->assertOk()
            ->assertJsonPath('data.all', 2);
    }

    public function test_warehouse_addresses_use_authenticated_customer(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        foreach ([
            ['SECURITY-WH-ACTIVE', 'active', 'LAND'],
            ['SECURITY-WH-INACTIVE', 'inactive', 'LAND'],
            ['SECURITY-WH-AIR', 'active', 'AIR'],
        ] as [$code, $status, $mode]) {
            DB::table('warehouses')->insert([
                'code' => $code,
                'name' => $code,
                'country' => 'China',
                'address' => 'Synthetic test address',
                'phone' => '000000000',
                'shipping_mode' => $mode,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $token = $this->token($customerA);

        $response = $this->withToken($token)
            ->getJson(
                self::BASE . '/warehouse-addresses?' .
                http_build_query([
                    'mode' => 'LAND',
                    'customer_id' => $customerB->customer_id,
                    'username' => $customerB->username,
                ])
            )
            ->assertOk();

        $warehouses = collect($response->json('data'));

        $warehouse = $warehouses->firstWhere(
            'code',
            'SECURITY-WH-ACTIVE'
        );

        $this->assertNotNull($warehouse);

        $this->assertStringContainsString(
            $customerA->username,
            $warehouse['contact_name']
        );

        $this->assertStringContainsString(
            $customerA->username,
            $warehouse['receiving_requirement']
        );

        $this->assertStringNotContainsString(
            $customerB->username,
            $warehouse['receiving_requirement']
        );

        $this->assertNull(
            $warehouses->firstWhere(
                'code',
                'SECURITY-WH-INACTIVE'
            )
        );

        $this->assertNull(
            $warehouses->firstWhere(
                'code',
                'SECURITY-WH-AIR'
            )
        );

        $this->withToken($token)
            ->getJson(
                self::BASE . '/warehouse-addresses?mode=INVALID'
            )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mode']);
    }

    public function test_avatar_upload_only_updates_authenticated_customer(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::fake('public');

        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $otherAvatar =
            '/storage/customer-avatars/synthetic-other.png';

        $customerB->update([
            'avatar_url' => $otherAvatar,
        ]);

        $image = \Illuminate\Http\UploadedFile::fake()
            ->image('synthetic-avatar.png', 32, 32);

        $response = $this->withToken($this->token($customerA))
            ->post(
                self::BASE . '/profile/avatar',
                [
                    'avatar' => $image,
                    'customer_id' => $customerB->customer_id,
                    'id' => $customerB->id,
                ],
                ['Accept' => 'application/json']
            )
            ->assertOk()
            ->assertJsonPath(
                'data.customer.id',
                $customerA->id
            )
            ->assertJsonMissingPath('data.customer.password');

        $files = $disk->allFiles('customer-avatars');

        $this->assertCount(1, $files);

        $disk->assertExists($files[0]);

        $this->assertSame(
            $disk->url($files[0]),
            $customerA->fresh()->avatar_url
        );

        $this->assertSame(
            $response->json('data.avatar_url'),
            $customerA->fresh()->avatar_url
        );

        $this->assertSame(
            $otherAvatar,
            $customerB->fresh()->avatar_url
        );
    }

    public function test_avatar_upload_rejects_non_image_files(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::fake('public');

        $customer = $this->makeCustomer();

        $originalAvatar = $customer->avatar_url;

        $file = \Illuminate\Http\UploadedFile::fake()
            ->create('invalid.txt', 1, 'text/plain');

        $this->withToken($this->token($customer))
            ->post(
                self::BASE . '/profile/avatar',
                ['avatar' => $file],
                ['Accept' => 'application/json']
            )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        $this->assertSame(
            $originalAvatar,
            $customer->fresh()->avatar_url
        );

        $this->assertSame(
            [],
            $disk->allFiles('customer-avatars')
        );
    }

    public function test_guest_cannot_access_additional_customer_apis(): void
    {
        foreach ([
            '/bookings',
            '/reports',
            '/warehouse-addresses',
        ] as $endpoint) {
            $this->getJson(self::BASE . $endpoint)
                ->assertStatus(401);
        }

        $this->postJson(
            self::BASE . '/profile/avatar',
            []
        )->assertStatus(401);
    }

    public function test_staff_cannot_access_additional_customer_apis(): void
    {
        $token = $this->makeStaffToken();

        foreach ([
            '/bookings',
            '/reports',
            '/warehouse-addresses',
        ] as $endpoint) {
            $this->withToken($token)
                ->getJson(self::BASE . $endpoint)
                ->assertStatus(403);
        }

        $this->withToken($token)
            ->postJson(
                self::BASE . '/profile/avatar',
                []
            )
            ->assertStatus(403);
    }

    public static function customerScanEndpoints(): array
    {
        return [
            'resolve scan' => ['POST', '/scan/resolve'],
            'recent scans' => ['GET', '/scan/recent'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customerScanEndpoints')]
    public function test_guest_cannot_access_scan_endpoints(
        string $method,
        string $endpoint
    ): void {
        $this->json(
            $method,
            self::BASE . $endpoint
        )->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customerScanEndpoints')]
    public function test_staff_cannot_access_scan_endpoints(
        string $method,
        string $endpoint
    ): void {
        $this->withToken($this->makeStaffToken())
            ->json(
                $method,
                self::BASE . $endpoint
            )
            ->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customerScanEndpoints')]
    public function test_customer_scan_fails_closed_until_implemented(
        string $method,
        string $endpoint
    ): void {
        $customer = $this->makeCustomer('1001');
        $other = $this->makeCustomer('1002');

        $this->createIsolationPackage(
            $other,
            'SYNTHETIC-OTHER-SCAN'
        );

        $packageCount = DB::table('packages')->count();

        $response = $this->withToken($this->token($customer))
            ->json(
                $method,
                self::BASE . $endpoint,
                $method === 'POST' ? [
                    'tracking_number' => 'SYNTHETIC-OTHER-SCAN',
                    'customer_id' => $other->customer_id,
                ] : []
            )
            ->assertStatus(501)
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'Customer scanning is not available.'
            );

        $this->assertStringNotContainsString(
            'SYNTHETIC-OTHER-SCAN',
            $response->getContent()
        );

        $this->assertDatabaseCount(
            'packages',
            $packageCount
        );
    }

    public function test_customer_bearer_token_cannot_access_staff_only_apis(): void
    {
        $customer = $this->makeCustomer();

        $token = $this->token($customer);

        foreach ([
            '/auth/me',
            '/users',
            '/finance/dashboard',
            '/customers',
            '/notifications',
        ] as $endpoint) {
            $this->app['auth']->forgetGuards();

            $this->withToken($token)
                ->getJson('/api/v1' . $endpoint)
                ->assertStatus(403);
        }
    }

    public static function invalidLoginInputs(): array
    {
        return [
            'oversized username' => [
                'username',
                str_repeat('x', 51),
            ],
            'oversized password' => [
                'password',
                str_repeat('x', 101),
            ],
            'username array' => [
                'username',
                ['invalid'],
            ],
            'password array' => [
                'password',
                ['invalid'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLoginInputs')]
    public function test_customer_login_rejects_invalid_input(
        string $field,
        mixed $value
    ): void {
        $customer = $this->makeCustomer();

        $payload = [
            'username' => $customer->username,
            'password' => self::PASSWORD,
        ];

        $payload[$field] = $value;

        $this->postJson(
            self::BASE . '/login',
            $payload
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field]);

        $this->assertDatabaseCount(
            'personal_access_tokens',
            0
        );
    }

    public static function invalidShipmentFilters(): array
    {
        return [
            'unknown filter' => ['invalid-status'],
            'array filter' => [['in_transit']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidShipmentFilters')]
    public function test_shipment_list_rejects_invalid_filter(
        mixed $filter
    ): void {
        $customer = $this->makeCustomer();

        $this->withToken($this->token($customer))
            ->getJson(
                self::BASE . '/shipments?' .
                http_build_query(['filter' => $filter])
            )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filter']);
    }

    public static function validShipmentFilters(): array
    {
        return [
            'all shipments' => [
                'all',
                [
                    'FILTER-OWN-CHINA',
                    'FILTER-OWN-TRANSIT',
                    'FILTER-OWN-ARRIVED',
                ],
            ],
            'china warehouse' => [
                'china_warehouse',
                ['FILTER-OWN-CHINA'],
            ],
            'in transit' => [
                'in_transit',
                ['FILTER-OWN-TRANSIT'],
            ],
            'arrived cambodia' => [
                'arrived_kh',
                ['FILTER-OWN-ARRIVED'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validShipmentFilters')]
    public function test_valid_shipment_filter_preserves_customer_isolation(
        string $filter,
        array $expectedTrackingNumbers
    ): void {
        $customer = $this->makeCustomer('1001');
        $other = $this->makeCustomer('1002');

        foreach ([
            ['CHINA', 'China Warehouse'],
            ['TRANSIT', 'In Transit'],
            ['ARRIVED', 'Cambodia Warehouse'],
        ] as [$suffix, $status]) {
            $ownTracking = 'FILTER-OWN-' . $suffix;
            $otherTracking = 'FILTER-OTHER-' . $suffix;

            $this->createIsolationPackage(
                $customer,
                $ownTracking
            );

            $this->createIsolationPackage(
                $other,
                $otherTracking
            );

            DB::table('packages')
                ->whereIn('tracking_number', [
                    $ownTracking,
                    $otherTracking,
                ])
                ->update(['status' => $status]);
        }

        $response = $this->withToken($this->token($customer))
            ->getJson(
                self::BASE . '/shipments?' .
                http_build_query([
                    'filter' => $filter,
                    'customer_id' => $other->customer_id,
                ])
            )
            ->assertOk();

        $trackingNumbers = collect(
            $response->json('data')
        )->pluck('tracking_number')->all();

        $this->assertEqualsCanonicalizing(
            $expectedTrackingNumbers,
            $trackingNumbers
        );

        $this->assertStringNotContainsString(
            'FILTER-OTHER-',
            $response->getContent()
        );

        if ($filter === 'all') {
            $this->app['auth']->forgetGuards();

            $this->withToken($this->token($customer))
                ->getJson(self::BASE . '/shipments?filter=')
                ->assertOk()
                ->assertJsonCount(3, 'data');
        }
    }

    public static function invalidCustomerSummarySearches(): array
    {
        return [
            'bookings oversized search' => [
                '/bookings',
                str_repeat('x', 256),
            ],
            'bookings array search' => [
                '/bookings',
                ['invalid'],
            ],
            'reports oversized search' => [
                '/reports',
                str_repeat('x', 256),
            ],
            'reports array search' => [
                '/reports',
                ['invalid'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCustomerSummarySearches')]
    public function test_customer_summary_rejects_invalid_search(
        string $endpoint,
        mixed $search
    ): void {
        $customer = $this->makeCustomer();

        $this->withToken($this->token($customer))
            ->getJson(
                self::BASE . $endpoint . '?' .
                http_build_query(['search' => $search])
            )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['search']);
    }

    public function test_customer_profile_exposes_only_approved_fields(): void
    {
        $customer = $this->makeCustomer();

        $customer->forceFill([
            'notes' => 'SYNTHETIC-INTERNAL-STAFF-NOTE',
            'company_name' => 'Synthetic Customer Company',
        ])->save();

        $allowedFields = [
            'id',
            'customer_id',
            'customer_code',
            'username',
            'full_name',
            'company_name',
            'phone',
            'telegram',
            'email',
            'address',
            'province',
            'status',
            'registration_date',
            'avatar_url',
        ];

        $assertProfile = function (array $profile) use (
            $allowedFields,
            $customer
        ): void {
            $this->assertEqualsCanonicalizing(
                $allowedFields,
                array_keys($profile)
            );

            $this->assertSame(
                (int) $customer->id,
                (int) $profile['id']
            );

            $this->assertSame(
                $customer->customer_id,
                $profile['customer_id']
            );

            $this->assertSame(
                $customer->username,
                $profile['username']
            );

            $this->assertSame(
                'Synthetic Customer Company',
                $profile['company_name']
            );

            foreach ([
                'password',
                'remember_token',
                'notes',
                'sales_owner',
                'sales_owner_id',
                'created_by',
                'customer_group',
            ] as $field) {
                $this->assertArrayNotHasKey(
                    $field,
                    $profile
                );
            }
        };

        // Login must return only the approved profile.
        $login = $this->postJson(
            self::BASE . '/login',
            [
                'username' => $customer->username,
                'password' => self::PASSWORD,
            ]
        )->assertOk();

        $token = $login->json('data.token');

        $this->assertNotEmpty($token);

        $assertProfile(
            $login->json('data.customer')
        );

        $this->assertStringNotContainsString(
            'SYNTHETIC-INTERNAL-STAFF-NOTE',
            $login->getContent()
        );

        // Profile restoration must use the same allowlist.
        $this->app['auth']->forgetGuards();

        $me = $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertOk();

        $assertProfile(
            $me->json('data')
        );

        $this->assertStringNotContainsString(
            'SYNTHETIC-INTERNAL-STAFF-NOTE',
            $me->getContent()
        );

        // Avatar upload must not return the full model.
        \Illuminate\Support\Facades\Storage::fake('public');

        $this->app['auth']->forgetGuards();

        $avatar = $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post(
                self::BASE . '/profile/avatar',
                [
                    'avatar' =>
                        \Illuminate\Http\UploadedFile::fake()
                            ->image('synthetic-avatar.png', 32, 32),
                ]
            )
            ->assertOk();

        $assertProfile(
            $avatar->json('data.customer')
        );

        $this->assertNotEmpty(
            $avatar->json('data.avatar_url')
        );

        $this->assertSame(
            $avatar->json('data.avatar_url'),
            $avatar->json('data.customer.avatar_url')
        );

        $this->assertStringNotContainsString(
            'SYNTHETIC-INTERNAL-STAFF-NOTE',
            $avatar->getContent()
        );

        // Internal notes must remain available to the
        // database and authorized staff functionality.
        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'notes' => 'SYNTHETIC-INTERNAL-STAFF-NOTE',
        ]);
    }

    public function test_customer_tracking_does_not_expose_internal_notes(): void
    {
        $customer = $this->makeCustomer('1001');
        $other = $this->makeCustomer('1002');

        $trackingNumber = 'PRIVACY-OWN-TRACKING';
        $otherTrackingNumber = 'PRIVACY-OTHER-TRACKING';

        $this->createIsolationPackage(
            $customer,
            $trackingNumber
        );

        $this->createIsolationPackage(
            $other,
            $otherTrackingNumber
        );

        $packageId = DB::table('packages')
            ->where('customer_id', $customer->customer_id)
            ->where('tracking_number', $trackingNumber)
            ->value('id');

        $otherPackageId = DB::table('packages')
            ->where('customer_id', $other->customer_id)
            ->where('tracking_number', $otherTrackingNumber)
            ->value('id');

        $this->assertNotNull($packageId);
        $this->assertNotNull($otherPackageId);

        DB::table('tracking_events')->insert([
            [
                'package_id' => $packageId,
                'tracking_number' => $trackingNumber,
                'status' => 'In Transit',
                'location' => 'Synthetic transit location',
                'warehouse' => 'Synthetic warehouse',
                'staff_name' => 'SYNTHETIC-PRIVATE-STAFF',
                'note' => 'SYNTHETIC-INTERNAL-PAYMENT-NOTE',
                'photo' => 'SYNTHETIC-PRIVATE-PHOTO',
                'event_at' => now()->subMinute(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'package_id' => $otherPackageId,
                'tracking_number' => $otherTrackingNumber,
                'status' => 'In Transit',
                'location' => 'SYNTHETIC-OTHER-LOCATION',
                'warehouse' => 'Synthetic warehouse',
                'staff_name' => 'SYNTHETIC-OTHER-STAFF',
                'note' => 'SYNTHETIC-OTHER-PRIVATE-NOTE',
                'photo' => null,
                'event_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $token = $this->token($customer);

        // Shipment details must retain the tracking event
        // without exposing internal free-text information.
        $detail = $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/' .
                $trackingNumber
            )
            ->assertOk()
            ->assertJsonPath(
                'data.tracking_number',
                $trackingNumber
            )
            ->assertJsonCount(
                1,
                'data.tracking_events'
            )
            ->assertJsonStructure([
                'data' => [
                    'tracking_events' => [
                        '*' => [
                            'status',
                            'location',
                            'warehouse',
                            'note',
                            'event_at',
                        ],
                    ],
                ],
            ])
            ->assertJsonPath(
                'data.tracking_events.0.status',
                'In Transit'
            )
            ->assertJsonPath(
                'data.tracking_events.0.note',
                null
            );

        $this->app['auth']->forgetGuards();

        // Both Flutter timeline aliases must be protected.
        $tracking = $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/' .
                $trackingNumber . '/tracking'
            )
            ->assertOk()
            ->assertJsonPath(
                'data.shipment.tracking_number',
                $trackingNumber
            )
            ->assertJsonPath(
                'data.current_description',
                'In Transit'
            )
            ->assertJsonCount(1, 'data.timeline')
            ->assertJsonCount(1, 'data.events')
            ->assertJsonStructure([
                'data' => [
                    'timeline' => [
                        '*' => [
                            'status',
                            'note',
                            'description',
                            'event_at',
                        ],
                    ],
                    'events' => [
                        '*' => [
                            'status',
                            'note',
                            'description',
                            'event_at',
                        ],
                    ],
                ],
            ]);

        foreach (['timeline', 'events'] as $key) {
            $tracking
                ->assertJsonPath(
                    "data.{$key}.0.status",
                    'In Transit'
                )
                ->assertJsonPath(
                    "data.{$key}.0.note",
                    null
                )
                ->assertJsonPath(
                    "data.{$key}.0.description",
                    'In Transit'
                );
        }

        foreach ([$detail, $tracking] as $response) {
            foreach ([
                'SYNTHETIC-INTERNAL-PAYMENT-NOTE',
                'SYNTHETIC-PRIVATE-STAFF',
                'SYNTHETIC-PRIVATE-PHOTO',
                'SYNTHETIC-OTHER-PRIVATE-NOTE',
                'SYNTHETIC-OTHER-LOCATION',
                'SYNTHETIC-OTHER-STAFF',
                $otherTrackingNumber,
            ] as $privateValue) {
                $this->assertStringNotContainsString(
                    $privateValue,
                    $response->getContent()
                );
            }
        }

        // The internal note must not be deleted.
        $this->assertDatabaseHas('tracking_events', [
            'package_id' => $packageId,
            'note' => 'SYNTHETIC-INTERNAL-PAYMENT-NOTE',
        ]);

        // Another customer's shipment remains inaccessible.
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/' .
                $otherTrackingNumber . '/tracking'
            )
            ->assertStatus(404);
    }

    public function test_package_image_upload_validates_image_content(): void
    {
        $customer = $this->makeCustomer('1001');

        $trackingNumber = 'SYNTHETIC-IMAGE-VALIDATION';

        $this->createIsolationPackage(
            $customer,
            $trackingNumber
        );

        $packageId = DB::table('packages')
            ->where('tracking_number', $trackingNumber)
            ->value('id');

        $this->assertNotNull($packageId);

        $token = $this->makeStaffToken();

        $endpoint = '/api/v1/packages/'
            . $packageId . '/images';

        // Reject non-image content.
        $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post($endpoint, [
                'images' => [
                    \Illuminate\Http\UploadedFile::fake()
                        ->create(
                            'synthetic.txt',
                            1,
                            'text/plain'
                        ),
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('images.0');

        $this->app['auth']->forgetGuards();

        // Reject an image exceeding the dimension limit.
        $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post($endpoint, [
                'images' => [
                    \Illuminate\Http\UploadedFile::fake()
                        ->image('too-wide.png', 6001, 1),
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('images.0');

        $this->app['auth']->forgetGuards();

        // Preserve successful normal image uploads.
        $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post($endpoint, [
                'images' => [
                    \Illuminate\Http\UploadedFile::fake()
                        ->image('synthetic-package.png', 64, 64),
                ],
            ])
            ->assertOk();

        $images = json_decode(
            DB::table('packages')
                ->where('id', $packageId)
                ->value('custom_images'),
            true
        );

        $this->assertIsArray($images);
        $this->assertCount(1, $images);

        $this->assertMatchesRegularExpression(
            '~\A/uploads/package-images/'
                . preg_quote((string) $packageId, '~')
                . '/[a-z0-9]{16}\.(?:jpg|jpeg|png|webp)\z~',
            $images[0]
        );

        $this->assertFileExists(
            public_path(ltrim($images[0], '/'))
        );
    }

    public function test_package_image_deletion_requires_canonical_path(): void
    {
        $customer = $this->makeCustomer('1001');

        $trackingNumber = 'SYNTHETIC-IMAGE-DELETION';

        $this->createIsolationPackage(
            $customer,
            $trackingNumber
        );

        $packageId = DB::table('packages')
            ->where('tracking_number', $trackingNumber)
            ->value('id');

        $this->assertNotNull($packageId);

        $token = $this->makeStaffToken();

        $endpoint = '/api/v1/packages/'
            . $packageId . '/images';

        $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post($endpoint, [
                'images' => [
                    \Illuminate\Http\UploadedFile::fake()
                        ->image('synthetic-package.png', 64, 64),
                ],
            ])
            ->assertOk();

        $images = json_decode(
            DB::table('packages')
                ->where('id', $packageId)
                ->value('custom_images'),
            true
        );

        $this->assertIsArray($images);
        $this->assertCount(1, $images);

        $validUrl = $images[0];

        $file = public_path(ltrim($validUrl, '/'));

        $this->assertFileExists($file);

        $invalidUrls = [
            'https://example.invalid' . $validUrl,
            '/uploads/package-images/'
                . ($packageId + 1000)
                . '/' . basename($validUrl),
            '/uploads/package-images/'
                . $packageId
                . '/nested/' . basename($validUrl),
        ];

        // Simulate malformed legacy or imported image references.
        // All paths use synthetic data in the isolated test database.
        DB::table('packages')
            ->where('id', $packageId)
            ->update([
                'custom_images' => json_encode(
                    array_merge([$validUrl], $invalidUrls)
                ),
            ]);

        foreach ($invalidUrls as $invalidUrl) {
            $this->app['auth']->forgetGuards();

            $this->withToken($token)
                ->postJson($endpoint . '/delete', [
                    'url' => $invalidUrl,
                ])
                ->assertStatus(404);

            // Rejecting the malformed reference must not
            // delete the legitimate package image.
            $this->assertFileExists($file);
        }

        // All rejected references must leave the database unchanged.
        $storedImages = json_decode(
            DB::table('packages')
                ->where('id', $packageId)
                ->value('custom_images'),
            true
        );

        $this->assertSame(
            array_merge([$validUrl], $invalidUrls),
            $storedImages
        );

        // A legitimate image must still be removable.
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson($endpoint . '/delete', [
                'url' => $validUrl,
            ])
            ->assertOk();

        $this->assertFileDoesNotExist($file);

        $remainingImages = json_decode(
            DB::table('packages')
                ->where('id', $packageId)
                ->value('custom_images'),
            true
        );

        $this->assertSame(
            $invalidUrls,
            $remainingImages
        );
    }

    public function test_customer_reactivation_revokes_legacy_tokens(): void
    {
        $customer = $this->makeCustomer('1001', 'Inactive');
        $other = $this->makeCustomer('1002');

        $oldToken = $this->token($customer);
        $otherToken = $this->token($other);

        $this->assertSame(1, $customer->tokens()->count());

        $this->withToken($oldToken)
            ->getJson(self::BASE . '/me')
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $staffToken = $this->makeStaffToken();

        // Supply the required profile field without changing its value.
        // Do not weaken the existing customer update validation.
        $this->withToken($staffToken)
            ->putJson(
                '/api/v1/customers/' . $customer->id,
                [
                    'full_name' => $customer->full_name,
                    'status' => 'Active',
                ]
            )
            ->assertOk();

        $this->assertSame('Active', $customer->fresh()->status);
        $this->assertSame(
            $customer->full_name,
            $customer->fresh()->full_name
        );

        $this->assertSame(0, $customer->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());

        // Old token must remain invalid after account reactivation.
        $this->app['auth']->forgetGuards();

        $this->withToken($oldToken)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);

        // Other customer tokens must remain valid.
        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $other->id);

        // Fresh login must work after reactivation.
        $this->app['auth']->forgetGuards();

        $this->flushHeaders();

        $response = $this->postJson(
            self::BASE . '/login',
            [
                'username' => $customer->username,
                'password' => self::PASSWORD,
            ]
        )->assertOk();

        $newToken = $response->json('data.token');

        $this->assertIsString($newToken);
        $this->assertNotEmpty($newToken);
        $this->assertNotSame($oldToken, $newToken);

        $this->app['auth']->forgetGuards();

        $this->withToken($newToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id);
    }

    public function test_customer_deletion_revokes_only_target_customer_tokens(): void
    {
        $customer = $this->makeCustomer('1001');
        $other = $this->makeCustomer('1002');

        $firstToken = $this->token($customer);
        $secondToken = $this->token($customer);
        $otherToken = $this->token($other);

        $this->assertSame(2, $customer->tokens()->count());

        $staffToken = $this->makeStaffToken();

        $this->withToken($staffToken)
            ->deleteJson('/api/v1/customers/' . $customer->id)
            ->assertOk();

        $this->assertDatabaseMissing('customers', [
            'id' => $customer->id,
        ]);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_type' => $customer->getMorphClass(),
            'tokenable_id' => $customer->id,
        ]);

        foreach ([$firstToken, $secondToken] as $token) {
            $this->app['auth']->forgetGuards();

            $this->withToken($token)
                ->getJson(self::BASE . '/me')
                ->assertStatus(401);
        }

        $this->assertSame(1, $other->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $other->id);

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_blocked_customer_deletion_preserves_account_and_tokens(): void
    {
        $customer = $this->makeCustomer('1001');
        $customerToken = $this->token($customer);

        $this->createIsolationPackage(
            $customer,
            'SYNTHETIC-BLOCKED-DELETION'
        );

        $staffToken = $this->makeStaffToken();

        $this->withToken($staffToken)
            ->deleteJson('/api/v1/customers/' . $customer->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
        ]);

        $this->assertDatabaseHas('packages', [
            'customer_id' => $customer->customer_id,
            'tracking_number' => 'SYNTHETIC-BLOCKED-DELETION',
        ]);

        $this->assertSame(1, $customer->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($customerToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id);
    }

    public function test_customer_login_rejects_malformed_password_hashes(): void
    {
        config([
            'hashing.driver' => 'bcrypt',
            'hashing.bcrypt.verify' => true,
        ]);

        $invalidHashes = [
            self::PASSWORD,
            hash('sha256', self::PASSWORD),
            '$2y$12$invalid-bcrypt-hash',
        ];

        $customer = $this->makeCustomer('1001');

        foreach ($invalidHashes as $storedHash) {
            $customer->forceFill([
                'password' => $storedHash,
            ])->save();

            $this->assertSame(
                $storedHash,
                $customer->fresh()->password
            );

            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            $this->postJson(
                self::BASE . '/login',
                [
                    'username' => $customer->username,
                    'password' => self::PASSWORD,
                ]
            )
                ->assertStatus(401)
                ->assertJsonPath('success', false)
                ->assertJsonPath('message', 'Invalid credentials')
                ->assertJsonMissingPath('data.token')
                ->assertDontSee($storedHash, false);

            $this->assertSame(
                0,
                $customer->tokens()->count()
            );

            $this->assertSame(
                $storedHash,
                $customer->fresh()->password
            );
        }
    }

    public function test_password_byte_limit_customer_creation(): void
    {
        $staffToken = $this->makeStaffToken();

        \Illuminate\Support\Facades\DB::table('customer_id_prefixes')
            ->insertOrIgnore([
                'prefix' => 'HFL',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $payload = [
            'customer_id' => 'HFL99001',
            'full_name' => 'Synthetic Password Limit Customer',
            'status' => 'Active',
        ];

        $invalidPasswords = [
            str_repeat('A', 73),
            str_repeat("\u{1780}", 25),
            "Synthetic\0Password",
        ];

        foreach ($invalidPasswords as $password) {
            $this->app['auth']->forgetGuards();

            $this->withToken($staffToken)
                ->postJson(
                    '/api/v1/customers',
                    array_merge($payload, ['password' => $password])
                )
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');

            $this->assertDatabaseMissing('customers', [
                'customer_id' => 'HFL99001',
            ]);
        }

        // Twenty-four Khmer characters occupy exactly 72 UTF-8 bytes.
        $valid = str_repeat("\u{1780}", 24);

        $this->assertSame(72, strlen($valid));

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->postJson(
                '/api/v1/customers',
                array_merge($payload, ['password' => $valid])
            )
            ->assertOk();

        $customer = \App\Models\Customer::where(
            'customer_id',
            'HFL99001'
        )->firstOrFail();

        $this->assertTrue(
            \Illuminate\Support\Facades\Hash::check(
                $valid,
                $customer->password
            )
        );
    }

    public function test_password_byte_limit_customer_update(): void
    {
        $customer = $this->makeCustomer('1001');

        $this->token($customer);

        $staffToken = $this->makeStaffToken();

        $originalHash = $customer->password;

        $endpoint = '/api/v1/customers/' . $customer->id;

        foreach ([
            str_repeat('A', 73),
            str_repeat("\u{1780}", 25),
            "Synthetic\0Password",
        ] as $password) {
            $this->app['auth']->forgetGuards();

            $this->withToken($staffToken)
                ->putJson($endpoint, [
                    'full_name' => $customer->full_name,
                    'password' => $password,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');

            $this->assertSame(
                $originalHash,
                $customer->fresh()->password
            );

            $this->assertSame(1, $customer->tokens()->count());
        }

        // A null password must preserve the current credentials.
        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->putJson($endpoint, [
                'full_name' => $customer->full_name,
                'password' => null,
            ])
            ->assertOk();

        $this->assertSame(
            $originalHash,
            $customer->fresh()->password
        );

        $this->assertSame(1, $customer->tokens()->count());

        $valid = str_repeat('B', 72);

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->putJson($endpoint, [
                'full_name' => $customer->full_name,
                'password' => $valid,
            ])
            ->assertOk();

        $this->assertTrue(
            \Illuminate\Support\Facades\Hash::check(
                $valid,
                $customer->fresh()->password
            )
        );

        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_mock_cleanup_security_rejects_unsafe_environments(): void
    {
        $customer = $this->makeCustomer('1001');
        $this->token($customer);

        $originalEnvironment = app()->environment();

        try {
            foreach (['production', 'staging'] as $environment) {
                app()->instance('env', $environment);

                $this->artisan('china:mock-clean', [
                    '--force' => true,
                ])
                    ->expectsOutput('Mock cleanup is allowed only in local or testing environments.')
                    ->assertExitCode(1);

                $this->artisan('mock:clean-china', [
                    '--execute' => true,
                ])
                    ->expectsOutput('Mock cleanup is allowed only in local or testing environments.')
                    ->assertExitCode(1);
            }
        } finally {
            app()->instance('env', $originalEnvironment);
        }

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
        ]);

        $this->assertSame(1, $customer->tokens()->count());
    }

    public function test_mock_cleanup_security_preserves_database_name_guard(): void
    {
        $this->assertSame(
            ':memory:',
            \Illuminate\Support\Facades\DB::connection()->getDatabaseName()
        );

        $this->artisan('mock:clean-china', [
            '--execute' => true,
        ])
            ->expectsOutput('Stopped: Laravel is not connected to hfl_logistics_clean.')
            ->assertExitCode(1);
    }

    public function test_mock_cleanup_security_revokes_only_deleted_customer_tokens(): void
    {
        $target = $this->makeCustomer('1001');

        $target->update([
            'customer_id' => 'HFL00199001',
            'customer_code' => 'HFL00199001',
            'full_name' => 'Fake Customer Synthetic Cleanup',
        ]);

        $this->token($target);
        $this->token($target);

        $normal = $this->makeCustomer('1002');
        $normalToken = $this->token($normal);

        $staffToken = $this->makeStaffToken();

        $this->assertSame(2, $target->tokens()->count());

        $this->artisan('china:mock-clean', [
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertDatabaseMissing('customers', [
            'id' => $target->id,
        ]);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_type' => $target->getMorphClass(),
            'tokenable_id' => $target->id,
        ]);

        $this->assertDatabaseHas('customers', [
            'id' => $normal->id,
        ]);

        $this->assertSame(1, $normal->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($normalToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $normal->id);

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_mock_cleanup_security_preserves_customer_with_packages(): void
    {
        $customer = $this->makeCustomer('1001');

        $customer->update([
            'customer_id' => 'HFL00199002',
            'customer_code' => 'HFL00199002',
            'full_name' => 'Fake Customer Protected Package',
        ]);

        $token = $this->token($customer);

        $this->createIsolationPackage(
            $customer,
            'SYNTHETIC-CLEANUP-PROTECTED'
        );

        $this->artisan('china:mock-clean', [
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
        ]);

        $this->assertDatabaseHas('packages', [
            'customer_id' => $customer->customer_id,
            'tracking_number' => 'SYNTHETIC-CLEANUP-PROTECTED',
        ]);

        $this->assertSame(1, $customer->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertOk();
    }

    public function test_customer_username_change_revokes_tokens(): void
    {
        $customer = $this->makeCustomer('1001');
        $other = $this->makeCustomer('1002');

        $oldUsername = $customer->username;
        $newUsername = 'synthetic-renamed-1001';

        $firstToken = $this->token($customer);
        $secondToken = $this->token($customer);
        $otherToken = $this->token($other);
        $staffToken = $this->makeStaffToken();

        $originalHash = $customer->password;

        $endpoint = '/api/v1/customers/' . $customer->id;

        // A rejected identity change must preserve existing sessions.
        $this->withToken($staffToken)
            ->putJson($endpoint, [
                'full_name' => $customer->full_name,
                'status' => 'Active',
                'username' => $other->username,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');

        $this->assertSame(
            $oldUsername,
            $customer->fresh()->username
        );

        $this->assertSame(2, $customer->tokens()->count());

        // A successful username change must revoke both old tokens.
        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->putJson($endpoint, [
                'full_name' => $customer->full_name,
                'status' => 'Active',
                'username' => $newUsername,
            ])
            ->assertOk();

        $this->assertSame(
            $newUsername,
            $customer->fresh()->username
        );

        $this->assertSame(
            $originalHash,
            $customer->fresh()->password
        );

        $this->assertSame(
            $customer->customer_id,
            $customer->fresh()->customer_id
        );

        $this->assertSame(0, $customer->tokens()->count());

        foreach ([$firstToken, $secondToken] as $token) {
            $this->app['auth']->forgetGuards();

            $this->withToken($token)
                ->getJson(self::BASE . '/me')
                ->assertStatus(401);
        }

        // Unrelated customer and staff sessions remain valid.
        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $other->id);

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // Old username must no longer authenticate.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->postJson(self::BASE . '/login', [
            'username' => $oldUsername,
            'password' => self::PASSWORD,
        ])->assertStatus(401);

        // The new username can establish a fresh session.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $response = $this->postJson(self::BASE . '/login', [
            'username' => $newUsername,
            'password' => self::PASSWORD,
        ])->assertOk();

        $newToken = $response->json('data.token');

        $this->assertIsString($newToken);
        $this->assertNotEmpty($newToken);
        $this->assertNotSame($firstToken, $newToken);
        $this->assertNotSame($secondToken, $newToken);

        $this->app['auth']->forgetGuards();

        $this->withToken($newToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonPath('data.username', $newUsername);

        $this->assertSame(1, $customer->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_login_rate_limit_is_enforced(): void
    {
        $customer = $this->makeCustomer();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::BASE . '/login', [
                'username' => $customer->username,
                'password' => 'incorrect-synthetic-password',
            ])->assertStatus(401);
        }

        $this->login($customer)->assertStatus(429);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
