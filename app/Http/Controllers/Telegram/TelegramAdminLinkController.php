<?php

namespace App\Http\Controllers\Telegram;

use App\Http\Controllers\ApiController;
use App\Models\AuditLog;
use App\Models\TelegramLinkCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TelegramAdminLinkController extends ApiController
{
    public function createCode(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->is_active) {
            return $this->fail('គណនីមិនសកម្មទេ។', [], 403);
        }

        if (!$user->hasPermission('telegram.admin_access')) {
            return $this->fail(
                'អ្នកមិនមានសិទ្ធិប្រើ Telegram Admin Mode ទេ។',
                [],
                403
            );
        }

        $code = Str::upper(Str::random(12));
        $expiresAt = now()->addMinutes(5);

        DB::transaction(function () use ($user, $code, $expiresAt, $request) {
            TelegramLinkCode::where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            TelegramLinkCode::create([
                'user_id' => $user->id,
                'code_hash' => hash('sha256', $code),
                'expires_at' => $expiresAt,
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'user_name' => $user->name,
                'action' => 'TELEGRAM_ADMIN_LINK_CODE',
                'method' => 'POST',
                'route' => $request->path(),
                'entity_type' => 'users',
                'entity_id' => (string) $user->id,
                'status' => 'success',
                'response_code' => 200,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'metadata' => [
                    'purpose' => 'telegram_admin_link',
                    'expires_at' => $expiresAt->toISOString(),
                ],
            ]);
        });

        return $this->ok([
            'code' => $code,
            'expires_at' => $expiresAt->toISOString(),
            'expires_in_seconds' => 300,
        ], 'Admin Linking Code បានបង្កើតរួចរាល់។');
    }
}
