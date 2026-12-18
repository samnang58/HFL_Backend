<?php

namespace Tests\Feature;

use App\Services\ChinaWayBillService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillConfigurationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' => 'https://waybill.example.test/',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' => 'synthetic-waybill-token',
            'china_waybill.timeout' => 25,
            'china_waybill.page_size' => 20,
            'china_waybill.max_pages' => 2,
            'china_waybill.form_no' => 'synthetic-form',
            'china_waybill.stock_id' => '7',
            'china_waybill.date_range' => 'synthetic-date-range',
            'china_waybill.image_base' => '',
        ]);
    }

    public function test_disabled_mode_does_not_send_requests(): void
    {
        config(['china_waybill.mode' => 'disabled']);

        Http::fake();

        try {
            app(ChinaWayBillService::class)->query();
            $this->fail('Disabled integration must reject requests.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'disabled',
                strtolower($exception->getMessage())
            );
        }

        Http::assertNothingSent();
    }

    public function test_missing_credentials_do_not_send_requests(): void
    {
        config(['china_waybill.token' => '']);

        Http::fake();

        try {
            app(ChinaWayBillService::class)->query();
            $this->fail('Missing credentials must reject requests.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_waybill_request_uses_central_configuration(): void
    {
        $url = 'https://waybill.example.test/synthetic/query';

        Http::fake([
            $url => Http::response([
                'code' => 0,
                'count' => 1,
                'data' => [
                    ['Number' => 'SYNTHETIC-WAYBILL-001'],
                ],
            ], 200),
        ]);

        $result = app(ChinaWayBillService::class)->query(
            2,
            20,
            'SYNTHETIC-CONTAINER'
        );

        $this->assertSame(0, $result['code']);
        $this->assertSame(1, $result['count']);

        Http::assertSent(function (Request $request) use ($url) {
            return $request->url() === $url
                && $request->method() === 'POST'
                && $request['Token'] === 'synthetic-waybill-token'
                && $request['FormNO'] === 'synthetic-form'
                && $request['STOCKID'] === '7'
                && $request['InsideNO'] === 'SYNTHETIC-CONTAINER'
                && $request['BegEndDate'] === 'synthetic-date-range'
                && (int) $request['page'] === 2
                && (int) $request['limit'] === 20;
        });

        Http::assertSentCount(1);
    }

    public function test_pagination_uses_central_configuration(): void
    {
        $rows = [];

        for ($i = 1; $i <= 20; $i++) {
            $rows[] = ['Number' => 'SYNTHETIC-' . $i];
        }

        Http::fake([
            'https://waybill.example.test/synthetic/query'
                => Http::sequence()
                    ->push([
                        'code' => 0,
                        'count' => 21,
                        'data' => $rows,
                    ])
                    ->push([
                        'code' => 0,
                        'count' => 21,
                        'data' => [
                            ['Number' => 'SYNTHETIC-21'],
                        ],
                    ]),
        ]);

        $result = app(ChinaWayBillService::class)->queryAll();

        $this->assertCount(21, $result['rows']);
        $this->assertSame(21, $result['count']);
        $this->assertSame(2, $result['pages']);

        Http::assertSentCount(2);

        $recorded = Http::recorded();

        $this->assertSame(1, (int) $recorded[0][0]['page']);
        $this->assertSame(2, (int) $recorded[1][0]['page']);
        $this->assertSame(20, (int) $recorded[0][0]['limit']);
        $this->assertSame(20, (int) $recorded[1][0]['limit']);
    }

    public function test_image_urls_use_configured_base_and_fallback(): void
    {
        $service = app(ChinaWayBillService::class);

        Http::fake();

        config([
            'china_waybill.image_base' =>
                'https://images.example.test/',
        ]);

        $this->assertContains(
            'https://images.example.test/products/item.jpg',
            $service->extractImages([
                'ProductImage' => '/products/item.jpg',
            ])
        );

        config(['china_waybill.image_base' => '']);

        $this->assertContains(
            'https://waybill.example.test/products/item.jpg',
            $service->extractImages([
                'ProductImage' => '/products/item.jpg',
            ])
        );

        Http::assertNothingSent();
    }
}
