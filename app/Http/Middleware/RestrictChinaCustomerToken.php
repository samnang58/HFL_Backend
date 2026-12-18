<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class RestrictChinaCustomerToken
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        // This exact draft receiver validates its own independent opaque token.
        // Do not resolve it against the staff/customer Sanctum token table.
        if ($request->isMethod('POST') && $request->path() === 'api/v1/yangcheng/events') {
            return $next($request);
        }

        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            $token = PersonalAccessToken::findToken($bearer);

            if ($token instanceof PersonalAccessToken) {
                $owner = $token->tokenable;
                $abilities = $token->abilities ?? [];
                $path = $request->path();

                $exportPath = 'api/partner/china/customer-codes';
                $validatePath = 'api/partner/china/customers/validate';

                // Resolve the monitor's bearer owner before auth/throttle: customers
                // have their own token model, not a staff authentication identity.
                if (
                    in_array($path, [$exportPath, $validatePath, 'api/v1/china-sync/yangcheng-monitor'], true) &&
                    !($owner instanceof User)
                ) {
                    return $this->forbidden();
                }

                $partner = $owner instanceof User &&
                    $owner->role === 'china_customer_api';

                $scoped =
                    in_array('china:customers:read', $abilities, true) ||
                    in_array('china:customers:validate', $abilities, true);

                if ($partner || $scoped) {
                    if (!$partner || !$owner->is_active) {
                        return $this->forbidden();
                    }

                    $allowed =
                        (
                            $abilities === ['china:customers:read'] &&
                            $request->isMethod('GET') &&
                            $path === $exportPath
                        ) ||
                        (
                            $abilities === ['china:customers:validate'] &&
                            $request->isMethod('POST') &&
                            $path === $validatePath
                        );

                    if (!$allowed) {
                        return $this->forbidden();
                    }
                }
            }
        }

        return $next($request);
    }

    private function forbidden(): Response
    {
        return response()->json(
            ['message' => 'Forbidden'],
            403
        )->header('Cache-Control', 'private, no-store');
    }
}
