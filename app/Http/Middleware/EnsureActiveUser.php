<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (!$user instanceof User) {
            return response()->json([
                'message' => 'Staff authentication required.',
            ], 403);
        }

        if (!$user->is_active) {
            return response()->json([
                'message' => 'Account is disabled. Contact Super Admin.',
            ], 403);
        }

        return $next($request);
    }
}
