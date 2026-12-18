<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginRateLimitSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = '/api/v1/auth/login';

    private const CUSTOMER = '/api/v1/customer/login';

    private const PASSWORD = 'synthetic-invalid-password';

    public function test_login_isolation_rejects_untrusted_forwarded_ip_headers(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.20',
        ]);

        foreach ([
            [self::STAFF, [
                'login' => 'synthetic-proxy@example.test',
                'password' => self::PASSWORD,
            ]],
            [self::CUSTOMER, [
                'username' => 'synthetic-proxy-customer',
                'password' => self::PASSWORD,
            ]],
        ] as [$endpoint, $payload]) {
            for ($i = 1; $i <= 5; $i++) {
                $this->postJson($endpoint, $payload, [
                    'X-Forwarded-For' => "198.51.100.{$i}",
                    'X-Real-IP' => "198.51.100.{$i}",
                ])->assertUnauthorized();
            }

            $this->postJson($endpoint, $payload, [
                'X-Forwarded-For' => '203.0.113.50',
                'X-Real-IP' => '203.0.113.50',
            ])
                ->assertStatus(429)
                ->assertHeader('Retry-After');
        }
    }

    public function test_login_isolation_counts_successful_logins(): void
    {
        $password = 'Synthetic-Isolated-Password-2026';

        $staff = \App\Models\User::create([
            'name' => 'Synthetic Rate Limit Staff',
            'email' => 'synthetic-success@example.test',
            'password' => \Illuminate\Support\Facades\Hash::make($password),
            'role' => 'Sales',
            'permissions' => [],
            'is_active' => true,
        ]);

        $customer = \App\Models\Customer::create([
            'customer_id' => 'HFL99007',
            'customer_code' => 'HFL99007',
            'username' => 'synthetic-success-customer',
            'full_name' => 'Synthetic Rate Limit Customer',
            'password' => \Illuminate\Support\Facades\Hash::make($password),
            'status' => 'Active',
        ]);

        foreach ([
            [
                self::STAFF,
                [
                    'login' => $staff->email,
                    'password' => $password,
                ],
                $staff,
            ],
            [
                self::CUSTOMER,
                [
                    'username' => $customer->username,
                    'password' => $password,
                ],
                $customer,
            ],
        ] as [$endpoint, $payload, $account]) {
            $before = $account->tokens()->count();

            for ($i = 0; $i < 5; $i++) {
                $this->app['auth']->forgetGuards();
                $this->flushHeaders();

                $this->postJson($endpoint, $payload)
                    ->assertOk()
                    ->assertJsonPath('success', true);
            }

            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            $this->postJson($endpoint, $payload)
                ->assertStatus(429)
                ->assertHeader('Retry-After')
                ->assertJsonMissingPath('data.token');

            $this->assertSame(
                $before + 5,
                $account->tokens()->count()
            );
        }
    }

    public function test_login_isolation_protects_limiter_keys(): void
    {
        $identifier = 'synthetic-private@example.test';
        $password = 'Synthetic-Password-Never-In-Key';
        $ip = '192.0.2.30';

        $request = \Illuminate\Http\Request::create(
            self::STAFF,
            'POST',
            [
                'login' => $identifier,
                'password' => $password,
            ],
            [],
            [],
            ['REMOTE_ADDR' => $ip]
        );

        $staffLimiter =
            \Illuminate\Support\Facades\RateLimiter::limiter(
                'hfl-staff-login'
            );

        $customerLimiter =
            \Illuminate\Support\Facades\RateLimiter::limiter(
                'hfl-customer-login'
            );

        $this->assertIsCallable($staffLimiter);
        $this->assertIsCallable($customerLimiter);

        $staffLimits = $staffLimiter($request);

        $request->request->replace([
            'username' => $identifier,
            'password' => $password,
        ]);

        $customerLimits = $customerLimiter($request);

        $this->assertCount(2, $staffLimits);
        $this->assertCount(2, $customerLimits);

        foreach ([
            'staff' => $staffLimits,
            'customer' => $customerLimits,
        ] as $scope => $limits) {
            $this->assertSame(20, $limits[0]->maxAttempts);
            $this->assertSame(5, $limits[1]->maxAttempts);

            foreach ($limits as $limit) {
                $this->assertMatchesRegularExpression(
                    '/\A' . $scope .
                    ':(?:ip|identifier-ip):[a-f0-9]{64}\z/',
                    $limit->key
                );

                $this->assertStringNotContainsString(
                    $identifier,
                    $limit->key
                );

                $this->assertStringNotContainsString(
                    $password,
                    $limit->key
                );

                $this->assertStringNotContainsString(
                    $ip,
                    $limit->key
                );
            }
        }

        $this->assertNotSame(
            $staffLimits[0]->key,
            $customerLimits[0]->key
        );

        $this->assertNotSame(
            $staffLimits[1]->key,
            $customerLimits[1]->key
        );

        $request->request->replace([
            'email' => strtoupper($identifier),
            'password' => 'Another-Synthetic-Password',
        ]);

        $aliasLimits = $staffLimiter($request);

        $this->assertSame(
            $staffLimits[1]->key,
            $aliasLimits[1]->key
        );
    }

    public function test_login_isolation_does_not_consume_mock_quotas(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::STAFF, [
                'login' => 'synthetic-isolation@example.test',
                'password' => self::PASSWORD,
            ])->assertUnauthorized();

            $this->postJson(self::CUSTOMER, [
                'username' => 'synthetic-isolation-customer',
                'password' => self::PASSWORD,
            ])->assertUnauthorized();
        }

        $this->postJson(self::STAFF, [
            'login' => 'synthetic-isolation@example.test',
            'password' => self::PASSWORD,
        ])->assertStatus(429);

        $this->postJson(self::CUSTOMER, [
            'username' => 'synthetic-isolation-customer',
            'password' => self::PASSWORD,
        ])->assertStatus(429);

        config([
            'china_mock.enabled' => true,
            'china_mock.token' =>
                'synthetic-isolated-mock-test-token',
        ]);

        $this->postJson(
            '/api/v1/mock-china/WayBill/QueryWayBillSpeed',
            [
                'Token' => 'synthetic-isolated-mock-test-token',
                'limit' => 1,
            ]
        )
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertHeader('X-RateLimit-Limit', '60')
            ->assertHeader('X-RateLimit-Remaining', '59');

        $this->get('/api/v1/mock-china/image/1.svg')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '120')
            ->assertHeader('X-RateLimit-Remaining', '119');
    }

    public function test_login_limits_isolate_staff_and_customer(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::STAFF, [
                'login' => 'synthetic-staff@example.test',
                'password' => self::PASSWORD,
            ])->assertUnauthorized();
        }

        $this->postJson(self::STAFF, [
            'login' => 'synthetic-staff@example.test',
            'password' => self::PASSWORD,
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::CUSTOMER, [
                'username' => 'synthetic-customer',
                'password' => self::PASSWORD,
            ])->assertUnauthorized();
        }

        $this->postJson(self::CUSTOMER, [
            'username' => 'synthetic-customer',
            'password' => self::PASSWORD,
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->postJson(self::STAFF, [
            'login' => 'another-staff@example.test',
            'password' => self::PASSWORD,
        ])->assertUnauthorized();

        $this->postJson(self::CUSTOMER, [
            'username' => 'another-customer',
            'password' => self::PASSWORD,
        ])->assertUnauthorized();
    }

    public function test_login_limits_normalize_staff_identifier_aliases(): void
    {
        $identifiers = [
            ['login' => 'synthetic@example.test'],
            ['email' => 'SYNTHETIC@example.test'],
            ['login' => ' synthetic@example.test '],
            ['email' => 'synthetic@example.test'],
            ['login' => 'SYNTHETIC@EXAMPLE.TEST'],
        ];

        foreach ($identifiers as $identifier) {
            $this->postJson(self::STAFF, array_merge(
                $identifier,
                ['password' => self::PASSWORD]
            ))->assertUnauthorized();
        }

        $this->postJson(self::STAFF, [
            'email' => 'synthetic@example.test',
            'password' => self::PASSWORD,
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_login_limits_normalize_customer_identifiers(): void
    {
        foreach ([
            'synthetic-customer',
            'SYNTHETIC-CUSTOMER',
            ' synthetic-customer ',
            'Synthetic-Customer',
            'synthetic-customer',
        ] as $username) {
            $this->postJson(self::CUSTOMER, [
                'username' => $username,
                'password' => self::PASSWORD,
            ])->assertUnauthorized();
        }

        $this->postJson(self::CUSTOMER, [
            'username' => 'synthetic-customer',
            'password' => self::PASSWORD,
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_login_limits_block_identifier_rotation(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->postJson(self::STAFF, [
                'login' => "synthetic-{$i}@example.test",
                'password' => self::PASSWORD,
            ])->assertUnauthorized();

            $this->postJson(self::CUSTOMER, [
                'username' => "synthetic-{$i}",
                'password' => self::PASSWORD,
            ])->assertUnauthorized();
        }

        $this->postJson(self::STAFF, [
            'login' => 'new-staff@example.test',
            'password' => self::PASSWORD,
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->postJson(self::CUSTOMER, [
            'username' => 'new-customer',
            'password' => self::PASSWORD,
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_login_limits_handle_malformed_identifiers(): void
    {
        foreach ([
            ['login' => ['invalid']],
            ['email' => ['invalid']],
            ['login' => 123],
            ['login' => true],
            ['login' => str_repeat('X', 1021)],
        ] as $payload) {
            $this->postJson(self::STAFF, array_merge(
                $payload,
                ['password' => self::PASSWORD]
            ))->assertUnprocessable();
        }

        $this->postJson(self::STAFF, [
            'login' => ['invalid'],
            'password' => self::PASSWORD,
        ])->assertStatus(429);

        foreach ([
            ['invalid'],
            123,
            true,
            null,
            str_repeat('X', 201),
        ] as $username) {
            $this->postJson(self::CUSTOMER, [
                'username' => $username,
                'password' => self::PASSWORD,
            ])->assertUnprocessable();
        }

        $this->postJson(self::CUSTOMER, [
            'username' => ['invalid'],
            'password' => self::PASSWORD,
        ])->assertStatus(429);
    }

    public function test_login_limits_expire_and_separate_client_ips(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.10',
        ]);

        $payload = [
            'username' => 'synthetic-customer',
            'password' => self::PASSWORD,
        ];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::CUSTOMER, $payload)
                ->assertUnauthorized();
        }

        $this->postJson(self::CUSTOMER, $payload)
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.11',
        ]);

        $this->postJson(self::CUSTOMER, $payload)
            ->assertUnauthorized();

        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.10',
        ]);

        try {
            $this->travel(61)->seconds();

            $this->postJson(self::CUSTOMER, $payload)
                ->assertUnauthorized();
        } finally {
            $this->travelBack();
        }
    }
}
