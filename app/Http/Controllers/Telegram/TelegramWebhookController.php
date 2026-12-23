<?php

namespace App\Http\Controllers\Telegram;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Customer;
use App\Models\AuditLog;
use App\Models\Container;
use App\Models\TrackingEvent;
use App\Models\TelegramCustomerLink;
use App\Models\TelegramAdminLink;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramAccountLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TelegramWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        TelegramBotService $telegram,
        TelegramAccountLinkService $accountLink
    ): JsonResponse {
        $secret = config('services.telegram.webhook_secret');
        $providedSecret = $request->header(
            'X-Telegram-Bot-Api-Secret-Token',
            ''
        );

        if (
            !is_string($secret) ||
            $secret === '' ||
            !is_string($providedSecret) ||
            !hash_equals($secret, $providedSecret)
        ) {
            return response()->json(['ok' => false], 401);
        }

        $update = $request->validate([
            'update_id' => ['required', 'integer'],
            'message' => ['sometimes', 'array'],
            'message.chat.id' => ['sometimes', 'integer'],
            'message.chat.type' => ['sometimes', 'string', 'max:32'],
            'message.from.id' => ['sometimes', 'integer'],
            'message.from.username' => [
                'sometimes', 'nullable', 'string', 'max:255'
            ],
            'message.text' => [
                'sometimes', 'nullable', 'string', 'max:4096'
            ],
        ]);

        $message = $update['message'] ?? null;

        if (
            !is_array($message) ||
            !isset($message['chat']['id']) ||
            !is_string($message['text'] ?? null)
        ) {
            return response()->json(['ok' => true]);
        }

        // HFL Telegram account linking and private customer data
        // are available only in one-to-one private chats.
        if (($message['chat']['type'] ?? null) !== 'private') {
            return response()->json(['ok' => true]);
        }

        $chatId = $message['chat']['id'];
        $telegramUserId = $message['from']['id'] ?? null;
        $telegramUsername = isset($message['from']['username'])
            ? (string) $message['from']['username']
            : null;

        if (!$telegramUserId || (string) $chatId !== (string) $telegramUserId) {
            return response()->json(['ok' => true]);
        }
        $text = trim($message['text']);
        $parts = preg_split('/\s+/', $text, 2);
        $command = strtolower(explode('@', $parts[0] ?? '')[0]);
        $cacheKey = 'telegram:track:' . $chatId;

        $customerLink = TelegramCustomerLink::query()
            ->where('chat_id', $chatId)
            ->where('telegram_user_id', $telegramUserId)
            ->whereNotNull('verified_customer_id')
            ->first();

        if ($customerLink && !Customer::whereKey($customerLink->verified_customer_id)
            ->where('customer_id', $customerLink->customer_id)
            ->whereRaw('LOWER(TRIM(status)) = ?', ['active'])->exists()) {
            $customerLink = null;
        }

        $adminLink = TelegramAdminLink::query()
            ->where('chat_id', $chatId)
            ->where('telegram_user_id', $telegramUserId)
            ->first();

        $trackButton = '🔎 តាមដានទំនិញ';
        $packagesButton = '📦 កញ្ចប់ទំនិញរបស់ខ្ញុំ';
        $helpButton = '❓ ជំនួយ';
        $contactButton = '☎️ ទំនាក់ទំនង HFL';

        $keyboard = [
            'keyboard' => [
                [
                    ['text' => $trackButton],
                    ['text' => $packagesButton],
                ],
                [
                    ['text' => $helpButton],
                    ['text' => $contactButton],
                ],
            ],
            'resize_keyboard' => true,
            'is_persistent' => true,
            'input_field_placeholder' => 'ជ្រើសរើសមុខងារ HFL...',
        ];

        $adminKeyboard = [
            'keyboard' => [
                [
                    ['text' => '🔎 ស្វែងរក Tracking'],
                    ['text' => '👤 ស្វែងរក Customer'],
                ],
                [
                    ['text' => '❓ ជំនួយ Admin'],
                    ['text' => '🔄 Main Menu'],
                ],
            ],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];

        $adminCustomerKey = 'telegram:admin_customer:' . $chatId . ':' . $telegramUserId;

        try {
            if ($adminLink) {
                $adminUser = $adminLink->user;

                Cache::forget('telegram:link_customer:' . $chatId);

                if (
                    !$adminUser ||
                    !$adminUser->is_active ||
                    !$adminUser->hasPermission('telegram.admin_access')
                ) {
                    Cache::forget($adminCustomerKey);
                    $telegram->sendMessage(
                        $chatId,
                        "❌ អ្នកមិនមានសិទ្ធិប្រើ Telegram Admin Mode ទេ។",
                        ['remove_keyboard' => true]
                    );
                    return response()->json(['ok' => true]);
                }

                if ($text === '🔄 Main Menu') {
                    $command = '/start';
                } elseif ($text === '🔎 ស្វែងរក Tracking' || $command === '/track') {
                    $command = '/admin_track';
                    if ($text === '🔎 ស្វែងរក Tracking') {
                        $parts = [$command];
                    }
                } elseif ($text === '👤 ស្វែងរក Customer') {
                    $command = '/admin_customer';
                    $parts = [$command];
                } elseif ($text === '❓ ជំនួយ Admin' || $command === '/help') {
                    Cache::forget($adminCustomerKey);
                    $telegram->sendMessage(
                        $chatId,
                        "🔐 HFL ADMIN HELP\n\n"
                        . "/track - ស្វែងរក Tracking\n"
                        . "/admin_track TRACKING_NUMBER\n"
                        . "/admin_customer CUSTOMER_ID\n"
                        . "/start - Main Menu\n\n"
                        . "អ្នកអាចបញ្ចូល Tracking Number ដោយផ្ទាល់។",
                        $adminKeyboard
                    );
                    return response()->json(['ok' => true]);
                } elseif (
                    !str_starts_with($text, '/') &&
                    Cache::has($adminCustomerKey)
                ) {
                    $command = '/admin_customer';
                    $parts = [$command, $text];
                }
            }

            if ($command === '/start') {
                Cache::forget($adminCustomerKey);
                Cache::forget($cacheKey);

                if ($adminLink) {
                    Cache::forget('telegram:link_customer:' . $chatId);

                    $adminUser = $adminLink->user;

                    if (
                        !$adminUser ||
                        !$adminUser->is_active ||
                        !$adminUser->hasPermission('telegram.admin_access')
                    ) {
                        $telegram->sendMessage(
                            $chatId,
                            "❌ អ្នកមិនមានសិទ្ធិប្រើ Telegram Admin Mode ទេ។"
                        );
                    } else {
                        $telegram->sendMessage(
                            $chatId,
                            "🔐 HFL LOGISTICS — ADMIN MODE\n\n"
                            . "សូមស្វាគមន៍មកកាន់ HFL Logistics! 📦\n"
                            . "គឺជាប្រព័ន្ធ Telegram Bot ឆ្លាតវៃនៅកម្ពុជា 🤖\n\n"
                            . "✅ គណនី Admin បានភ្ជាប់រួចរាល់។\n\n"
                            . "អ្នកអាចបញ្ចូល Tracking Number ដោយផ្ទាល់។\n\n"
                            . "Welcome to HFL Logistics Admin!\n\n"
                            . "Your admin account is linked.\n"
                            . "Enter a tracking number to search for shipments.",
                            $adminKeyboard
                        );
                    }
                } elseif ($customerLink) {
                    Cache::forget('telegram:link_customer:' . $chatId);

                    $telegram->sendMessage(
                        $chatId,
                        "សូមស្វាគមន៍មកកាន់ HFL Logistics! 📦\n"
                        . "គឺជាប្រព័ន្ធ Telegram Bot ឆ្លាតវៃនៅកម្ពុជា 🤖\n\n"
                        . "✅ គណនី Customer ID: {$customerLink->customer_id} បានភ្ជាប់រួចរាល់។\n\n"
                        . "អ្នកអាចពិនិត្យកញ្ចប់ទំនិញ និងតាមដាន Tracking Number របស់អ្នកបាន។\n\n"
                        . "Welcome to HFL Logistics! 📦\n"
                        . "A smart Telegram Bot system in Cambodia 🤖\n\n"
                        . "✅ Your Customer ID: {$customerLink->customer_id} is already linked.\n\n"
                        . "You can check your parcels and track your shipments.",
                        $keyboard
                    );
                } else {
                    Cache::put(
                        'telegram:link_customer:' . $chatId,
                        true,
                        now()->addMinutes(10)
                    );

                    $telegram->sendMessage(
                        $chatId,
                        "សូមស្វាគមន៍មកកាន់ HFL Logistics! 📦\n"
                        . "គឺជាប្រព័ន្ធ Telegram Bot ឆ្លាតវៃនៅកម្ពុជា 🤖\n\n"
                        . "ចូល Customer Portal ហើយបង្កើត Telegram Linking Code។\n"
                        . "សូមបញ្ចូល Code នោះនៅទីនេះក្នុងរយៈពេល ៥ នាទី។\n\n"
                        . "Sign in to Customer Portal, generate a Telegram Linking Code and send it here within 5 minutes."
                    );
                }
            } elseif ($command === '/admin_link') {
                $code = trim($parts[1] ?? '');

                if ($code === '') {
                    $telegram->sendMessage(
                        $chatId,
                        "សូមបញ្ចូល Linking Code ដែលបង្កើតពី HFL System។\n"
                        . "ឧទាហរណ៍៖ /admin_link ABC123456789"
                    );
                } else {
                    $result = $accountLink->linkAdmin(
                        $chatId,
                        $telegramUserId,
                        $telegramUsername,
                        $code
                    );

                    $telegram->sendMessage($chatId, $result['message']);
                }
            } elseif ($command === '/admin_track') {
                Cache::forget($adminCustomerKey);
                $adminUser = $adminLink?->user;
                $trackingNumber = trim($parts[1] ?? '');

                if (
                    !$adminUser ||
                    !$adminUser->is_active ||
                    !$adminUser->hasPermission('telegram.admin_access')
                ) {
                    $telegram->sendMessage(
                        $chatId,
                        "❌ អ្នកមិនមានសិទ្ធិប្រើ Telegram Admin Mode ទេ។"
                    );
                } elseif ($trackingNumber === '') {
                    $telegram->sendMessage(
                        $chatId,
                        "🔎 សូមបញ្ចូល Tracking Number។\nPlease enter a tracking number.",
                        $adminKeyboard
                    );
                } elseif (strlen($trackingNumber) > 150) {
                    $telegram->sendMessage(
                        $chatId,
                        "សូមប្រើទម្រង់៖ /admin_track TRACKING_NUMBER"
                    );
                } else {
                    $this->sendTrackingResult(
                        $chatId,
                        $trackingNumber,
                        null,
                        $telegram,
                        $adminUser
                    );
                }
            } elseif ($command === '/admin_customer') {
                $adminUser = $adminLink?->user;

                if (
                    !$adminUser ||
                    !$adminUser->is_active ||
                    !$adminUser->hasPermission('telegram.admin_access')
                ) {
                    $telegram->sendMessage(
                        $chatId,
                        "❌ អ្នកមិនមានសិទ្ធិប្រើ Telegram Admin Mode ទេ។"
                    );
                } else {
                    $targetCustomerId = strtoupper(trim($parts[1] ?? ''));

                    if ($targetCustomerId === '') {
                        Cache::put(
                            $adminCustomerKey,
                            true,
                            now()->addMinutes(10)
                        );
                        $telegram->sendMessage(
                            $chatId,
                            "👤 សូមបញ្ចូល Customer ID។\nPlease enter a Customer ID.",
                            $adminKeyboard
                        );
                    } elseif (
                        !preg_match('/^[A-Z0-9_-]{3,40}$/', $targetCustomerId)
                    ) {
                        $telegram->sendMessage(
                            $chatId,
                            "សូមប្រើទម្រង់៖ /admin_customer HFL4002"
                        );
                    } else {
                        Cache::forget($adminCustomerKey);
                        $customer = Customer::where(
                            'customer_id',
                            $targetCustomerId
                        )->first();

                        AuditLog::create([
                            'user_id' => $adminUser->id,
                            'user_name' => $adminUser->name,
                            'action' => 'TELEGRAM_ADMIN_VIEW_CUSTOMER',
                            'method' => 'TELEGRAM',
                            'route' => 'telegram/webhook',
                            'entity_type' => 'customers',
                            'entity_id' => $targetCustomerId,
                            'status' => 'success',
                            'metadata' => [
                                'telegram_chat_id' => (string) $chatId,
                                'telegram_username' => $message['from']['username'] ?? null,
                            ],
                        ]);

                        if (!$customer) {
                            $telegram->sendMessage(
                                $chatId,
                                "❌ រកមិនឃើញ Customer ID: {$targetCustomerId}"
                            );
                        } else {
                            $packages = Package::where(
                                'customer_id',
                                $customer->customer_id
                            )
                                ->orderByDesc('created_at')
                                ->limit(20)
                                ->get([
                                    'package_id',
                                    'code',
                                    'tracking_number',
                                    'hfl_package_code',
                                    'product_name',
                                    'status',
                                    'china_container_number',
                                    'eta',
                                ]);

                            $reply = "🔐 HFL ADMIN MODE\n"
                                . "👤 Customer ID: {$customer->customer_id}\n"
                                . "ឈ្មោះ៖ {$customer->full_name}\n"
                                . "ស្ថានភាព៖ {$customer->status}\n"
                                . "កញ្ចប់ដែលបង្ហាញ៖ {$packages->count()}\n\n";

                            foreach ($packages as $index => $package) {
                                $code = $package->tracking_number
                                    ?: $package->hfl_package_code
                                    ?: $package->code
                                    ?: $package->package_id;

                                $reply .= ($index + 1) . ". {$code}\n"
                                    . "   ផលិតផល៖ " . ($package->product_name ?: 'N/A') . "\n"
                                    . "   ស្ថានភាព៖ " . ($package->status ?: 'N/A') . "\n";

                                if ($package->china_container_number) {
                                    $reply .= "   Container៖ {$package->china_container_number}\n";
                                }

                                if ($package->eta) {
                                    $reply .= "   ETA៖ {$package->eta}\n";
                                }

                                $reply .= "\n";
                            }

                            if ($packages->isEmpty()) {
                                $reply .= "មិនទាន់មានកញ្ចប់ទំនិញទេ។";
                            } elseif ($packages->count() === 20) {
                                $reply .= "បង្ហាញត្រឹម ២០ កញ្ចប់ចុងក្រោយ។";
                            }

                            foreach (mb_str_split($reply, 3500, 'UTF-8') as $chunk) {
                                $telegram->sendMessage($chatId, $chunk);
                            }
                        }
                    }
                }
            } elseif ($command === '/help' || str_contains($text, 'ជំនួយ')) {
                $telegram->sendMessage(
                    $chatId,
                    "📦 HFL Smart Logistics\n\n"
                    . "/track - តាមដានទំនិញ\n"
                    . "អ្នកអាចវាយ /track តាមដោយ Tracking Number "
                    . "ឬវាយ /track រួចផ្ញើលេខកញ្ចប់ក្នុងសារបន្ទាប់។\n\n"
                    . "/my_packages - កញ្ចប់ទំនិញរបស់ខ្ញុំ\n"
                    . "/contact - ទំនាក់ទំនងក្រុមការងារ\n\n"
                    . "អ្នកក៏អាចចុចប៊ូតុងក្នុងម៉ឺនុយខាងក្រោមបានដែរ។",
                    $keyboard
                );
            } elseif ($command === '/track' || str_contains($text, 'តាមដានទំនិញ')) {
                if (!$customerLink) {
                    $telegram->sendMessage(
                        $chatId,
                        "សូមវាយ /start ហើយភ្ជាប់គណនីដោយ Linking Code ពី Customer Portal។"
                    );
                    return response()->json(['ok' => true]);
                }

                $trackingNumber = trim($parts[1] ?? '');

                if ($trackingNumber === '') {
                    Cache::put(
                        $cacheKey,
                        true,
                        now()->addMinutes(10)
                    );

                    $telegram->sendMessage(
                        $chatId,
                        "🔎 សូមផ្ញើ Tracking Number របស់អ្នក។\n"
                        . "ឧទាហរណ៍៖ HFL00001 ឬលេខកូដកញ្ចប់របស់អ្នក។\n\n"
                        . "សំណើនេះមានសុពលភាព 10 នាទី។"
                    );
                } else {
                    Cache::forget($cacheKey);
                    $this->sendTrackingResult(
                        $chatId,
                        $trackingNumber,
                        $customerLink->customer_id,
                        $telegram
                    );
                }
            } elseif ($command === '/my_packages' || str_contains($text, 'កញ្ចប់ទំនិញរបស់ខ្ញុំ')) {
                if (!$customerLink) {
                    $telegram->sendMessage(
                        $chatId,
                        "សូមវាយ /start ហើយភ្ជាប់គណនីដោយ Linking Code ពី Customer Portal។"
                    );
                    return response()->json(['ok' => true]);
                }

                Cache::forget($cacheKey);
                $this->sendCustomerPackages(
                    $chatId,
                    $customerLink->customer_id,
                    $telegram
                );
            } elseif ($command === '/contact' || str_contains($text, 'ទំនាក់ទំនង HFL')) {
                $telegram->sendMessage(
                    $chatId,
                    "☎️ ទំនាក់ទំនង HFL Logistics\n\n"
                    . "សូមជ្រើសរើសបុគ្គលិកសេវាកម្មអតិថិជន៖\n\n"
                    . "1️⃣ HFL Customer Service\n"
                    . "📱 Phone: 086 817 718\n"
                    . "🔗 https://t.me/hfllogistics_customer_service\n\n"
                    . "2️⃣ Pich Customer Service\n"
                    . "📱 Phone: 088 624 8887\n"
                    . "🔗 https://t.me/Pich_customerservice\n\n"
                    . "3️⃣ Nith Customer Service\n"
                    . "📱 Phone: 086 298 922\n"
                    . "🔗 https://t.me/hflcustomerservice_nith\n\n"
                    . "HFL Smart Logistics — យើងខ្ញុំរីករាយ "
                    . "ក្នុងការជួយដោះស្រាយបញ្ហារបស់អ្នក។",
                    $keyboard
                );
            } elseif (
                !str_starts_with($text, '/') &&
                Cache::has('telegram:link_customer:' . $chatId)
            ) {
                $result = $accountLink->linkCustomer(
                    $chatId,
                    $telegramUserId,
                    $telegramUsername,
                    $text
                );

                if ($result['ok']) {
                    Cache::forget('telegram:link_customer:' . $chatId);
                    Cache::forget($cacheKey);
                }

                $telegram->sendMessage($chatId, $result['message'], $keyboard);
            } elseif (!str_starts_with($text, '/')) {
                Cache::forget($cacheKey);

                if ($adminLink) {
                    $adminUser = $adminLink->user;

                    if (
                        !$adminUser ||
                        !$adminUser->is_active ||
                        !$adminUser->hasPermission('telegram.admin_access')
                    ) {
                        $telegram->sendMessage(
                            $chatId,
                            "❌ អ្នកមិនមានសិទ្ធិប្រើ Telegram Admin Mode ទេ។"
                        );
                    } else {
                        $this->sendTrackingResult(
                            $chatId,
                            $text,
                            null,
                            $telegram,
                            $adminUser
                        );
                    }
                } elseif ($customerLink) {
                    $this->sendTrackingResult(
                        $chatId,
                        $text,
                        $customerLink->customer_id,
                        $telegram
                    );
                } else {
                    $telegram->sendMessage(
                        $chatId,
                        "សូមវាយ /start ហើយភ្ជាប់គណនីដោយ Linking Code ពី Customer Portal។"
                    );
                    return response()->json(['ok' => true]);
                }
            } else {
                $telegram->sendMessage(
                    $chatId,
                    "សូមវាយ /start ដើម្បីមើលមុខងារ Bot "
                    . "ឬ /track ដើម្បីតាមដានទំនិញ។"
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Telegram webhook processing failed', [
                'update_id' => $update['update_id'],
                'exception' => get_class($e),
            ]);

            try {
                $telegram->sendMessage(
                    $chatId,
                    "សូមអភ័យទោស! ប្រព័ន្ធមានបញ្ហាបណ្តោះអាសន្ន។ "
                    . "សូមសាកល្បងម្តងទៀតនៅពេលក្រោយ។"
                );
            } catch (\Throwable $sendError) {
                Log::warning('Telegram error reply failed', [
                    'update_id' => $update['update_id'],
                    'exception' => get_class($sendError),
                ]);
            }
        }

        return response()->json(['ok' => true]);
    }

    private function sendCustomerPackages(
        int|string $chatId,
        string $customerId,
        TelegramBotService $telegram
    ): void {
        $packages = Package::query()
            ->where('customer_id', $customerId)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get([
                'package_id',
                'code',
                'tracking_number',
                'hfl_package_code',
                'product_name',
                'status',
                'china_container_number',
                'eta',
            ]);

        if ($packages->isEmpty()) {
            $telegram->sendMessage(
                $chatId,
                "📦 មិនទាន់មានកញ្ចប់ទំនិញសម្រាប់ Customer ID: {$customerId} ទេ។"
            );
            return;
        }

        $reply = "📦 កញ្ចប់ទំនិញរបស់អ្នក\n"
            . "👤 Customer ID: {$customerId}\n"
            . "សរុបបង្ហាញ៖ {$packages->count()} កញ្ចប់"
            . ($packages->count() === 30 ? " (បង្ហាញ ៣០ កញ្ចប់ចុងក្រោយ)" : "")
            . "\n\n";

        foreach ($packages as $index => $package) {
            $code = $package->tracking_number
                ?: $package->hfl_package_code
                ?: $package->code
                ?: $package->package_id;

            $reply .= ($index + 1) . ". 📦 {$code}\n"
                . "   ផលិតផល៖ " . ($package->product_name ?: 'មិនមានព័ត៌មាន') . "\n"
                . "   ស្ថានភាព៖ " . ($package->status ?: 'មិនទាន់មានស្ថានភាព') . "\n";

            if ($package->china_container_number) {
                $reply .= "   Container៖ {$package->china_container_number}\n";
            }

            if ($package->eta) {
                $reply .= "   ETA៖ {$package->eta}\n";
            }

            $reply .= "\n";
        }

        foreach (mb_str_split($reply, 3500, 'UTF-8') as $chunk) {
            $telegram->sendMessage($chatId, $chunk);
        }
    }

    private function sendTrackingResult(
        int|string $chatId,
        string $trackingNumber,
        ?string $customerId,
        TelegramBotService $telegram,
        ?\App\Models\User $adminUser = null
    ): void {
        $trackingNumber = trim($trackingNumber);

        if ($trackingNumber === '' || strlen($trackingNumber) > 150) {
            $telegram->sendMessage(
                $chatId,
                "❌ Tracking Number មិនត្រឹមត្រូវទេ។ "
                . "សូមពិនិត្យហើយសាកល្បងម្តងទៀត។"
            );
            return;
        }

        $packageQuery = Package::with([
            'containers.shipment',
            'containers.trackingEvents',
        ])
            ->where(function ($query) use ($trackingNumber) {
                $query->where('tracking_number', $trackingNumber)
                    ->orWhere('china_waybill_number', $trackingNumber)
                    ->orWhere('hfl_package_code', $trackingNumber)
                    ->orWhere('china_container_number', $trackingNumber)
                    ->orWhere('package_id', $trackingNumber)
                    ->orWhere('code', $trackingNumber);
            });

        if ($customerId !== null) {
            $packageQuery->where('customer_id', $customerId);
        }

        $package = $packageQuery->first();

        if (!$package) {
            if ($adminUser) {
                AuditLog::create([
                    'user_id' => $adminUser->id,
                    'user_name' => $adminUser->name,
                    'action' => 'TELEGRAM_ADMIN_VIEW_TRACKING',
                    'method' => 'TELEGRAM',
                    'route' => 'telegram/webhook',
                    'entity_type' => 'packages',
                    'entity_id' => $trackingNumber,
                    'status' => 'not_found',
                    'metadata' => [
                        'tracking_number' => $trackingNumber,
                        'target_customer_id' => null,
                        'telegram_chat_id' => (string) $chatId,
                        'telegram_username' => $adminUser->telegram_username ?? null,
                    ],
                ]);
            }
            $telegram->sendMessage(
                $chatId,
                "❌ រកមិនឃើញកញ្ចប់នេះទេ។\n\n"
                . "លេខដែលបានស្វែងរក៖ {$trackingNumber}\n"
                . "សូមពិនិត្យ Tracking Number ហើយសាកល្បងម្តងទៀត។"
            );
            return;
        }

        if ($adminUser) {
            AuditLog::create([
                'user_id' => $adminUser->id,
                'user_name' => $adminUser->name,
                'action' => 'TELEGRAM_ADMIN_VIEW_TRACKING',
                'method' => 'TELEGRAM',
                'route' => 'telegram/webhook',
                'entity_type' => 'packages',
                'entity_id' => (string) $package->package_id,
                'status' => 'success',
                'metadata' => [
                    'tracking_number' => $trackingNumber,
                    'target_customer_id' => $package->customer_id,
                    'package_id' => $package->package_id,
                    'telegram_chat_id' => (string) $chatId,
                ],
            ]);
        }

        // Match the existing Tracking API's active-container selection.
        $container = $package->containers
            ->first(fn ($item) => is_null($item->pivot?->unloaded_at))
            ?? $package->containers->first();

        // Support older/imported packages without a pivot record.
        if (!$container && $package->china_container_number) {
            $container = Container::with([
                'shipment',
                'trackingEvents',
            ])
                ->where(
                    'container_number',
                    $package->china_container_number
                )
                ->first();
        }

        $packageEvents = TrackingEvent::forPackage($package)
            ->orderBy('event_at')
            ->orderBy('id')
            ->get();

        $containerEvents = $container?->trackingEvents
            ? $container->trackingEvents
                ->sortBy(fn ($event) => [
                    $event->event_date?->timestamp ?? 0,
                    $event->id,
                ])
                ->values()
            : collect();

        $latestContainerEvent = $containerEvents->last();

        $transportStatuses = [
            'Pending',
            'Loading',
            'Departed China',
            'In Transit',
            'Cambodia Port',
            'Customs',
            'Cambodia Warehouse',
            'Received',
            'Delivered',
        ];

        $latestPackageTransportEvent = $packageEvents
            ->filter(fn ($event) => in_array(
                (string) $event->status,
                $transportStatuses,
                true
            ))
            ->last();

        $packageMovementIsLatest = false;

        if ($latestPackageTransportEvent) {
            if (!$latestContainerEvent?->event_date) {
                $packageMovementIsLatest = true;
            } elseif ($latestPackageTransportEvent->event_at) {
                $packageMovementIsLatest =
                    $latestPackageTransportEvent->event_at
                        ->gt($latestContainerEvent->event_date);
            }
        }

        $containerStatus = $latestContainerEvent?->status
            ?: $container?->status;

        $containerLocation = $latestContainerEvent?->location
            ?: $container?->current_location;

        $status = $packageMovementIsLatest
            ? $latestPackageTransportEvent->status
            : ($containerStatus ?: $package->status ?: 'មិនទាន់មានស្ថានភាព');

        $location = $packageMovementIsLatest
            ? ($latestPackageTransportEvent->location
                ?: $containerLocation
                ?: $package->warehouse_location)
            : ($containerLocation
                ?: $package->warehouse_location
                ?: 'មិនទាន់មានព័ត៌មាន');

        $product = $package->product_name ?: 'មិនមានឈ្មោះផលិតផល';

        $reply =
            "📦 HFL LOGISTICS — TRACKING\n\n"
            . "👤 Customer ID: {$package->customer_id}\n"
            . "🔢 Tracking Number: "
            . ($package->tracking_number ?: $package->package_id)
            . "\n"
            . "📦 HFL Package Code: "
            . ($package->hfl_package_code ?: $package->code ?: 'N/A')
            . "\n"
            . "🛍 ផលិតផល: {$product}\n"
            . "📍 ទីតាំង: {$location}\n"
            . "🚚 ស្ថានភាព: {$status}\n";

        if ($container?->container_number) {
            $reply .= "🚢 Container: {$container->container_number}\n";
        }

        if ($container?->estimated_arrival) {
            $reply .= "📅 ETA: "
                . $container->estimated_arrival->format('d/m/Y')
                . "\n";
        }

        // Merge container movement history with later package events.
        $timeline = $containerEvents->map(function ($event) use ($container) {
            return [
                'status' => $event->status,
                'location' => $event->location,
                'note' => $event->remarks,
                'event_at' => $event->event_date?->toISOString(),
                'source' => 'container',
                'id' => $event->id,
            ];
        });

        $laterPackageEvents = $packageEvents->filter(
            function ($event) use ($latestContainerEvent) {
                if (!$latestContainerEvent?->event_date || !$event->event_at) {
                    return true;
                }

                return $event->event_at->gt(
                    $latestContainerEvent->event_date
                );
            }
        );

        $timeline = $timeline->concat(
            $laterPackageEvents->map(function ($event) {
                return [
                    'status' => $event->status,
                    'location' => $event->location,
                    'note' => $event->note,
                    'event_at' => $event->event_at?->toISOString(),
                    'source' => 'package',
                    'id' => $event->id,
                ];
            })
        );

        $recentEvents = $timeline
            ->sortBy(fn ($event) => [
                $event['event_at'] ?? '',
                $event['id'],
            ])
            ->reverse()
            ->take(5);

        if ($recentEvents->isNotEmpty()) {
            $reply .= "\n🕒 ប្រវត្តិដឹកជញ្ជូន៖\n";

            foreach ($recentEvents as $event) {
                $date = $event['event_at']
                    ? \Illuminate\Support\Carbon::parse(
                        $event['event_at']
                    )->format('d/m/Y H:i')
                    : 'មិនមានកាលបរិច្ឆេទ';

                $reply .= "\n• " . ($event['status'] ?: 'មិនមានស្ថានភាព');

                if ($event['location']) {
                    $reply .= " — {$event['location']}";
                }

                $reply .= "\n  {$date}";

                if ($event['note']) {
                    $reply .= "\n  {$event['note']}";
                }

                $reply .= "\n";
            }
        } else {
            $reply .= "\nℹ️ មិនទាន់មានប្រវត្តិ Tracking បន្ថែមទេ។";
        }

        $telegram->sendMessage($chatId, $reply);

        // Send a package image if a valid public image URL exists.
        $images = array_merge(
            is_array($package->product_images)
                ? $package->product_images : [],
            is_array($package->custom_images)
                ? $package->custom_images : []
        );

        $urls = [];
        $collectUrls = function ($value) use (&$collectUrls, &$urls) {
            if (is_string($value)) {
                if (
                    filter_var($value, FILTER_VALIDATE_URL) &&
                    in_array(
                        strtolower((string) parse_url($value, PHP_URL_SCHEME)),
                        ['http', 'https'],
                        true
                    )
                ) {
                    $urls[] = $value;
                }
                return;
            }

            if (is_array($value)) {
                foreach ($value as $item) {
                    $collectUrls($item);
                }
            }
        };

        $collectUrls($images);
        $photoUrl = $urls[0] ?? null;

        if ($photoUrl) {
            try {
                $telegram->sendPhoto(
                    $chatId,
                    $photoUrl,
                    '📦 រូបភាពកញ្ចប់: ' . $trackingNumber
                );
            } catch (\Throwable $e) {
                Log::warning('Telegram package photo failed', [
                    'package_id' => $package->package_id,
                    'exception' => get_class($e),
                ]);
            }
        }
    }
}
