<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $customer = $request->user();

        if (!$customer instanceof Customer) {
            return response()->json([
                'message' => 'Customer authentication required.',
            ], 403);
        }

        if (strcasecmp(trim((string) $customer->status), 'Active') !== 0) {
            return response()->json([
                'message' => 'Customer account is inactive.',
            ], 403);
        }

        if (!$customer->hasUsableCustomerId()) {
            return response()->json([
                'message' => 'Customer account is unavailable.',
            ], 403);
        }

        return $next($request);
    }
}
