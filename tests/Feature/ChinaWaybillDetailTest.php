<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ChinaWaybillDetailTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://ycserver.zq-zn.com/api/hfl/v1/waybills/detail';
    private const ID = 'SYNTHETIC-001';
    private const TOKEN = 'synthetic-detail-test-only';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'china_waybill_detail.enabled' => true,
            'china_waybill_detail.token' => self::TOKEN,
            'china_waybill_detail.allowed_waybills' => self::ID,
        ]);
    }

    private function staff(string $role = 'Super Admin', bool $active = true): void
    {
        Sanctum::actingAs(new User([
            'id' => 9001, 'role' => $role, 'is_active' => $active,
            'permissions' => ['china_sync.view'],
        ]));
    }

    private function path(string $id = self::ID): string
    {
        return '/api/v1/china-waybill-detail?waybillNumber='.rawurlencode($id);
    }

    private function fixture(): array
    {
        return ['data' => ['waybillNumber' => self::ID,
            'parcelCount' => 3, 'receivedCount' => 2, 'ignored' => self::TOKEN]];
    }

    public function test_super_admin_receives_only_validated_counts(): void
    {
        $this->staff();
        Http::fake([self::URL => Http::response($this->fixture(), 200)]);
        $response = $this->getJson($this->path())->assertOk()->assertExactJson([
            'data' => ['waybillNumber' => self::ID, 'parcelCount' => 3,
                'receivedCount' => 2, 'remainingCount' => 1],
        ]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Http::assertSent(fn ($r) => $r->url() === self::URL && $r->method() === 'POST'
            && $r->data() === ['Token' => self::TOKEN, 'WaybillNumber' => self::ID]
            && $r->hasHeader('Content-Type', 'application/json'));
        Http::assertSentCount(1);
    }

    public function test_guests_are_denied_without_provider_call(): void
    {
        Http::fake();
        $this->getJson($this->path())->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_customer_is_denied_without_provider_call(): void
    {
        Http::fake();
        // Match the existing customer bearer-token authentication path.
        $customer = Customer::create([
            'customer_id' => 'HFL99008',
            'customer_code' => 'HFL99008',
            'username' => 'synthetic-detail-customer',
            'full_name' => 'Synthetic Detail Customer',
            'status' => 'Active',
            'registration_date' => now()->toDateString(),
            'password' => Hash::make('Synthetic-Detail-Test-Password'),
        ]);
        $this->withToken($customer->createToken('synthetic-detail-customer')->plainTextToken);
        $this->getJson($this->path())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_staff_permission_alone_is_insufficient(): void
    {
        $this->staff('Staff');
        Http::fake();
        $this->getJson($this->path())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_inactive_admin_is_denied(): void
    {
        $this->staff('Super Admin', false);
        Http::fake();
        $this->getJson($this->path())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_disabled_and_missing_token_fail_closed(): void
    {
        $this->staff();
        Http::fake();
        config(['china_waybill_detail.enabled' => false]);
        $this->getJson($this->path())->assertStatus(503);
        config(['china_waybill_detail.enabled' => true, 'china_waybill_detail.token' => '']);
        $this->getJson($this->path())->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_allowlist_and_validation_block_unapproved_queries(): void
    {
        $this->staff();
        Http::fake();
        $this->getJson($this->path('OTHER-001'))->assertForbidden();
        $this->getJson($this->path('../unsafe'))->assertUnprocessable();
        $this->getJson('/api/v1/china-waybill-detail')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_head_does_not_contact_provider(): void
    {
        $this->staff();
        Http::fake();
        $this->call('HEAD', $this->path(), [], [], [], ['HTTP_ACCEPT' => 'application/json'])->assertStatus(405);
        Http::assertNothingSent();
    }

    public function test_invalid_provider_data_is_sanitized(): void
    {
        $this->staff();
        $bad = [
            ['data' => ['waybillNumber' => 'OTHER-001', 'parcelCount' => 1, 'receivedCount' => 1]],
            ['data' => ['waybillNumber' => self::ID, 'parcelCount' => 1, 'receivedCount' => 2]],
            ['data' => ['waybillNumber' => self::ID, 'parcelCount' => '1', 'receivedCount' => 1]],
            ['data' => ['waybillNumber' => self::ID, 'parcelCount' => -1, 'receivedCount' => 0]],
            ['success' => false, 'data' => $this->fixture()['data']],
            ['code' => 401, 'data' => $this->fixture()['data']],
        ];
        $sequence = Http::fakeSequence(self::URL);
        foreach ($bad as $body) $sequence->push($body, 200);
        foreach ($bad as $body) {
            $this->getJson($this->path())->assertStatus(502)
                ->assertExactJson(['message' => 'China waybill detail query failed.']);
        }
        Http::assertSentCount(count($bad));
    }

    public function test_http_redirect_auth_error_and_invalid_json_are_sanitized(): void
    {
        $this->staff();
        Http::fakeSequence(self::URL)
            ->push(self::TOKEN, 302, ['Location' => 'https://other.example.test/'])
            ->push(['message' => self::TOKEN], 401)
            ->push('not JSON '.self::TOKEN, 200)
            ->push(str_repeat('x', 65537), 200);
        for ($i = 0; $i < 4; $i++) {
            $this->getJson($this->path())->assertStatus(502)
                ->assertExactJson(['message' => 'China waybill detail query failed.']);
        }
        Http::assertSentCount(4);
    }

    public function test_named_rate_limiter_blocks_eleventh_query(): void
    {
        $this->staff();
        // The service consumes and closes each response stream. Give every
        // request its own fresh PSR response, like the real HTTP transport.
        $sequence = Http::fakeSequence(self::URL);
        for ($i = 0; $i < 11; $i++) {
            $sequence->push($this->fixture(), 200);
        }
        for ($i = 0; $i < 10; $i++) {
            $response = $this->getJson($this->path());
            $this->assertSame(200, $response->getStatusCode(), 'Query '.($i + 1).' must succeed.');
            $response->assertExactJson(['data' => [
                'waybillNumber' => self::ID, 'parcelCount' => 3,
                'receivedCount' => 2, 'remainingCount' => 1,
            ]]);
            Http::assertSentCount($i + 1);
        }
        // An eleventh fake response is available, so a missing rate limit
        // cannot pass merely because the fake response sequence ran out.
        $this->getJson($this->path())->assertStatus(429);
        Http::assertSentCount(10);
    }

    public function test_transport_error_is_sanitized(): void
    {
        $this->staff();
        Http::fake(fn () => throw new ConnectionException(self::TOKEN));
        $this->getJson($this->path())->assertStatus(502)
            ->assertExactJson(['message' => 'China waybill detail query failed.']);
    }
}
