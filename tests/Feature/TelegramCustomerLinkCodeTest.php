<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\TelegramCustomerLink;
use App\Services\Telegram\TelegramAccountLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramCustomerLinkCodeTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $id = 'TEST-LINK'): Customer
    {
        return Customer::create(['customer_id' => $id, 'full_name' => 'Synthetic Customer', 'status' => 'Active']);
    }

    public function test_portal_requires_authentication_and_issues_only_own_code(): void
    {
        Http::preventStrayRequests();
        $this->postJson('/api/v1/customer/telegram/link-code')->assertUnauthorized();
        $customer = $this->customer();
        $other = $this->customer('TEST-OTHER');
        $token = $customer->createToken('hfl-customer', ['*'], now()->addDays(7))->plainTextToken;
        $response = $this->withToken($token)->postJson('/api/v1/customer/telegram/link-code', ['customer_id' => $other->customer_id])->assertOk();
        $code = $response->json('data.code');
        $this->assertMatchesRegularExpression('/^[A-F0-9]{24}$/', $code);
        $this->assertDatabaseHas('telegram_customer_link_codes', ['customer_pk' => $customer->id, 'code_hash' => hash('sha256', $code)]);
        $this->assertDatabaseMissing('telegram_customer_link_codes', ['customer_pk' => $other->id]);
    }

    public function test_code_is_single_use_and_legacy_link_requires_verification(): void
    {
        $customer = $this->customer();
        $links = app(TelegramAccountLinkService::class);
        TelegramCustomerLink::create(['customer_id' => $customer->customer_id, 'chat_id' => '111', 'telegram_user_id' => '111', 'linked_at' => now()]);
        $this->assertFalse($links->linkCustomer(222, 222, null, $customer->customer_id)['ok']);
        $code = $links->issueCustomerCode($customer)['code'];
        $this->assertFalse($links->linkCustomer(222, 333, null, $code)['ok']);
        $this->assertTrue($links->linkCustomer(222, 222, null, $code)['ok']);
        $this->assertDatabaseHas('telegram_customer_links', ['verified_customer_id' => $customer->id, 'chat_id' => '222']);
        $this->assertFalse($links->linkCustomer(333, 333, null, $code)['ok']);
        $new = $links->issueCustomerCode($customer)['code'];
        $this->assertFalse($links->linkCustomer(333, 333, null, $new)['ok']);
    }

    public function test_expired_and_replaced_codes_are_denied(): void
    {
        $customer = $this->customer();
        $links = app(TelegramAccountLinkService::class);
        $old = $links->issueCustomerCode($customer)['code'];
        $new = $links->issueCustomerCode($customer)['code'];
        $this->assertFalse($links->linkCustomer(111, 111, null, $old)['ok']);
        DB::table('telegram_customer_link_codes')->update(['expires_at' => now()->subMinute()]);
        $this->assertFalse($links->linkCustomer(111, 111, null, $new)['ok']);
        $this->assertDatabaseCount('telegram_customer_links', 0);
    }
}
