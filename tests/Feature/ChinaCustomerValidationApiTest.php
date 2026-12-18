<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ChinaCustomerValidationApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT =
        '/api/partner/china/customers/validate';

    protected function setUp(): void
    {
        parent::setUp();

        config(['china_customer_sync.enabled' => false]);

        Http::fake();
        Http::preventStrayRequests();

        DB::table('customer_id_prefixes')->insertOrIgnore([
            'prefix' => 'HFL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function token(
        array $abilities = ['china:customers:validate'],
        string $role = 'china_customer_api',
        bool $active = true
    ): string {
        return User::create([
            'name' => 'Synthetic Partner',
            'email' => uniqid('validation-').'@example.com',
            'password' => bcrypt('synthetic-password'),
            'role' => $role,
            'permissions' => [],
            'is_active' => $active,
        ])->createToken('validation-test', $abilities)
            ->plainTextToken;
    }

    private function customer(array $attributes = []): Customer
    {
        return Customer::create(array_merge([
            'customer_id' => 'HFL9999',
            'customer_code' => 'HFL9999',
            'full_name' => 'Synthetic Private Customer',
            'phone' => '000000000',
            'email' => 'synthetic@example.com',
            'status' => 'Active',
        ], $attributes));
    }

    private function payload(): array
    {
        return [
            'customer_id' => 'HFL9999',
            'shipping_mark' => 'HFL9999',
        ];
    }

    public function test_valid_customer(): void
    {
        $this->customer();

        $this->withToken($this->token())
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertOk()
            ->assertExactJson(['valid' => true]);

        Http::assertNothingSent();
    }

    public function test_unknown_customer(): void
    {
        $this->withToken($this->token())
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertOk()
            ->assertExactJson(['valid' => false]);
    }

    public function test_inactive_customer(): void
    {
        $this->customer(['status' => 'Inactive']);

        $this->withToken($this->token())
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertOk()
            ->assertExactJson(['valid' => false]);
    }

    public function test_wrong_shipping_mark(): void
    {
        $this->customer();

        $this->withToken($this->token())
            ->postJson(self::ENDPOINT, [
                'customer_id' => 'HFL9999',
                'shipping_mark' => 'HFL9998',
            ])
            ->assertOk()
            ->assertExactJson(['valid' => false]);
    }

    public function test_missing_customer_code(): void
    {
        $this->customer(['customer_code' => null]);

        $this->withToken($this->token())
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertOk()
            ->assertExactJson(['valid' => false]);
    }

    public function test_invalid_format(): void
    {
        $this->withToken($this->token())
            ->postJson(self::ENDPOINT, [
                'customer_id' => ['HFL9999'],
            ])->assertStatus(422);
    }

    public function test_anonymous_request(): void
    {
        $this->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(401);
    }

    public function test_invalid_token(): void
    {
        $this->withToken('invalid-synthetic-token')
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(401);
    }

    public function test_export_token_cannot_validate(): void
    {
        $this->withToken($this->token(['china:customers:read']))
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(403);
    }

    public function test_validation_token_cannot_export(): void
    {
        $this->withToken($this->token())
            ->getJson('/api/partner/china/customer-codes')
            ->assertStatus(403);
    }

    public function test_validation_token_cannot_access_customers(): void
    {
        $this->withToken($this->token())
            ->getJson('/api/v1/customers')
            ->assertStatus(403);
    }

    public function test_validation_token_cannot_modify_customers(): void
    {
        $this->withToken($this->token())
            ->postJson('/api/v1/customers', [])
            ->assertStatus(403);
    }

    public function test_validation_token_cannot_access_finance(): void
    {
        $this->withToken($this->token())
            ->getJson('/api/v1/finance/customers/HFL9999/statement')
            ->assertStatus(403);
    }

    public function test_wildcard_token_is_rejected(): void
    {
        $this->withToken($this->token(['*']))
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(403);
    }

    public function test_combined_scopes_are_rejected(): void
    {
        $this->withToken($this->token([
            'china:customers:read',
            'china:customers:validate',
        ]))->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(403);
    }

    public function test_staff_token_is_rejected(): void
    {
        $this->withToken($this->token(
            ['china:customers:validate'],
            'Sales'
        ))->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(403);
    }

    public function test_inactive_partner_is_rejected(): void
    {
        $this->withToken($this->token(
            ['china:customers:validate'],
            'china_customer_api',
            false
        ))->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(403);
    }

    public function test_customer_account_token_is_rejected(): void
    {
        $customer = $this->customer();

        $token = $customer->createToken(
            'synthetic-customer',
            ['china:customers:validate']
        )->plainTextToken;

        $this->withToken($token)
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(403);
    }

    public function test_wrong_http_method_is_rejected(): void
    {
        $this->withToken($this->token())
            ->getJson(self::ENDPOINT)
            ->assertStatus(403);
    }

    public function test_response_is_not_cacheable(): void
    {
        $this->customer();

        $response = $this->withToken($this->token())
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertOk();

        $cache = $response->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
    }

    public function test_rate_limit(): void
    {
        $this->customer();
        $this->withToken($this->token());

        for ($i = 0; $i < 20; $i++) {
            $this->postJson(self::ENDPOINT, $this->payload())
                ->assertOk();
        }

        $this->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(429);
    }

    public function test_partner_cannot_use_staff_login(): void
    {
        $user = User::create([
            'name' => 'Synthetic Partner',
            'email' => 'partner-login@example.com',
            'password' => bcrypt('synthetic-password'),
            'role' => 'china_customer_api',
            'permissions' => [],
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'partner-login@example.com',
            'password' => 'synthetic-password',
        ])->assertStatus(401);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_normal_staff_can_still_login(): void
    {
        $user = User::create([
            'name' => 'Synthetic Staff',
            'email' => 'staff-login@example.com',
            'password' => bcrypt('synthetic-password'),
            'role' => 'Sales',
            'permissions' => [],
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'staff-login@example.com',
            'password' => 'synthetic-password',
        ])->assertOk()
            ->assertJsonStructure([
                'data' => ['token', 'user'],
            ]);

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_partner_wildcard_token_cannot_access_staff_api(): void
    {
        $this->withToken($this->token(['*']))
            ->getJson('/api/v1/customers')
            ->assertStatus(403);
    }

    public function test_partner_cannot_use_session_for_validation(): void
    {
        $user = User::create([
            'name' => 'Synthetic Session Partner',
            'email' => 'partner-session@example.com',
            'password' => bcrypt('synthetic-password'),
            'role' => 'china_customer_api',
            'permissions' => [],
            'is_active' => true,
        ]);

        $this->actingAs($user, 'web')
            ->postJson(self::ENDPOINT, $this->payload())
            ->assertStatus(403);
    }

}
