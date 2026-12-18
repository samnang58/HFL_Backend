<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class ChinaCustomerCodeController extends Controller
{
    /**
     * Read-only registered customer codes for an authorized partner.
     *
     * When enabled later, route MUST use:
     * auth:sanctum and throttle middleware.
     *
     * Do not register this route without security testing.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');

        $token = (
            $user && method_exists($user, 'currentAccessToken')
        ) ? $user->currentAccessToken() : null;

        // Reject sessions, anonymous requests, and wrong-scope tokens.
        if (
            !$user ||
            !($token instanceof PersonalAccessToken) ||
            $token->abilities !== ['china:customers:read'] ||
            !method_exists($user, 'getAttribute') ||
            $user->getAttribute('role') !== 'china_customer_api' ||
            !in_array(
                $user->getAttribute('is_active'),
                [true, 1, '1'],
                true
            )
        ) {
            return response()->json(
                ['message' => 'Forbidden'],
                403
            )->header('Cache-Control', 'private, no-store');
        }

        // Only assigned customer codes. No names or legacy IDs.
        $codes = DB::table('customers')
            ->whereNotNull('customer_code')
            ->orderBy('customer_code')
            ->limit(1001)
            ->pluck('customer_code');

        // Fail closed rather than returning a truncated export.
        if ($codes->count() > 1000) {
            return response()->json(
                ['message' => 'Export limit exceeded'],
                503
            )->header('Cache-Control', 'private, no-store');
        }

        // Existing scoped partner API remains read-only. Accept only public
        // customer codes whose alphanumeric prefix is registered in HFL.
        $allowedPrefixes = DB::table('customer_id_prefixes')
            ->pluck('prefix')->all();
        $seen = [];

        foreach ($codes as $code) {
            $valid = is_string($code)
                && strlen($code) <= 20
                && preg_match('/^[A-Z0-9]{3,20}$/D', $code) === 1;

            if ($valid) {
                $valid = false;
                foreach ($allowedPrefixes as $prefix) {
                    if (is_string($prefix)
                        && preg_match('/^[A-Z0-9]{2,8}$/D', $prefix) === 1
                        && str_starts_with($code, $prefix)
                        && preg_match('/^[A-Z0-9]{1,12}$/D', substr($code, strlen($prefix))) === 1) {
                        $valid = true;
                        break;
                    }
                }
            }

            if (!$valid || isset($seen[$code])) {
                return response()->json(
                    ['message' => 'Customer code verification failed'],
                    503
                )->header('Cache-Control', 'private, no-store');
            }

            $seen[$code] = true;
        }

        return response()->json([
            'version' => 1,
            'total' => $codes->count(),
            'customers' => $codes->map(
                fn ($code) => ['customer_code' => $code]
            )->values()->all(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
