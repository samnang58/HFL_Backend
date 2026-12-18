<?php

namespace Tests\Feature;

use App\Services\ChinaWayBillService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillHttpSecurityTest extends TestCase
{
    private const URL =
        'https://waybill.example.test/synthetic/query';

    private const SECRET =
        'synthetic-sensitive-value-do-not-expose';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' => 'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' => self::SECRET,
            'china_waybill.timeout' => 25,
        ]);
    }

    private function assertQueryFails(string $message): void
    {
        try {
            app(ChinaWayBillService::class)->query();
            $this->fail('Expected WayBill request failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                $message,
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                self::SECRET,
                $exception->getMessage()
            );

            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_unsafe_base_urls_are_rejected(): void
    {
        Http::fake();

        foreach ([
            'http://waybill.example.test',
            'ftp://waybill.example.test',
            'https://user:synthetic-password@waybill.example.test',
            'https://waybill.example.test?token=synthetic',
            'https://waybill.example.test#fragment',
            '//waybill.example.test',
            'not-a-valid-url',
        ] as $base) {
            config(['china_waybill.base_url' => $base]);

            $this->assertQueryFails(
                'China API base URL is invalid; HTTPS is required.'
            );
        }

        Http::assertNothingSent();
    }

    public function test_unsafe_endpoints_are_rejected(): void
    {
        Http::fake();

        foreach ([
            '',
            'https://other.example.test/query',
            '//other.example.test/query',
            'relative/path',
            '/query?token=synthetic',
            '/query#fragment',
            '/api/../query',
            '/api/./query',
            '/api/%2e%2e/query',
        ] as $endpoint) {
            config(['china_waybill.endpoint' => $endpoint]);

            $this->assertQueryFails(
                'China API endpoint is invalid.'
            );
        }

        Http::assertNothingSent();
    }

    public function test_redirect_response_is_rejected(): void
    {
        Http::fake([
            self::URL => Http::response(
                [],
                302,
                ['Location' => 'https://other.example.test/query']
            ),
        ]);

        $this->assertQueryFails(
            'China API HTTP request failed. HTTP status: 302'
        );

        Http::assertSentCount(1);
    }

    public function test_http_failure_does_not_expose_response_body(): void
    {
        Http::fake([
            self::URL => Http::response(
                ['message' => self::SECRET],
                503
            ),
        ]);

        $this->assertQueryFails(
            'China API HTTP request failed. HTTP status: 503'
        );

        Http::assertSentCount(1);
    }

    public function test_invalid_json_is_rejected(): void
    {
        Http::fake([
            self::URL => Http::response(
                'invalid JSON ' . self::SECRET,
                200
            ),
        ]);

        $this->assertQueryFails(
            'China API returned invalid JSON.'
        );

        Http::assertSentCount(1);
    }

    public function test_upstream_error_message_is_sanitized(): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 401,
                'msg' => self::SECRET,
            ], 200),
        ]);

        $this->assertQueryFails(
            'China API rejected the request.'
        );

        Http::assertSentCount(1);
    }

    public function test_connection_failure_is_sanitized(): void
    {
        Http::fake(function () {
            throw new ConnectionException(
                'Synthetic transport failure: ' . self::SECRET
            );
        });

        $this->assertQueryFails(
            'China API connection failed or timed out.'
        );
    }
}
