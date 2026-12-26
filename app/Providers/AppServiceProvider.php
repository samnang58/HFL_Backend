<?php

namespace App\Providers;

use App\Models\Package;
use App\Observers\PackageObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {

        $this->app->bind(
            \App\Services\ChinaWayBillRunImporter::class,
            \App\Services\ChinaWayBillBackgroundImporter::class
        );

    }

    public function boot(): void
    {

        \Illuminate\Support\Facades\RateLimiter::for(
            'hfl-china-run-status',
            static function (\Illuminate\Http\Request $request) {
                $user = $request->user();

                if (!$user instanceof \App\Models\User) {
                    abort(403);
                }

                $key = hash_hmac(
                    'sha256',
                    'china-run-status:' . $user->getKey(),
                    (string) config('app.key')
                );

                return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                    ->by($key);
            }
        );


        // Use explicit model identity instead of getAuthIdentifier().
        // Customer accounts use Eloquent models with Sanctum tokens.
        foreach ([
            'hfl-telegram-admin-link' => [5, 'staff'],
            'hfl-staff-avatar' => [15, 'staff'],
            'hfl-customer-prefix' => [10, 'staff'],
            'hfl-china-partner' => [20, 'partner'],
            'hfl-china-sync' => [3, 'staff'],
            'hfl-china-preview' => [10, 'staff'],
            'hfl-waybill-detail' => [10, 'staff'],
            'hfl-password-reset' => [5, 'staff'],
            'hfl-customer-avatar' => [10, 'customer'],
            'hfl-customer-telegram-code' => [5, 'customer'],
            'hfl-package-upload' => [15, 'staff'],
            'hfl-khqr-upload' => [5, 'staff'],
            'hfl-finance-export' => [10, 'staff'],
            'hfl-finance-closing' => [10, 'staff'],
            'hfl-invoice-void' => [10, 'staff'],
            'hfl-payment-create' => [30, 'staff'],
        ] as $name => [$attempts, $scope]) {
            \Illuminate\Support\Facades\RateLimiter::for(
                $name,
                static function (
                    \Illuminate\Http\Request $request
                ) use ($attempts, $scope, $name): array {
                    $actor = $request->user();

                    $allowed = $scope === 'customer'
                        ? $actor instanceof \App\Models\Customer
                        : $actor instanceof \App\Models\User;

                    if (!$allowed || $actor->getKey() === null) {
                        abort(403);
                    }

                    $key = hash_hmac(
                        'sha256',
                        serialize([
                            $name,
                            $scope,
                            (string) $actor->getKey(),
                        ]),
                        (string) config('app.key')
                    );

                    return [
                        \Illuminate\Cache\RateLimiting\Limit::perMinute(
                            $attempts
                        )->by($scope . ':' . $key),
                    ];
                }
            );
        }


        // Keep staff and customer login quotas independent.
        $loginLimits = static function (
            \Illuminate\Http\Request $request,
            string $scope,
            mixed $identifier,
            int $maxIdentifierBytes
        ): array {
            $ip = $request->ip() ?? 'unknown';

            // Group malformed identifiers without casting arrays
            // or storing arbitrary unbounded request values.
            $normalized = null;

            if (
                is_string($identifier) &&
                strlen($identifier) <= $maxIdentifierBytes
            ) {
                $normalized = mb_strtolower(
                    trim($identifier),
                    'UTF-8'
                );

                if ($normalized === '') {
                    $normalized = null;
                }
            }

            $key = static function (
                string $bucket,
                array $parts
            ) use ($scope): string {
                return $scope . ':' . $bucket . ':' . hash_hmac(
                    'sha256',
                    serialize($parts),
                    (string) config('app.key')
                );
            };

            return [
                \Illuminate\Cache\RateLimiting\Limit::perMinute(20)
                    ->by($key('ip', [$ip])),

                \Illuminate\Cache\RateLimiting\Limit::perMinute(5)
                    ->by($key('identifier-ip', [
                        $normalized,
                        $ip,
                    ])),
            ];
        };

        \Illuminate\Support\Facades\RateLimiter::for(
            'hfl-staff-login',
            static function (
                \Illuminate\Http\Request $request
            ) use ($loginLimits): array {
                return $loginLimits(
                    $request,
                    'staff',
                    $request->input('login')
                        ?? $request->input('email'),
                    1020
                );
            }
        );

        \Illuminate\Support\Facades\RateLimiter::for(
            'hfl-customer-login',
            static function (
                \Illuminate\Http\Request $request
            ) use ($loginLimits): array {
                return $loginLimits(
                    $request,
                    'customer',
                    $request->input('username'),
                    200
                );
            }
        );

        Package::observe(PackageObserver::class);
    }
}
