<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MockWayBillApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const QUERY =
        '/api/v1/mock-china/WayBill/QueryWayBillSpeed';

    private const IMAGE =
        '/api/v1/mock-china/image/1.svg';

    private function assertMockUnavailable(): void
    {
        $this->postJson(self::QUERY)
            ->assertNotFound();

        $this->get(self::IMAGE)
            ->assertNotFound();
    }

    private function configureMockToken(
        string $token = 'synthetic-isolated-mock-test-token'
    ): void {
        config([
            'china_mock.enabled' => true,
            'china_mock.token' => $token,
        ]);
    }

    public function test_mock_token_rejects_missing_and_invalid_values(): void
    {
        $this->configureMockToken();

        foreach ([
            [],
            ['Token' => ''],
            ['Token' => 'wrong-synthetic-token'],
            ['Token' => 'synthetic-isolated-mock-test-toke'],
            ['token' => 'synthetic-isolated-mock-test-token'],
        ] as $payload) {
            $this->postJson(self::QUERY, $payload)
                ->assertOk()
                ->assertExactJson([
                    'code' => 401,
                    'msg' => 'Invalid token.',
                    'count' => 0,
                    'data' => [],
                ])
                ->assertDontSee(
                    'synthetic-isolated-mock-test-token',
                    false
                );
        }
    }

    public function test_mock_token_rejects_non_string_types(): void
    {
        $this->configureMockToken('123456');

        foreach ([
            null,
            123456,
            123456.0,
            true,
            false,
            [],
            ['123456'],
            ['value' => '123456'],
        ] as $invalidToken) {
            $this->postJson(self::QUERY, [
                'Token' => $invalidToken,
            ])
                ->assertOk()
                ->assertJsonPath('code', 401)
                ->assertJsonPath('count', 0)
                ->assertJsonCount(0, 'data');
        }

        $this->postJson(self::QUERY, [
            'Token' => '123456',
            'limit' => 1,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonCount(1, 'data');
    }

    public function test_mock_token_rejects_url_query_credentials(): void
    {
        $this->configureMockToken();

        $url = self::QUERY
            . '?Token=synthetic-isolated-mock-test-token';

        $this->postJson($url)
            ->assertOk()
            ->assertJsonPath('code', 401)
            ->assertJsonCount(0, 'data');

        $this->post($url, [
            'Token' => 'incorrect-body-token',
        ], [
            'Accept' => 'application/json',
        ])
            ->assertOk()
            ->assertJsonPath('code', 401)
            ->assertJsonCount(0, 'data');
    }

    public function test_mock_token_accepts_valid_form_post(): void
    {
        $this->configureMockToken();

        $response = $this->post(self::QUERY, [
            'Token' => 'synthetic-isolated-mock-test-token',
            'page' => 1,
            'limit' => 2,
        ], [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('count', 30)
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure([
                'code',
                'msg',
                'count',
                'data',
            ])
            ->assertDontSee(
                'synthetic-isolated-mock-test-token',
                false
            );
    }

    public function test_mock_token_accepts_valid_json_body(): void
    {
        $this->configureMockToken();

        $this->postJson(self::QUERY, [
            'Token' => 'synthetic-isolated-mock-test-token',
            'page' => 1,
            'limit' => 3,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('count', 30)
            ->assertJsonCount(3, 'data')
            ->assertDontSee(
                'synthetic-isolated-mock-test-token',
                false
            );
    }

    public function test_mock_validation_rejects_invalid_pagination(): void
    {
        $this->configureMockToken();

        foreach ([
            ['page' => 0],
            ['page' => -1],
            ['page' => 1000001],
            ['page' => 'abc'],
            ['page' => [1]],
            ['page' => 1.5],
            ['page' => null],
            ['limit' => 0],
            ['limit' => -1],
            ['limit' => 201],
            ['limit' => 'abc'],
            ['limit' => [100]],
            ['limit' => 1.5],
            ['limit' => null],
        ] as $parameters) {
            $this->postJson(self::QUERY, array_merge([
                'Token' => 'synthetic-isolated-mock-test-token',
            ], $parameters))
                ->assertStatus(422)
                ->assertExactJson([
                    'code' => 422,
                    'msg' => 'Invalid request parameters.',
                    'count' => 0,
                    'data' => [],
                ]);
        }
    }

    public function test_mock_validation_rejects_invalid_inside_number(): void
    {
        $this->configureMockToken();

        foreach ([
            ['invalid'],
            12345,
            true,
            str_repeat('X', 256),
        ] as $inside) {
            $this->postJson(self::QUERY, [
                'Token' => 'synthetic-isolated-mock-test-token',
                'InsideNO' => $inside,
            ])
                ->assertStatus(422)
                ->assertJsonPath('code', 422)
                ->assertJsonCount(0, 'data');
        }
    }

    public function test_mock_validation_preserves_valid_filter_and_pagination(): void
    {
        $this->configureMockToken();

        $response = $this->postJson(self::QUERY, [
            'Token' => 'synthetic-isolated-mock-test-token',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('count', 30)
            ->assertJsonCount(30, 'data');

        $inside = $response->json('data.0.InsideNO');

        $this->assertIsString($inside);
        $this->assertNotEmpty($inside);

        $this->post(self::QUERY, [
            'Token' => 'synthetic-isolated-mock-test-token',
            'InsideNO' => $inside,
            'page' => '1',
            'limit' => '1',
        ], [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.InsideNO', $inside);

        $this->postJson(self::QUERY, [
            'Token' => 'synthetic-isolated-mock-test-token',
            'page' => 31,
            'limit' => 1,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('count', 30)
            ->assertJsonCount(0, 'data');
    }

    public function test_mock_image_disables_public_caching_and_sniffing(): void
    {
        $this->configureMockToken();

        $response = $this->get(self::IMAGE)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $cache = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertStringNotContainsString('public', $cache);
    }

    public function test_mock_rate_limit_blocks_repeated_query_attempts(): void
    {
        $this->configureMockToken();

        // Failed authentication attempts must consume the quota.
        for ($i = 0; $i < 60; $i++) {
            $this->postJson(self::QUERY, [
                'Token' => 'incorrect-synthetic-token',
            ])
                ->assertOk()
                ->assertJsonPath('code', 401)
                ->assertJsonCount(0, 'data')
                ->assertHeader('X-RateLimit-Limit', '60');
        }

        $blocked = $this->postJson(self::QUERY, [
            'Token' => 'synthetic-isolated-mock-test-token',
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Remaining', '0');

        $blocked->assertJsonMissingPath('data');

        $this->assertGreaterThan(
            0,
            (int) $blocked->headers->get('Retry-After')
        );

        // The image endpoint has a separate rate-limit bucket.
        $this->get(self::IMAGE)
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '120');
    }

    public function test_mock_rate_limit_blocks_excessive_image_requests(): void
    {
        $this->configureMockToken();

        for ($i = 0; $i < 120; $i++) {
            $this->get(self::IMAGE)
                ->assertOk()
                ->assertHeader('X-RateLimit-Limit', '120');
        }

        $this->getJson(self::IMAGE)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Remaining', '0');

        // Exhausting the image quota must not block valid queries.
        $this->postJson(self::QUERY, [
            'Token' => 'synthetic-isolated-mock-test-token',
            'limit' => 1,
        ])
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '60')
            ->assertJsonPath('code', 0)
            ->assertJsonCount(1, 'data');
    }

    public function test_mock_waybill_is_disabled_by_default(): void
    {
        $this->assertFalse(config('china_mock.enabled'));
        $this->assertSame('', config('china_mock.token'));

        $this->assertMockUnavailable();
    }

    public function test_mock_waybill_rejects_unsafe_environments(): void
    {
        config([
            'china_mock.enabled' => true,
            'china_mock.token' =>
                'synthetic-isolated-mock-test-token',
        ]);

        $originalEnvironment = app()->environment();

        try {
            foreach ([
                'production',
                'staging',
                'unknown',
            ] as $environment) {
                app()->instance('env', $environment);

                $this->assertMockUnavailable();
            }
        } finally {
            app()->instance('env', $originalEnvironment);
        }
    }

    public function test_mock_waybill_requires_opt_in_and_token(): void
    {
        config([
            'china_mock.enabled' => false,
            'china_mock.token' =>
                'synthetic-isolated-mock-test-token',
        ]);

        $this->assertMockUnavailable();

        config(['china_mock.enabled' => true]);

        foreach (['', null, '   '] as $token) {
            config(['china_mock.token' => $token]);

            $this->assertMockUnavailable();
        }
    }

    public function test_mock_image_requires_explicit_development_configuration(): void
    {
        $originalEnvironment = app()->environment();

        try {
            config([
                'china_mock.enabled' => true,
                'china_mock.token' =>
                    'synthetic-isolated-mock-test-token',
            ]);

            foreach (['local', 'testing'] as $environment) {
                app()->instance('env', $environment);

                $response = $this->get(self::IMAGE)
                    ->assertOk();

                $this->assertStringContainsString(
                    'image/svg+xml',
                    (string) $response->headers->get('Content-Type')
                );

                $this->assertStringContainsString(
                    '<svg',
                    $response->getContent()
                );
            }
        } finally {
            app()->instance('env', $originalEnvironment);
        }
    }
}
