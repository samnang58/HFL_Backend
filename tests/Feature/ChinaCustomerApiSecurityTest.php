<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChinaCustomerApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/partner/china/customer-codes';

    private function makeUser(
        string $role = 'china_customer_api',
        bool $active = true
    ): User {
        return User::create([
            'name' => 'Synthetic API Test User',
            'email' => uniqid('china-api-test-') . '@example.com',
            'password' => bcrypt('synthetic-test-password'),
            'role' => $role,
            'permissions' => [],
            'is_active' => $active,
        ]);
    }

    private function token(
        string $role = 'china_customer_api',
        bool $active = true,
        array $abilities = ['china:customers:read']
    ): string {
        return $this->makeUser($role, $active)
            ->createToken('security-test', $abilities)
            ->plainTextToken;
    }

    private function registerPrefix(): void
    {
        DB::table('customer_id_prefixes')->insertOrIgnore([
            'prefix' => 'HFL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeCustomer(string $code): Customer
    {
        return Customer::create([
            'customer_id' => 'LEGACY-' . uniqid(),
            'customer_code' => $code,
            'full_name' => 'Synthetic Private Name',
            'phone' => '000000000',
            'email' => 'synthetic@example.com',
            'status' => 'Active',
        ]);
    }

    public function test_anonymous_request_is_rejected(): void
    {
        $this->getJson(self::ENDPOINT)
            ->assertStatus(401);
    }

    public function test_invalid_token_is_rejected(): void
    {
        $this->withToken('invalid-synthetic-token')
            ->getJson(self::ENDPOINT)
            ->assertStatus(401);
    }

    public function test_wrong_token_scope_is_rejected(): void
    {
        $token = $this->token(
            'china_customer_api',
            true,
            ['customers:read']
        );

        $this->withToken($token)
            ->getJson(self::ENDPOINT)
            ->assertStatus(403);
    }

    public function test_wildcard_token_is_rejected(): void
    {
        $token = $this->token(
            'china_customer_api',
            true,
            ['*']
        );

        $this->withToken($token)
            ->getJson(self::ENDPOINT)
            ->assertStatus(403);
    }

    public function test_staff_account_is_rejected(): void
    {
        $this->withToken($this->token('Sales'))
            ->getJson(self::ENDPOINT)
            ->assertStatus(403);
    }

    public function test_super_admin_token_is_rejected(): void
    {
        $this->withToken($this->token('Super Admin'))
            ->getJson(self::ENDPOINT)
            ->assertStatus(403);
    }

    public function test_inactive_partner_is_rejected(): void
    {
        $this->withToken(
            $this->token('china_customer_api', false)
        )->getJson(self::ENDPOINT)
            ->assertStatus(403);
    }

    public function test_customer_account_is_rejected(): void
    {
        $customer = $this->makeCustomer('HFL9001');

        $token = $customer
            ->createToken(
                'customer-test',
                ['china:customers:read']
            )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::ENDPOINT)
            ->assertStatus(403);
    }

    public function test_authorized_partner_receives_only_customer_codes(): void
    {
        $this->registerPrefix();

        $this->makeCustomer('HFL9001');
        $this->makeCustomer('HFL9002');

        $this->withToken($this->token())
            ->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertExactJson([
                'version' => 1,
                'total' => 2,
                'customers' => [
                    ['customer_code' => 'HFL9001'],
                    ['customer_code' => 'HFL9002'],
                ],
            ]);
    }

    public function test_invalid_customer_code_fails_closed(): void
    {
        $this->registerPrefix();
        $this->makeCustomer('HFL-INVALID');

        $this->withToken($this->token())
            ->getJson(self::ENDPOINT)
            ->assertStatus(503)
            ->assertExactJson([
                'message' => 'Customer code verification failed',
            ]);
    }

    public function test_unregistered_prefix_fails_closed(): void
    {
        $this->registerPrefix();
        $this->makeCustomer('ZZZ9001');

        $this->withToken($this->token())
            ->getJson(self::ENDPOINT)
            ->assertStatus(503);
    }

    public function test_export_limit_fails_closed(): void
    {
        $this->registerPrefix();

        for ($i = 1; $i <= 1001; $i++) {
            $this->makeCustomer('HFL' . $i);
        }

        $this->withToken($this->token())
            ->getJson(self::ENDPOINT)
            ->assertStatus(503)
            ->assertExactJson([
                'message' => 'Export limit exceeded',
            ]);
    }

    public function test_response_cannot_be_cached_publicly(): void
    {
        $response = $this->withToken($this->token())
            ->getJson(self::ENDPOINT)
            ->assertOk();

        $header = $response->headers->get('Cache-Control');

        $this->assertStringContainsString('private', $header);
        $this->assertStringContainsString('no-store', $header);
    }

    public function test_partner_token_cannot_access_staff_api(): void
    {
        $this->withToken($this->token())
            ->getJson('/api/v1/customers')
            ->assertStatus(403);
    }

    public function test_partner_token_cannot_access_finance_api(): void
    {
        $this->withToken($this->token())
            ->getJson('/api/v1/finance/customers/TEST001/statement')
            ->assertStatus(403);
    }

    public function test_partner_token_cannot_create_customers(): void
    {
        $this->withToken($this->token())
            ->postJson('/api/v1/customers', [])
            ->assertStatus(403);
    }

    public function test_partner_rate_limit_is_enforced(): void
    {
        $token = $this->token();

        for ($i = 0; $i < 20; $i++) {
            $this->withToken($token)
                ->getJson(self::ENDPOINT)
                ->assertOk();
        }

        $this->withToken($token)
            ->getJson(self::ENDPOINT)
            ->assertStatus(429);
    }

}
