<?php

namespace Tests\Feature;

use App\Services\ChinaWayBillService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillReliabilityTest extends TestCase
{
    private const URL =
        'https://waybill.example.test/synthetic/query';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' => 'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' => 'synthetic-reliability-token',
            'china_waybill.timeout' => 25,
            'china_waybill.page_size' => 20,
            'china_waybill.max_pages' => 2,
        ]);
    }

    private function fullPage(): array
    {
        return array_map(
            static fn ($i) => ['Number' => 'SYNTHETIC-' . $i],
            range(1, 20)
        );
    }

    private function assertFailure(
        callable $operation,
        string $message
    ): void {
        try {
            $operation();
            $this->fail('Expected WayBill failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                $message,
                $exception->getMessage()
            );
        }
    }

    public function test_retry_is_disabled_by_default(): void
    {
        $this->assertSame(
            1,
            config('china_waybill.max_attempts')
        );

        Http::fake([
            self::URL => Http::sequence()
                ->push([], 503)
                ->push(['code' => 0, 'data' => []]),
        ]);

        $this->assertFailure(
            fn () => app(ChinaWayBillService::class)->query(),
            'China API HTTP request failed. HTTP status: 503'
        );

        Http::assertSentCount(1);
    }

    public function test_explicit_retry_recovers_transient_failure(): void
    {
        config(['china_waybill.max_attempts' => 2]);

        Http::fake([
            self::URL => Http::sequence()
                ->push([], 503)
                ->push([
                    'code' => 0,
                    'count' => 0,
                    'data' => [],
                ]),
        ]);

        $result = app(ChinaWayBillService::class)->query();

        $this->assertSame(0, $result['code']);

        Http::assertSentCount(2);

        $requests = Http::recorded();

        $this->assertSame(
            $requests[0][0]->data(),
            $requests[1][0]->data()
        );
    }

    public function test_retry_attempts_are_hard_bounded(): void
    {
        config(['china_waybill.max_attempts' => 99]);

        Http::fake([
            self::URL => Http::sequence()
                ->push([], 504)
                ->push([], 502)
                ->push(['code' => 0, 'data' => []]),
        ]);

        $this->assertFailure(
            fn () => app(ChinaWayBillService::class)->query(),
            'China API HTTP request failed. HTTP status: 502'
        );

        Http::assertSentCount(2);
    }

    public function test_nonretryable_errors_are_not_retried(): void
    {
        config(['china_waybill.max_attempts' => 2]);

        Http::fake([
            self::URL => Http::sequence()
                ->push([], 401)
                ->push([], 403)
                ->push([], 429)
                ->push(['code' => 401, 'msg' => 'synthetic']),
        ]);

        $service = app(ChinaWayBillService::class);

        foreach ([401, 403, 429] as $status) {
            $this->assertFailure(
                fn () => $service->query(),
                'China API HTTP request failed. HTTP status: ' . $status
            );
        }

        $this->assertFailure(
            fn () => $service->query(),
            'China API rejected the request.'
        );

        Http::assertSentCount(4);
    }

    public function test_connection_retries_are_bounded_and_sanitized(): void
    {
        config(['china_waybill.max_attempts' => 10]);

        $attempts = 0;

        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException(
                'Synthetic sensitive transport details'
            );
        });

        $this->assertFailure(
            fn () => app(ChinaWayBillService::class)->query(),
            'China API connection failed or timed out.'
        );

        $this->assertSame(2, $attempts);
    }

    public function test_invalid_direct_pagination_arguments_are_rejected(): void
    {
        Http::fake();

        foreach ([
            [0, 20],
            [-1, 20],
            [1, 0],
            [1, 201],
        ] as [$page, $limit]) {
            $this->assertFailure(
                fn () => app(ChinaWayBillService::class)
                    ->query($page, $limit),
                'China API pagination arguments are invalid.'
            );
        }

        Http::assertNothingSent();
    }

    public function test_short_page_with_missing_records_fails(): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'count' => 25,
                'data' => [
                    ['Number' => 'SYNTHETIC-1'],
                ],
            ]),
        ]);

        $this->assertFailure(
            fn () => app(ChinaWayBillService::class)->queryAll(),
            'China API returned incomplete records.'
        );

        Http::assertSentCount(1);
    }

    public function test_page_cap_never_returns_known_partial_result(): void
    {
        Http::fake([
            self::URL => Http::sequence()
                ->push([
                    'code' => 0,
                    'count' => 41,
                    'data' => $this->fullPage(),
                ])
                ->push([
                    'code' => 0,
                    'count' => 41,
                    'data' => $this->fullPage(),
                ]),
        ]);

        $this->assertFailure(
            fn () => app(ChinaWayBillService::class)->queryAll(),
            'China API pagination limit reached before completion.'
        );

        Http::assertSentCount(2);
    }

    public function test_full_last_page_without_count_fails_at_cap(): void
    {
        config(['china_waybill.max_pages' => 1]);

        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'data' => $this->fullPage(),
            ]),
        ]);

        $this->assertFailure(
            fn () => app(ChinaWayBillService::class)->queryAll(),
            'China API pagination limit reached before completion.'
        );

        Http::assertSentCount(1);
    }

    public function test_exact_reported_count_at_page_cap_is_complete(): void
    {
        config(['china_waybill.max_pages' => 1]);

        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'count' => '20',
                'data' => $this->fullPage(),
            ]),
        ]);

        $result = app(ChinaWayBillService::class)->queryAll();

        $this->assertCount(20, $result['rows']);
        $this->assertSame(20, $result['count']);
        $this->assertSame(1, $result['pages']);

        Http::assertSentCount(1);
    }

    public function test_changing_reported_count_is_rejected(): void
    {
        Http::fake([
            self::URL => Http::sequence()
                ->push([
                    'code' => 0,
                    'count' => 40,
                    'data' => $this->fullPage(),
                ])
                ->push([
                    'code' => 0,
                    'count' => 41,
                    'data' => $this->fullPage(),
                ]),
        ]);

        $this->assertFailure(
            fn () => app(ChinaWayBillService::class)->queryAll(),
            'China API record count changed during pagination.'
        );

        Http::assertSentCount(2);
    }

    public function test_malformed_records_and_counts_are_rejected(): void
    {
        Http::fake([
            self::URL => Http::sequence()
                ->push(['code' => 0])
                ->push(['code' => 0, 'data' => 'invalid'])
                ->push(['code' => 0, 'data' => ['invalid']])
                ->push(['code' => 0, 'data' => ['Number' => 'x']])
                ->push(['code' => 0, 'data' => [], 'count' => -1])
                ->push(['code' => 0, 'data' => [], 'count' => 'invalid'])
                ->push([
                    'code' => 0,
                    'data' => [['Number' => 'SYNTHETIC-1']],
                    'count' => 0,
                ]),
        ]);

        $service = app(ChinaWayBillService::class);

        for ($i = 0; $i < 4; $i++) {
            $this->assertFailure(
                fn () => $service->queryAll(),
                'China API returned invalid records.'
            );
        }

        for ($i = 0; $i < 2; $i++) {
            $this->assertFailure(
                fn () => $service->queryAll(),
                'China API returned an invalid record count.'
            );
        }

        $this->assertFailure(
            fn () => $service->queryAll(),
            'China API record count does not match received data.'
        );

        Http::assertSentCount(7);
    }

    public function test_packages_response_alias_remains_supported(): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'packages' => [
                    ['Number' => 'SYNTHETIC-1'],
                ],
            ]),
        ]);

        $result = app(ChinaWayBillService::class)->queryAll();

        $this->assertCount(1, $result['rows']);
        $this->assertSame(1, $result['count']);
        $this->assertSame(1, $result['pages']);

        Http::assertSentCount(1);
    }
}
