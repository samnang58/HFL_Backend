<?php

namespace App\Services\Telegram;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\TelegramAdminLink;
use App\Models\TelegramCustomerLink;
use App\Models\TelegramLinkCode;
use Illuminate\Support\Facades\DB;

class TelegramAccountLinkService
{
    public function issueCustomerCode(Customer $customer): array
    {
        return DB::transaction(function () use ($customer) {
            $customer = Customer::whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($customer->hasUsableCustomerId() && strcasecmp(trim((string) $customer->status), 'active') === 0, 403);
            $code = strtoupper(bin2hex(random_bytes(12)));
            $expires = now()->addMinutes(5);
            DB::table('telegram_customer_link_codes')->updateOrInsert(
                ['customer_pk' => $customer->getKey()],
                ['code_hash' => hash('sha256', $code), 'expires_at' => $expires, 'consumed_at' => null]
            );
            return ['code' => $code, 'expires_at' => $expires->toIso8601String()];
        });
    }

    public function linkCustomer(
        int|string $chatId,
        int|string $telegramUserId,
        ?string $username,
        string $code
    ): array {
        $code = strtoupper(trim($code));
        $invalid = ['ok' => false, 'message' => 'Linking Code មិនត្រឹមត្រូវ ឬផុតកំណត់។ សូមបង្កើត Code ថ្មីក្នុង Customer Portal។'];
        if (!preg_match('/^[A-F0-9]{24}$/D', $code) || (string) $chatId !== (string) $telegramUserId) {
            return $invalid;
        }

        $hash = hash('sha256', $code);
        return DB::transaction(function () use ($hash, $chatId, $telegramUserId, $username, $invalid) {
            $candidate = DB::table('telegram_customer_link_codes')->where('code_hash', $hash)->first();
            if (!$candidate) {
                return $invalid;
            }
            $customer = Customer::whereKey($candidate->customer_pk)->lockForUpdate()->first();
            $valid = DB::table('telegram_customer_link_codes')
                ->where('customer_pk', $candidate->customer_pk)->where('code_hash', $hash)
                ->whereNull('consumed_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if (!$valid || !$customer || !$customer->hasUsableCustomerId()
                || strcasecmp(trim((string) $customer->status), 'active') !== 0) {
                return $invalid;
            }
            if (TelegramAdminLink::where('chat_id', (string) $chatId)->exists()) {
                return $invalid;
            }

            $byCustomer = TelegramCustomerLink::where('customer_id', $customer->customer_id)->lockForUpdate()->first();
            $byChat = TelegramCustomerLink::where('chat_id', (string) $chatId)->lockForUpdate()->first();
            $byVerified = TelegramCustomerLink::where('verified_customer_id', $customer->getKey())->lockForUpdate()->first();

            if (($byChat && (!$byCustomer || $byChat->id !== $byCustomer->id))
                || ($byVerified && (!$byCustomer || $byVerified->id !== $byCustomer->id))
                || ($byCustomer && $byCustomer->verified_customer_id !== null
                    && ((string) $byCustomer->verified_customer_id !== (string) $customer->getKey()
                        || (string) $byCustomer->chat_id !== (string) $chatId
                        || (string) $byCustomer->telegram_user_id !== (string) $telegramUserId))) {
                return ['ok' => false, 'message' => 'Account already linked. សូមទាក់ទង HFL ដើម្បី Reset។'];
            }

            $link = $byCustomer ?? new TelegramCustomerLink();
            $link->fill([
                'customer_id' => $customer->customer_id,
                'verified_customer_id' => $customer->getKey(),
                'chat_id' => (string) $chatId,
                'telegram_user_id' => (string) $telegramUserId,
                'telegram_username' => $username,
                'linked_at' => now(),
            ])->save();
            DB::table('telegram_customer_link_codes')->where('customer_pk', $customer->getKey())
                ->update(['consumed_at' => now()]);
            return ['ok' => true, 'message' => 'ភ្ជាប់គណនីបានជោគជ័យ! ✅ ឥឡូវអ្នកអាចតាមដានទំនិញរបស់អ្នកបាន។'];
        });
    }

    public function linkAdmin(
        int|string $chatId,
        int|string $telegramUserId,
        ?string $username,
        string $code
    ): array {
        $hash = hash('sha256', strtoupper(trim($code)));

        return DB::transaction(function () use (
            $chatId,
            $telegramUserId,
            $username,
            $hash
        ) {
            $linkCode = TelegramLinkCode::where('code_hash', $hash)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (!$linkCode) {
                return [
                    'ok' => false,
                    'message' => 'Linking Code មិនត្រឹមត្រូវ ឬផុតកំណត់ហើយ។ សូមបង្កើត Code ថ្មីក្នុង HFL System។',
                ];
            }

            $user = \App\Models\User::whereKey($linkCode->user_id)
                ->lockForUpdate()
                ->first();

            if (
                !$user ||
                !$user->is_active ||
                !$user->hasPermission('telegram.admin_access')
            ) {
                $linkCode->update(['consumed_at' => now()]);

                return [
                    'ok' => false,
                    'message' => 'គណនី Admin មិនសកម្ម ឬមិនមាន Permission Telegram Admin Access ទេ។',
                ];
            }

            if (TelegramCustomerLink::where('chat_id', (string) $chatId)->exists()) {
                return [
                    'ok' => false,
                    'message' => 'Telegram គណនីនេះបានភ្ជាប់ជា Customer រួចហើយ។ មិនអាចប្រើជា Admin បានទេ។',
                ];
            }

            $existingUserLink = TelegramAdminLink::where(
                'user_id',
                $user->id
            )->lockForUpdate()->first();

            $existingChatLink = TelegramAdminLink::where(
                'chat_id',
                (string) $chatId
            )->lockForUpdate()->first();

            if ($existingUserLink || $existingChatLink) {
                if (
                    $existingUserLink &&
                    $existingChatLink &&
                    $existingUserLink->id === $existingChatLink->id
                ) {
                    $linkCode->update(['consumed_at' => now()]);

                    return [
                        'ok' => true,
                        'message' => 'Telegram Admin គណនីនេះបានភ្ជាប់រួចហើយ។',
                    ];
                }

                return [
                    'ok' => false,
                    'message' => 'Admin ឬ Telegram Chat នេះបានភ្ជាប់រួចហើយ។ សូមទាក់ទង Super Admin។',
                ];
            }

            $linkCode->update(['consumed_at' => now()]);

            TelegramAdminLink::create([
                'user_id' => $user->id,
                'chat_id' => (string) $chatId,
                'telegram_user_id' => (string) $telegramUserId,
                'telegram_username' => $username,
                'linked_at' => now(),
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'user_name' => $user->name,
                'action' => 'TELEGRAM_ADMIN_LINKED',
                'method' => 'TELEGRAM',
                'route' => 'telegram/webhook',
                'entity_type' => 'users',
                'entity_id' => (string) $user->id,
                'status' => 'success',
                'response_code' => 200,
                'metadata' => [
                    'purpose' => 'telegram_admin_link',
                    'telegram_chat_id' => (string) $chatId,
                ],
            ]);

            return [
                'ok' => true,
                'message' => 'ភ្ជាប់ Telegram Admin បានជោគជ័យ! ✅',
            ];
        });
    }
}
