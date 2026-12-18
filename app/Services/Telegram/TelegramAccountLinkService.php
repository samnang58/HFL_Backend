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
    public function linkCustomer(
        int|string $chatId,
        int|string $telegramUserId,
        ?string $username,
        string $customerId
    ): array {
        $customerId = strtoupper(trim($customerId));

        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $customerId)) {
            return ['ok' => false, 'message' => 'Customer ID មិនត្រឹមត្រូវទេ។'];
        }

        return DB::transaction(function () use (
            $chatId,
            $telegramUserId,
            $username,
            $customerId
        ) {
            $customer = Customer::where('customer_id', $customerId)
                ->lockForUpdate()
                ->first();

            if (!$customer || strtolower(trim((string) $customer->status)) !== 'active') {
                return [
                    'ok' => false,
                    'message' => 'រកមិនឃើញ Customer ID ឬគណនីមិនសកម្មទេ។ សូមទាក់ទង HFL។',
                ];
            }

            if (TelegramAdminLink::where('chat_id', (string) $chatId)->exists()) {
                return [
                    'ok' => false,
                    'message' => 'Telegram គណនីនេះបានភ្ជាប់ជា Admin រួចហើយ។ មិនអាចប្រើជាគណនី Customer បានទេ។',
                ];
            }

            $byCustomer = TelegramCustomerLink::where(
                'customer_id',
                $customerId
            )->lockForUpdate()->first();

            $byChat = TelegramCustomerLink::where(
                'chat_id',
                (string) $chatId
            )->lockForUpdate()->first();

            if ($byCustomer || $byChat) {
                if (
                    $byCustomer &&
                    $byChat &&
                    $byCustomer->id === $byChat->id
                ) {
                    return [
                        'ok' => true,
                        'message' => 'គណនី Customer របស់អ្នកបានភ្ជាប់រួចហើយ។',
                    ];
                }

                return [
                    'ok' => false,
                    'message' => 'Customer ID ឬ Telegram គណនីនេះបានភ្ជាប់រួចហើយ។ សូមទាក់ទង HFL ដើម្បីស្នើសុំ Reset។',
                ];
            }

            TelegramCustomerLink::create([
                'customer_id' => $customerId,
                'chat_id' => (string) $chatId,
                'telegram_user_id' => (string) $telegramUserId,
                'telegram_username' => $username,
                'linked_at' => now(),
            ]);

            return [
                'ok' => true,
                'message' => "ភ្ជាប់គណនីបានជោគជ័យ! ✅\nCustomer ID: {$customerId}\nឥឡូវអ្នកអាចពិនិត្យកញ្ចប់ទំនិញរបស់អ្នកបានហើយ។",
            ];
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
