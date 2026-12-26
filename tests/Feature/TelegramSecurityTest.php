<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Customer;
use App\Models\Package;
use App\Models\TelegramAdminLink;
use App\Models\TelegramCustomerLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TelegramSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.token' => 'fake-test-token',
            'services.telegram.webhook_secret' => 'test-secret-only',
            'services.telegram.api_url' => 'https://telegram.test',
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://telegram.test/*' => Http::response([
                'ok' => true,
                'result' => [],
            ], 200),
        ]);
    }

    private function webhook(
        string $text,
        string $secret = 'test-secret-only',
        string $type = 'private',
        int $userId = 900001
    ) {
        return $this->postJson('/api/v1/telegram/webhook', [
            'update_id' => random_int(100000, 999999),
            'message' => [
                'chat' => [
                    'id' => 900001,
                    'type' => $type,
                ],
                'from' => [
                    'id' => $userId,
                    'username' => 'test_user',
                ],
                'text' => $text,
            ],
        ], [
            'X-Telegram-Bot-Api-Secret-Token' => $secret,
        ]);
    }

    private function assertReply(string $text): void
    {
        Http::assertSent(function ($request) use ($text) {
            return str_contains(
                (string) ($request->data()['text'] ?? ''),
                $text
            );
        });
    }

    private function makeAdmin(
        bool $permission = true,
        bool $active = true
    ): User {
        $user = User::create([
            'name' => 'Telegram Test Staff',
            'email' => uniqid('telegram-test-') . '@example.com',
            'password' => bcrypt('fake-test-password'),
            'role' => 'Sales',
            'permissions' => $permission
                ? ['telegram.admin_access'] : [],
            'is_active' => $active,
        ]);

        TelegramAdminLink::create([
            'user_id' => $user->id,
            'chat_id' => '900001',
            'telegram_user_id' => '900001',
            'linked_at' => now(),
        ]);

        return $user;
    }

    private function makeCustomer(): void
    {
        foreach (['TEST-A', 'TEST-B'] as $id) {
            Customer::create([
                'customer_id' => $id,
                'full_name' => 'Synthetic Customer ' . $id,
                'status' => 'Active',
            ]);

            Package::create([
                'package_id' => 'PKG-' . $id,
                'tracking_number' => 'TRACK-' . $id,
                'customer_id' => $id,
                'status' => 'Pending',
            ]);
        }

        TelegramCustomerLink::create([
            'customer_id' => 'TEST-A',
            'verified_customer_id' => Customer::where('customer_id', 'TEST-A')->firstOrFail()->id,
            'chat_id' => '900001',
            'telegram_user_id' => '900001',
            'linked_at' => now(),
        ]);
    }

    public function test_invalid_webhook_secret_is_rejected(): void
    {
        $this->webhook('/start', 'wrong-secret')
            ->assertStatus(401);

        Http::assertNothingSent();
    }

    public function test_group_chat_is_ignored(): void
    {
        $this->webhook('/start', 'test-secret-only', 'group')
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_legacy_link_cannot_view_package(): void
    {
        $this->makeCustomer();
        TelegramCustomerLink::query()->update(['verified_customer_id' => null]);
        $this->webhook('TRACK-TEST-A')->assertOk();
        Http::assertNotSent(fn ($request) => str_contains((string) ($request->data()['text'] ?? ''), 'Customer ID: TEST-A'));
    }

    public function test_customer_can_view_own_package(): void
    {
        $this->makeCustomer();

        $this->webhook('TRACK-TEST-A')->assertOk();

        $this->assertReply('Customer ID: TEST-A');
    }

    public function test_customer_cannot_view_other_customer_package(): void
    {
        $this->makeCustomer();

        $this->webhook('TRACK-TEST-B')->assertOk();

        $this->assertReply('រកមិនឃើញកញ្ចប់នេះទេ');

        Http::assertNotSent(function ($request) {
            return str_contains(
                (string) ($request->data()['text'] ?? ''),
                'Customer ID: TEST-B'
            );
        });
    }

    public function test_customer_cannot_use_admin_tracking(): void
    {
        $this->makeCustomer();

        $this->webhook('/admin_track TRACK-TEST-B')->assertOk();

        $this->assertReply('អ្នកមិនមានសិទ្ធិ');

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TELEGRAM_ADMIN_VIEW_TRACKING',
        ]);
    }

    public function test_admin_without_permission_is_denied(): void
    {
        $this->makeAdmin(false);

        $this->webhook('/admin_track TRACK-TEST-A')->assertOk();

        $this->assertReply('អ្នកមិនមានសិទ្ធិ');
    }

    public function test_inactive_admin_is_denied(): void
    {
        $this->makeAdmin(true, false);

        $this->webhook('/track')->assertOk();

        $this->assertReply('អ្នកមិនមានសិទ្ធិ');
    }

    public function test_admin_start_displays_admin_menu(): void
    {
        $this->makeAdmin();

        Cache::put('telegram:link_customer:900001', true, 600);

        $this->webhook('/start')->assertOk();

        $this->assertReply('ADMIN MODE');

        $this->assertFalse(
            Cache::has('telegram:link_customer:900001')
        );

        Http::assertSent(function ($request) {
            $data = $request->data();

            return ($data['reply_markup']['keyboard'][0][0]['text'] ?? '')
                === '🔎 ស្វែងរក Tracking';
        });
    }

    public function test_admin_tracking_button_prompts_for_number(): void
    {
        $this->makeAdmin();

        $this->webhook('🔎 ស្វែងរក Tracking')->assertOk();

        $this->assertReply('Please enter a tracking number.');
    }

    public function test_admin_customer_button_prompts_for_id(): void
    {
        $this->makeAdmin();

        $this->webhook('👤 ស្វែងរក Customer')->assertOk();

        $this->assertReply('Please enter a Customer ID.');
    }

    public function test_admin_direct_tracking_creates_audit_log(): void
    {
        $admin = $this->makeAdmin();

        Customer::create([
            'customer_id' => 'TEST-CUSTOMER',
            'full_name' => 'Synthetic Customer',
            'status' => 'Active',
        ]);

        Package::create([
            'package_id' => 'PKG-ADMIN-TEST',
            'tracking_number' => 'TRACK-ADMIN-TEST',
            'customer_id' => 'TEST-CUSTOMER',
            'status' => 'Pending',
        ]);

        $this->webhook('TRACK-ADMIN-TEST')->assertOk();

        $this->assertReply('Customer ID: TEST-CUSTOMER');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'TELEGRAM_ADMIN_VIEW_TRACKING',
            'entity_id' => 'PKG-ADMIN-TEST',
            'status' => 'success',
        ]);
    }

    public function test_admin_missing_tracking_creates_audit_log(): void
    {
        $admin = $this->makeAdmin();

        $this->webhook('TRACK-NOT-FOUND')->assertOk();

        $this->assertReply('រកមិនឃើញកញ្ចប់នេះទេ');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'TELEGRAM_ADMIN_VIEW_TRACKING',
            'status' => 'not_found',
        ]);
    }
}
