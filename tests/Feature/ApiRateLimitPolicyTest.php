<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Tests\TestCase;

class ApiRateLimitPolicyTest extends TestCase
{

    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function makeLimitCustomer(string $suffix)
    {
        return \App\Models\Customer::create([
            'customer_id' => 'HFL' . $suffix,
            'customer_code' => 'HFL' . $suffix,
            'username' => 'synthetic-upload-' . $suffix,
            'full_name' => 'Synthetic Limit Customer',
            'status' => 'Active',
        ]);
    }

    private function makeLimitStaff(
        string $suffix,
        string $role = 'Super Admin'
    ) {
        return \App\Models\User::create([
            'name' => 'Synthetic Limit Staff',
            'email' => 'synthetic-' . $suffix . '@example.test',
            'password' => \Illuminate\Support\Facades\Hash::make(
                'Synthetic-Reset-Password-2026'
            ),
            'role' => $role,
            'permissions' => [],
            'is_active' => true,
        ]);
    }

    private function freshTokenRequest(string $token): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withToken($token);
    }

    public function test_sensitive_operation_rate_limit_policies(): void
    {
        $policies = [
            ['POST', '/packages/sync-china', 'hfl-china-sync', 3, 'permission:packages.manage'],
            ['GET', '/china-sync/preview', 'hfl-china-preview', 10, 'permission:china_sync.view'],
            ['POST', '/users/1/reset-password', 'hfl-password-reset', 5, 'super-admin'],
            ['POST', '/customer/profile/avatar', 'hfl-customer-avatar', 10, 'customer-account'],
            ['POST', '/packages/1/images', 'hfl-package-upload', 15, 'permission:packages.manage'],
            ['POST', '/billing/settings/aba-khqr', 'hfl-khqr-upload', 5, 'permission:billing.settings'],
            ['GET', '/finance/closings/export', 'hfl-finance-export', 10, 'permission:finance.view'],
            ['POST', '/finance/closings', 'hfl-finance-closing', 10, 'permission:finance.close'],
            ['POST', '/finance/closings/1/reopen', 'hfl-finance-closing', 10, 'permission:finance.reopen'],
            ['POST', '/invoices/1/void', 'hfl-invoice-void', 10, 'permission:invoice.create'],
            ['POST', '/payments', 'hfl-payment-create', 30, 'permission:payment.create'],
        ];

        $staff = $this->makeLimitStaff('policy');
        $customer = $this->makeLimitCustomer('99070');

        foreach (
            $policies as [$method, $uri, $name, $max, $permission]
        ) {
            $request = Request::create('/api/v1' . $uri, $method);

            $route = app('router')->getRoutes()->match($request);
            $middleware = $route->gatherMiddleware();

            $this->assertContains('throttle:' . $name, $middleware);
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains($permission, $middleware);

            $isCustomer = $permission === 'customer-account';

            $this->assertContains(
                $isCustomer ? 'customer-account' : 'active-staff',
                $middleware
            );

            $actor = $isCustomer ? $customer : $staff;

            $request->setUserResolver(
                static fn () => $actor
            );

            $limiter =
                \Illuminate\Support\Facades\RateLimiter::limiter(
                    $name
                );

            $this->assertIsCallable($limiter);

            $limits = $limiter($request);

            $this->assertCount(1, $limits);
            $this->assertSame($max, $limits[0]->maxAttempts);
        }
    }

    public function test_customer_upload_quota_is_per_account_not_token(): void
    {
        $first = $this->makeLimitCustomer('99071');
        $second = $this->makeLimitCustomer('99072');

        $token = $first->createToken('synthetic-one')->plainTextToken;
        $rotated = $first->createToken('synthetic-two')->plainTextToken;
        $other = $second->createToken('synthetic-other')->plainTextToken;

        $uri = '/api/v1/customer/profile/avatar';
        $before = $first->getRawOriginal('avatar_url');

        for ($i = 0; $i < 10; $i++) {
            $this->freshTokenRequest($token);
            $this->postJson($uri, [])
                ->assertUnprocessable();
        }

        $this->freshTokenRequest($rotated);
        $this->postJson($uri, [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->freshTokenRequest($other);
        $this->postJson($uri, [])
            ->assertUnprocessable();

        $this->assertSame(
            $before,
            $first->fresh()->getRawOriginal('avatar_url')
        );
    }

    public function test_password_reset_rate_limit_preserves_target_account(): void
    {
        $admin = $this->makeLimitStaff('admin-one');
        $otherAdmin = $this->makeLimitStaff('admin-two');
        $target = $this->makeLimitStaff('target', 'Sales');

        $token = $admin->createToken('synthetic-one')->plainTextToken;
        $rotated = $admin->createToken('synthetic-two')->plainTextToken;
        $other = $otherAdmin->createToken('synthetic-other')->plainTextToken;

        $target->createToken('synthetic-existing-session');

        $hashBefore = $target->password;
        $tokensBefore = $target->tokens()->count();

        $uri = '/api/v1/users/' . $target->id . '/reset-password';

        for ($i = 0; $i < 5; $i++) {
            $this->freshTokenRequest($token);
            $this->postJson($uri, [])
                ->assertUnprocessable();
        }

        $this->freshTokenRequest($rotated);
        $this->postJson($uri, [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->freshTokenRequest($other);
        $this->postJson($uri, [])
            ->assertUnprocessable();

        $this->assertSame($hashBefore, $target->fresh()->password);
        $this->assertSame($tokensBefore, $target->tokens()->count());
    }

    public function test_sensitive_limiters_reject_wrong_account_types(): void
    {
        $staff = $this->makeLimitStaff('wrong-type');
        $customer = $this->makeLimitCustomer('99073');

        $staffToken = $staff
            ->createToken('synthetic-staff')
            ->plainTextToken;

        $customerToken = $customer
            ->createToken('synthetic-customer')
            ->plainTextToken;

        $this->freshTokenRequest($staffToken);

        $this->postJson('/api/v1/customer/profile/avatar', [])
            ->assertForbidden();

        foreach ([
            ['POST', '/api/v1/users/1/reset-password'],
            ['POST', '/api/v1/packages/sync-china'],
            ['GET', '/api/v1/china-sync/preview'],
            ['POST', '/api/v1/packages/1/images'],
            ['POST', '/api/v1/billing/settings/aba-khqr'],
            ['GET', '/api/v1/finance/closings/export'],
            ['POST', '/api/v1/finance/closings'],
            ['POST', '/api/v1/finance/closings/1/reopen'],
            ['POST', '/api/v1/invoices/1/void'],
            ['POST', '/api/v1/payments'],
        ] as [$method, $uri]) {
            $this->freshTokenRequest($customerToken);

            $this->json($method, $uri, [])
                ->assertForbidden();
        }
    }


    public function test_remaining_authenticated_throttles_reject_customers(): void
    {
        $customer = $this->makeLimitCustomer('99074');

        $token = $customer
            ->createToken('synthetic-throttle-test')
            ->plainTextToken;

        $endpoints = [
            ['POST', '/api/v1/telegram/admin/link-code'],
            ['POST', '/api/v1/auth/me/avatar'],
            ['POST', '/api/v1/users/1/avatar'],
            ['POST', '/api/v1/customer-id-prefixes'],
            ['GET', '/api/partner/china/customer-codes'],
            ['POST', '/api/partner/china/customers/validate'],
        ];

        foreach ($endpoints as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            $this->json($method, $uri, [])
                ->assertUnauthorized();

            $this->freshTokenRequest($token);

            $this->json($method, $uri, [])
                ->assertForbidden();
        }
    }

    public function test_remaining_named_limiters_use_account_identity(): void
    {
        $staff = $this->makeLimitStaff('existing-policy-one');
        $other = $this->makeLimitStaff('existing-policy-two');

        $partner = $this->makeLimitStaff(
            'existing-policy-partner',
            'china_customer_api'
        );

        $keys = [];

        foreach ([
            ['hfl-telegram-admin-link', 5, $staff],
            ['hfl-staff-avatar', 15, $staff],
            ['hfl-customer-prefix', 10, $staff],
            ['hfl-china-partner', 20, $partner],
        ] as [$name, $max, $actor]) {
            $limiter =
                \Illuminate\Support\Facades\RateLimiter::limiter($name);

            $this->assertIsCallable($limiter);

            $request = Request::create('/synthetic', 'POST');
            $request->setUserResolver(static fn () => $actor);

            $limits = $limiter($request);

            $this->assertCount(1, $limits);
            $this->assertSame($max, $limits[0]->maxAttempts);

            $key = $limits[0]->key;

            $this->assertMatchesRegularExpression(
                '/\A(?:staff|partner):[a-f0-9]{64}\z/',
                $key
            );

            $request->headers->set(
                'Authorization',
                'Bearer synthetic-rotated-token'
            );

            $this->assertSame(
                $key,
                $limiter($request)[0]->key
            );

            $request->setUserResolver(static fn () => $other);

            $this->assertNotSame(
                $key,
                $limiter($request)[0]->key
            );

            $keys[] = $key;
        }

        $this->assertCount(4, array_unique($keys));
    }

    public function test_existing_rate_limit_buckets_are_explicit(): void
    {
        $policies = [
            [
                'POST',
                '/api/v1/telegram/webhook',
                'throttle:60,1,hfl-telegram-webhook',
            ],
            [
                'POST',
                '/api/v1/telegram/admin/link-code',
                'throttle:hfl-telegram-admin-link',
            ],
            [
                'POST',
                '/api/v1/auth/me/avatar',
                'throttle:hfl-staff-avatar',
            ],
            [
                'POST',
                '/api/v1/users/1/avatar',
                'throttle:hfl-staff-avatar',
            ],
            [
                'POST',
                '/api/v1/customer-id-prefixes',
                'throttle:hfl-customer-prefix',
            ],
            [
                'GET',
                '/api/partner/china/customer-codes',
                'throttle:hfl-china-partner',
            ],
            [
                'POST',
                '/api/partner/china/customers/validate',
                'throttle:hfl-china-partner',
            ],
            [
                'POST',
                '/api/v1/auth/login',
                'throttle:hfl-staff-login',
            ],
            [
                'POST',
                '/api/v1/customer/login',
                'throttle:hfl-customer-login',
            ],
            [
                'POST',
                '/api/v1/mock-china/WayBill/QueryWayBillSpeed',
                'throttle:60,1,hfl-mock-waybill',
            ],
            [
                'GET',
                '/api/v1/mock-china/image/1.svg',
                'throttle:120,1,hfl-mock-image',
            ],
        ];

        foreach ($policies as [$method, $uri, $expected]) {
            $route = app('router')->getRoutes()->match(
                Request::create($uri, $method)
            );

            $this->assertContains(
                $expected,
                $route->gatherMiddleware(),
                $method . ' ' . $uri
            );
        }
    }
}
