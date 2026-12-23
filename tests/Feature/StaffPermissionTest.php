<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(
        string $role = 'Sales',
        array $permissions = [],
        bool $active = true
    ): User {
        return User::create([
            'name' => 'Security Test Staff',
            'email' => uniqid('security-test-') . '@example.com',
            'password' => bcrypt('test-password-123'),
            'role' => $role,
            'permissions' => $permissions,
            'is_active' => $active,
        ]);
    }

    public function test_non_staff_model_is_rejected_by_all_staff_guards(): void
    {
        // Synthetic model: even staff-like attributes must not
        // allow a customer to pass a staff authorization guard.
        $customer = new \App\Models\Customer();

        $customer->forceFill([
            'is_active' => true,
            'role' => 'Super Admin',
        ]);

        $request = \Illuminate\Http\Request::create(
            '/synthetic-staff-test'
        );

        $request->setUserResolver(
            fn () => $customer
        );

        $next = fn ($request) =>
            response()->json(['allowed' => true]);

        $active = new \App\Http\Middleware\EnsureActiveUser();
        $permission = new \App\Http\Middleware\EnsurePermission();
        $admin = new \App\Http\Middleware\EnsureSuperAdmin();

        $this->assertSame(
            403,
            $active->handle($request, $next)->getStatusCode()
        );

        $this->assertSame(
            403,
            $permission->handle(
                $request,
                $next,
                'dashboard.view'
            )->getStatusCode()
        );

        $this->assertSame(
            403,
            $admin->handle($request, $next)->getStatusCode()
        );
    }

    public function test_inactive_super_admin_is_rejected_by_all_staff_guards(): void
    {
        $user = $this->makeStaff(
            'Super Admin',
            [],
            false
        );

        $request = \Illuminate\Http\Request::create(
            '/synthetic-staff-test'
        );

        $request->setUserResolver(
            fn () => $user
        );

        $next = fn ($request) =>
            response()->json(['allowed' => true]);

        $active = new \App\Http\Middleware\EnsureActiveUser();
        $permission = new \App\Http\Middleware\EnsurePermission();
        $admin = new \App\Http\Middleware\EnsureSuperAdmin();

        $this->assertSame(
            403,
            $active->handle($request, $next)->getStatusCode()
        );

        $this->assertSame(
            403,
            $permission->handle(
                $request,
                $next,
                'dashboard.view'
            )->getStatusCode()
        );

        $this->assertSame(
            403,
            $admin->handle($request, $next)->getStatusCode()
        );
    }

    public static function restrictedStaffEndpoints(): array
    {
        return [
            'customer records' => [
                'GET', '/customers',
            ],
            'invoice creation' => [
                'POST', '/invoices',
            ],
            'payment creation' => [
                'POST', '/payments',
            ],
            'financial closing' => [
                'POST', '/finance/closings',
            ],
            'financial reports' => [
                'GET', '/reports/finance',
            ],
            'staff management' => [
                'GET', '/users',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('restrictedStaffEndpoints')]
    public function test_dashboard_only_staff_cannot_access_restricted_apis(
        string $method,
        string $endpoint
    ): void {
        $user = $this->makeStaff(
            'Sales',
            ['dashboard.view']
        );

        $token = $user
            ->createToken('synthetic-security-test')
            ->plainTextToken;

        $this->withToken($token)
            ->json(
                $method,
                '/api/v1' . $endpoint,
                []
            )
            ->assertStatus(403);
    }

    public function test_regular_staff_wildcard_does_not_grant_full_access(): void
    {
        $user = $this->makeStaff(
            'Admin',
            ['*']
        );

        $this->assertFalse(
            $user->hasPermission('dashboard.view')
        );

        $token = $user
            ->createToken('synthetic-security-test')
            ->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    public function test_users_manage_permission_does_not_grant_super_admin_role(): void
    {
        $user = $this->makeStaff(
            'Admin',
            ['users.manage']
        );

        $token = $user
            ->createToken('synthetic-security-test')
            ->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/users')
            ->assertStatus(403);
    }

    public function test_active_staff_can_access_own_profile_with_bearer_token(): void
    {
        $user = $this->makeStaff();

        $token = $user
            ->createToken('synthetic-security-test')
            ->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_api_route_security_boundaries_are_preserved(): void
    {
        $router = $this->app['router'];

        $staffExceptions = [];
        $otherRoutes = [];

        $staffCount = 0;
        $customerCount = 0;

        foreach ($router->getRoutes() as $route) {
            $uri = $route->uri();

            if (!str_starts_with($uri, 'api/')) {
                continue;
            }

            $key = $route->methods()[0] . ' ' . $uri;

            $stack = implode(
                '|',
                $router->gatherRouteMiddleware($route)
            );

            $staff = str_contains(
                $stack,
                'EnsureActiveUser'
            );

            $customer = str_contains(
                $stack,
                'EnsureCustomerAccount'
            );

            $permission = str_contains(
                $stack,
                'EnsurePermission:'
            );

            $admin = str_contains(
                $stack,
                'EnsureSuperAdmin'
            );

            $this->assertFalse(
                $staff && $customer,
                $key . ' mixes account guards'
            );

            if ($staff || $customer) {
                $this->assertStringContainsString(
                    'Authenticate:sanctum',
                    $stack,
                    $key . ' lacks Sanctum authentication'
                );
            }

            if ($staff) {
                $staffCount++;

                if (!$permission && !$admin) {
                    $staffExceptions[] = $key;
                }
            } elseif ($customer) {
                $customerCount++;
            } else {
                $otherRoutes[] = $key;

                // These two receivers use dedicated controller-level credentials,
                // not staff/customer Sanctum accounts. No other partner exception is allowed.
                $signedReceivers = [
                    'POST api/partner/china/waybills' => \App\Http\Controllers\Api\HflChinaInbox::class,
                    'POST api/v1/yangcheng/events' => \App\Http\Controllers\Api\YangChengInbox::class,
                ];
                if (isset($signedReceivers[$key])) {
                    $this->assertSame($signedReceivers[$key].'@__invoke', $route->getActionName());
                    $this->assertStringContainsString('ThrottleRequests:30,1', $stack, $key);
                } elseif (str_starts_with($uri, 'api/partner/')) {
                    $this->assertStringContainsString(
                        'Authenticate:sanctum',
                        $stack
                    );
                }
            }
        }

        $expectedStaffExceptions = [
            'POST api/v1/auth/logout',
            'GET api/v1/auth/me',
            'GET api/v1/notifications',
            'GET api/v1/notifications/unread-count',
            'POST api/v1/notifications/{id}/read',
            'GET api/v1/users/delivery-drivers',
            'GET api/v1/users/sales',
            'GET api/v1/users/{id}/avatar',
        ];

        $expectedOtherRoutes = [
            'GET api/partner/china/customer-codes',
            'POST api/partner/china/customers/validate',
            'POST api/partner/china/waybills',
            'POST api/v1/yangcheng/events',
            'POST api/v1/auth/login',
            'POST api/v1/customer/login',
            'POST api/v1/mock-china/WayBill/QueryWayBillSpeed',
            'GET api/v1/mock-china/image/{n}.svg',
            'POST api/v1/telegram/webhook',
        ];

        $this->assertGreaterThan(0, $staffCount);
        $this->assertGreaterThan(0, $customerCount);

        $this->assertEqualsCanonicalizing(
            $expectedStaffExceptions,
            $staffExceptions,
            'Review any staff route without a specific permission.'
        );

        $this->assertEqualsCanonicalizing(
            $expectedOtherRoutes,
            $otherRoutes,
            'Review any new API route outside staff/customer guards.'
        );
    }

    public function test_dedicated_inbound_receivers_reject_missing_credentials(): void
    {
        config(['hfl_exchange.receive' => false, 'hfl_yangcheng.receive' => false]);
        $this->postJson('/api/partner/china/waybills', [])->assertNotFound();
        $this->postJson('/api/v1/yangcheng/events', [])->assertNotFound();

        config([
            'hfl_exchange.receive' => true,
            'hfl_exchange.secret' => str_repeat('a', 64),
            'hfl_yangcheng.receive' => true,
            'hfl_yangcheng.inbound_token' => str_repeat('b', 64),
        ]);
        $this->postJson('/api/partner/china/waybills', [])->assertUnauthorized();
        $this->postJson('/api/v1/yangcheng/events', [])->assertUnauthorized();
        $this->assertDatabaseCount('hfl_china_inbox', 0);
        $this->assertDatabaseCount('hfl_yangcheng_inbox', 0);
    }

    public static function staffDirectoryEndpoints(): array
    {
        return [
            'sales directory' => [
                '/users/sales',
                'Sales',
            ],
            'delivery directory' => [
                '/users/delivery-drivers',
                'Delivery',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('staffDirectoryEndpoints')]
    public function test_staff_directory_excludes_sensitive_and_inactive_records(
        string $endpoint,
        string $role
    ): void {
        $viewer = $this->makeStaff('Admin');

        $active = $this->makeStaff($role);

        $inactive = $this->makeStaff(
            $role,
            [],
            false
        );

        $unrelated = $this->makeStaff('Finance');

        $token = $viewer
            ->createToken('synthetic-directory-test')
            ->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1' . $endpoint)
            ->assertOk();

        $records = collect($response->json('data'));

        $this->assertNotNull(
            $records->firstWhere('id', $active->id)
        );

        $this->assertNull(
            $records->firstWhere('id', $inactive->id)
        );

        $this->assertNull(
            $records->firstWhere('id', $unrelated->id)
        );

        foreach ($records as $record) {
            // User appends a non-sensitive has_avatar flag.
            // Keep an exact allowlist to prevent private fields
            // from being exposed through directory responses.
            $this->assertEqualsCanonicalizing(
                ['id', 'name', 'role', 'has_avatar'],
                array_keys($record)
            );

            $this->assertIsBool($record['has_avatar']);

            foreach ([
                'password',
                'remember_token',
                'avatar_path',
                'email',
                'phone',
                'permissions',
            ] as $privateField) {
                $this->assertArrayNotHasKey(
                    $privateField,
                    $record
                );
            }
        }
    }

    public function test_active_staff_can_read_private_staff_avatar(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::fake('local');

        $viewer = $this->makeStaff('Sales');

        $target = $this->makeStaff('Delivery');

        $path = 'staff-avatars/synthetic-avatar.png';

        $image = \Illuminate\Http\UploadedFile::fake()
            ->image('synthetic-avatar.png', 32, 32);

        $disk->put(
            $path,
            file_get_contents($image->getRealPath())
        );

        $target->update(['avatar_path' => $path]);

        $token = $viewer
            ->createToken('synthetic-avatar-test')
            ->plainTextToken;

        $response = $this->withToken($token)
            ->get('/api/v1/users/' . $target->id . '/avatar')
            ->assertOk()
            ->assertHeader(
                'X-Content-Type-Options',
                'nosniff'
            );

        $cacheControl = (string) $response
            ->headers->get('Cache-Control');

        $this->assertStringContainsString(
            'private',
            $cacheControl
        );

        $this->assertStringContainsString(
            'no-store',
            $cacheControl
        );
    }

    public function test_staff_avatar_rejects_paths_outside_avatar_directory(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::fake('local');

        $viewer = $this->makeStaff('Sales');
        $target = $this->makeStaff('Delivery');

        $disk->put(
            'synthetic-private/document.png',
            'Synthetic private content'
        );

        $target->update([
            'avatar_path' => 'synthetic-private/document.png',
        ]);

        $token = $viewer
            ->createToken('synthetic-avatar-path-test')
            ->plainTextToken;

        $this->withToken($token)
            ->getJson(
                '/api/v1/users/' . $target->id . '/avatar'
            )
            ->assertStatus(404);
    }

    public static function staffAvatarUploadEndpoints(): array
    {
        return [
            'upload own avatar' => ['own'],
            'upload other staff avatar' => ['other'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('staffAvatarUploadEndpoints')]
    public function test_regular_staff_cannot_upload_staff_avatars(
        string $type
    ): void {
        $disk = \Illuminate\Support\Facades\Storage::fake('local');

        $viewer = $this->makeStaff('Admin');
        $target = $this->makeStaff('Sales');

        $endpoint = $type === 'own'
            ? '/api/v1/auth/me/avatar'
            : '/api/v1/users/' . $target->id . '/avatar';

        $token = $viewer
            ->createToken('synthetic-avatar-upload-test')
            ->plainTextToken;

        $this->withToken($token)
            ->post(
                $endpoint,
                [
                    'avatar' => \Illuminate\Http\UploadedFile::fake()
                        ->image('synthetic.png', 32, 32),
                ],
                ['Accept' => 'application/json']
            )
            ->assertStatus(403);

        $this->assertSame(
            [],
            $disk->allFiles('staff-avatars')
        );
    }

    private function makeSecurityNotification(
        ?User $owner,
        string $title,
        string $customerId,
        bool $read = false
    ): int {
        return \Illuminate\Support\Facades\DB::table('notifications')
            ->insertGetId([
                'user_id' => $owner?->id,
                'customer_id' => $customerId,
                'package_id' => null,
                'type' => 'tracking',
                'title' => $title,
                'message' => 'Synthetic notification: ' . $title,
                'read_at' => $read ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function test_notification_list_is_isolated_by_staff_owner(): void
    {
        $staffA = $this->makeStaff('Sales');
        $staffB = $this->makeStaff('Sales');

        $ownUnread = $this->makeSecurityNotification(
            $staffA,
            'SYNTHETIC-OWN-UNREAD',
            'HFL1001'
        );

        $ownRead = $this->makeSecurityNotification(
            $staffA,
            'SYNTHETIC-OWN-READ',
            'HFL1001',
            true
        );

        $other = $this->makeSecurityNotification(
            $staffB,
            'SYNTHETIC-OTHER-PRIVATE',
            'HFL1002'
        );

        $unassigned = $this->makeSecurityNotification(
            null,
            'SYNTHETIC-UNASSIGNED',
            'HFL1003'
        );

        $token = $staffA
            ->createToken('synthetic-notification-test')
            ->plainTextToken;

        // A client-supplied user ID must not replace
        // the authenticated staff identity.
        $response = $this->withToken($token)
            ->getJson(
                '/api/v1/notifications?' .
                http_build_query([
                    'user_id' => $staffB->id,
                    'per_page' => 25,
                ])
            )
            ->assertOk()
            ->assertJsonPath('data.total', 2);

        $ids = collect(
            $response->json('data.data')
        )->pluck('id')->all();

        $this->assertEqualsCanonicalizing(
            [$ownUnread, $ownRead],
            $ids
        );

        $this->assertNotContains($other, $ids);
        $this->assertNotContains($unassigned, $ids);

        $this->assertStringNotContainsString(
            'SYNTHETIC-OTHER-PRIVATE',
            $response->getContent()
        );

        $this->app['auth']->forgetGuards();

        // Filtering by another customer's identifier
        // must not expose another staff member's records.
        $this->withToken($token)
            ->getJson(
                '/api/v1/notifications?customer_id=HFL1002'
            )
            ->assertOk()
            ->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.data', []);

        $this->app['auth']->forgetGuards();

        $unread = $this->withToken($token)
            ->getJson(
                '/api/v1/notifications?unread_only=1'
            )
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->assertSame(
            [$ownUnread],
            collect($unread->json('data.data'))
                ->pluck('id')->all()
        );
    }

    public function test_notification_unread_count_is_isolated_by_owner(): void
    {
        $staffA = $this->makeStaff('Sales');
        $staffB = $this->makeStaff('Sales');

        $this->makeSecurityNotification(
            $staffA,
            'SYNTHETIC-A-UNREAD',
            'HFL1001'
        );

        $this->makeSecurityNotification(
            $staffA,
            'SYNTHETIC-A-READ',
            'HFL1001',
            true
        );

        $this->makeSecurityNotification(
            $staffB,
            'SYNTHETIC-B-UNREAD-1',
            'HFL1002'
        );

        $this->makeSecurityNotification(
            $staffB,
            'SYNTHETIC-B-UNREAD-2',
            'HFL1002'
        );

        $this->makeSecurityNotification(
            null,
            'SYNTHETIC-NO-OWNER',
            'HFL1003'
        );

        $tokenA = $staffA
            ->createToken('synthetic-count-a')
            ->plainTextToken;

        $tokenB = $staffB
            ->createToken('synthetic-count-b')
            ->plainTextToken;

        $this->withToken($tokenA)
            ->getJson(
                '/api/v1/notifications/unread-count?user_id=' .
                $staffB->id
            )
            ->assertOk()
            ->assertJsonPath('data.count', 1);

        $this->app['auth']->forgetGuards();

        $this->withToken($tokenB)
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 2);
    }

    public function test_staff_cannot_mark_another_staff_notification_as_read(): void
    {
        $staffA = $this->makeStaff('Sales');
        $staffB = $this->makeStaff('Sales');

        $own = $this->makeSecurityNotification(
            $staffA,
            'SYNTHETIC-OWN',
            'HFL1001'
        );

        $other = $this->makeSecurityNotification(
            $staffB,
            'SYNTHETIC-OTHER',
            'HFL1002'
        );

        $unassigned = $this->makeSecurityNotification(
            null,
            'SYNTHETIC-UNASSIGNED',
            'HFL1003'
        );

        $token = $staffA
            ->createToken('synthetic-read-test')
            ->plainTextToken;

        foreach ([$other, $unassigned, 999999999] as $id) {
            $this->app['auth']->forgetGuards();

            $this->withToken($token)
                ->postJson(
                    '/api/v1/notifications/' . $id . '/read',
                    ['user_id' => $staffB->id]
                )
                ->assertStatus(404);
        }

        $this->assertDatabaseHas('notifications', [
            'id' => $other,
            'read_at' => null,
        ]);

        $this->assertDatabaseHas('notifications', [
            'id' => $unassigned,
            'read_at' => null,
        ]);

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson(
                '/api/v1/notifications/' . $own . '/read'
            )
            ->assertOk()
            ->assertJsonPath('data.id', $own);

        $this->assertNotNull(
            \Illuminate\Support\Facades\DB::table('notifications')
                ->where('id', $own)
                ->value('read_at')
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 0);

        $this->assertDatabaseHas('notifications', [
            'id' => $other,
            'read_at' => null,
        ]);
    }

    public static function invalidNotificationInputs(): array
    {
        return [
            'zero page size' => [
                'per_page', 0,
            ],
            'negative page size' => [
                'per_page', -1,
            ],
            'oversized page size' => [
                'per_page', 101,
            ],
            'non-integer page size' => [
                'per_page', 'invalid',
            ],
            'page size array' => [
                'per_page', [25],
            ],
            'zero page number' => [
                'page', 0,
            ],
            'page number array' => [
                'page', [1],
            ],
            'oversized page number' => [
                'page', 1000001,
            ],
            'customer filter array' => [
                'customer_id', ['HFL1001'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidNotificationInputs')]
    public function test_notification_list_rejects_invalid_input(
        string $field,
        mixed $value
    ): void {
        $staff = $this->makeStaff('Sales');

        $token = $staff
            ->createToken('synthetic-validation-test')
            ->plainTextToken;

        $this->withToken($token)
            ->getJson(
                '/api/v1/notifications?' .
                http_build_query([$field => $value])
            )
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field]);
    }

    public function test_notification_valid_pagination_preserves_ownership(): void
    {
        $staff = $this->makeStaff('Sales');
        $other = $this->makeStaff('Sales');

        $this->makeSecurityNotification(
            $staff,
            'SYNTHETIC-OWN-1',
            'HFL1001'
        );

        $this->makeSecurityNotification(
            $staff,
            'SYNTHETIC-OWN-2',
            'HFL1001'
        );

        $this->makeSecurityNotification(
            $other,
            'SYNTHETIC-OTHER-PRIVATE',
            'HFL1002'
        );

        $token = $staff
            ->createToken('synthetic-pagination-test')
            ->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.per_page', 25)
            ->assertJsonPath('data.total', 2);

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson(
                '/api/v1/notifications?per_page=1&page=2'
            )
            ->assertOk()
            ->assertJsonPath('data.per_page', 1)
            ->assertJsonPath('data.current_page', 2)
            ->assertJsonPath('data.total', 2)
            ->assertJsonCount(1, 'data.data');

        $this->app['auth']->forgetGuards();

        $response = $this->withToken($token)
            ->getJson(
                '/api/v1/notifications?per_page=100'
            )
            ->assertOk()
            ->assertJsonPath('data.per_page', 100)
            ->assertJsonPath('data.total', 2)
            ->assertJsonCount(2, 'data.data');

        $this->assertStringNotContainsString(
            'SYNTHETIC-OTHER-PRIVATE',
            $response->getContent()
        );
    }

    public static function invalidStaffLoginInputs(): array
    {
        return [
            'oversized password' => [
                'password', str_repeat('x', 1025),
            ],
            'password array' => [
                'password', ['invalid'],
            ],
            'login array' => [
                'login', ['invalid'],
            ],
            'email array' => [
                'email', ['invalid'],
            ],
            'oversized login identifier' => [
                'login', str_repeat('x', 256),
            ],
            'oversized email identifier' => [
                'email', str_repeat('x', 256),
            ],
            'missing password' => [
                'password', null,
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidStaffLoginInputs')]
    public function test_staff_login_rejects_invalid_input(
        string $field,
        mixed $value
    ): void {
        $staff = $this->makeStaff('Sales');

        $payload = [
            'login' => $staff->email,
            'password' => 'test-password-123',
        ];

        $payload[$field] = $value;

        $this->postJson(
            '/api/v1/auth/login',
            $payload
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field]);

        $this->assertSame(
            0,
            $staff->tokens()->count()
        );
    }

    public function test_staff_login_requires_an_identifier(): void
    {
        $this->postJson(
            '/api/v1/auth/login',
            [
                'password' => 'test-password-123',
            ]
        )->assertStatus(422);

        $this->assertDatabaseCount(
            'personal_access_tokens',
            0
        );
    }

    public static function validStaffLoginIdentifiers(): array
    {
        return [
            'morning email login' => ['email', 10],
            'morning phone login' => ['phone', 10],
            'evening email login' => ['email', 19],
            'evening phone login' => ['phone', 19],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validStaffLoginIdentifiers')]
    public function test_valid_staff_login_preserves_authentication(
        string $type,
        int $hour
    ): void {
        $this->assertSame(
            'Asia/Phnom_Penh',
            config('app.timezone')
        );

        $this->assertSame(
            'Asia/Phnom_Penh',
            date_default_timezone_get()
        );

        $loginTime = \Illuminate\Support\Carbon::parse(
            sprintf('2026-12-08 %02d:30:00', $hour),
            'Asia/Phnom_Penh'
        );

        $this->travelTo($loginTime);

        $expectedExpiry = \Illuminate\Support\Carbon::parse(
            '2026-12-08 23:59:59',
            'Asia/Phnom_Penh'
        );

        $staff = $this->makeStaff(
            'Sales',
            ['dashboard.view']
        );

        $staff->update([
            'phone' => '000000123',
        ]);

        $payload = [
            'password' => 'test-password-123',
        ];

        if ($type === 'email') {
            $payload['email'] = $staff->email;
        } else {
            $payload['login'] = $staff->phone;
        }

        $response = $this->postJson(
            '/api/v1/auth/login',
            $payload
        )
            ->assertOk()
            ->assertJsonPath(
                'data.user.id',
                $staff->id
            )
            ->assertJsonStructure([
                'data' => ['token', 'user'],
            ]);

        $this->assertNotEmpty(
            $response->json('data.token')
        );

        foreach ([
            'password',
            'remember_token',
            'avatar_path',
        ] as $field) {
            $this->assertArrayNotHasKey(
                $field,
                $response->json('data.user')
            );
        }

        $this->assertSame(
            1,
            $staff->tokens()->count()
        );

        $storedToken = $staff->tokens()->firstOrFail();

        $this->assertSame(
            'hfl-web',
            $storedToken->name
        );

        $this->assertNotNull(
            $storedToken->expires_at
        );

        $this->app['auth']->forgetGuards();

        $profile = $this->withToken(
            $response->json('data.token')
        )->getJson('/api/v1/auth/me');

        $expiryDifference =
            $expectedExpiry->getTimestamp()
            - $storedToken->expires_at->getTimestamp();


        if (
            $hour === 19 &&
            $expiryDifference === 25200 &&
            $profile->status() === 401
        ) {
        }

        $profile->assertOk()
            ->assertJsonPath('data.id', $staff->id);

        $this->assertSame(
            $expectedExpiry->getTimestamp(),
            $storedToken->expires_at->getTimestamp(),
            'Token must expire at the end of the Cambodia business day.'
        );

        // The session must still be valid shortly before midnight.
        $this->travelTo(
            \Illuminate\Support\Carbon::parse(
                '2026-12-08 23:59:58',
                'Asia/Phnom_Penh'
            )
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($response->json('data.token'))
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // It must not remain valid on the next business day.
        $this->travelTo(
            \Illuminate\Support\Carbon::parse(
                '2026-12-09 00:00:00',
                'Asia/Phnom_Penh'
            )
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($response->json('data.token'))
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $this->travelBack();
    }

    public function test_staff_login_rejects_wrong_password(): void
    {
        $staff = $this->makeStaff('Sales');

        $this->postJson(
            '/api/v1/auth/login',
            [
                'login' => $staff->email,
                'password' => 'synthetic-wrong-password',
            ]
        )->assertStatus(401);

        $this->assertSame(
            0,
            $staff->tokens()->count()
        );
    }

    public function test_inactive_staff_login_does_not_create_token(): void
    {
        $staff = $this->makeStaff(
            'Sales',
            [],
            false
        );

        $this->postJson(
            '/api/v1/auth/login',
            [
                'login' => $staff->email,
                'password' => 'test-password-123',
            ]
        )->assertStatus(403);

        $this->assertSame(
            0,
            $staff->tokens()->count()
        );
    }

    public function test_audit_log_omits_sensitive_request_data(): void
    {
        $staff = $this->makeStaff('Sales');

        $notification = $this->makeSecurityNotification(
            $staff,
            'SYNTHETIC-AUDIT-TEST',
            'HFL1001'
        );

        $token = $staff
            ->createToken('synthetic-audit-test')
            ->plainTextToken;

        $query = [
            'password' => 'SYNTHETIC-QUERY-PASSWORD',
            'api_key' => 'SYNTHETIC-QUERY-API-KEY',
            'access_token' => 'SYNTHETIC-QUERY-TOKEN',
            'search' => 'SYNTHETIC-PRIVATE-SEARCH',
            'nested' => [
                'secret' => 'SYNTHETIC-NESTED-SECRET',
            ],
            'SYNTHETIC-PRIVATE-KEY' => 'arbitrary-value',
        ];

        $route = 'api/v1/notifications/' .
            $notification . '/read';

        $this->withToken($token)
            ->postJson(
                '/' . $route . '?' .
                http_build_query($query),
                [
                    'password' => 'SYNTHETIC-BODY-PASSWORD',
                    'secret' => 'SYNTHETIC-BODY-SECRET',
                ]
            )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $notification
            );

        // The business mutation must still succeed.
        $this->assertNotNull(
            \Illuminate\Support\Facades\DB::table('notifications')
                ->where('id', $notification)
                ->value('read_at')
        );

        $logs = \App\Models\AuditLog::query()
            ->where('route', $route)
            ->where('method', 'POST')
            ->where('user_id', $staff->id)
            ->get();

        // Prevent a false pass if audit logging stops working.
        $this->assertNotEmpty(
            $logs,
            'The audit record must still be created.'
        );

        foreach ($logs as $log) {
            $this->assertSame(
                'success',
                $log->status
            );

            $this->assertSame(
                200,
                (int) $log->response_code
            );

            $this->assertSame(
                (string) $notification,
                (string) $log->entity_id
            );

            $this->assertIsArray($log->metadata);

            $this->assertSame(
                'staff',
                $log->metadata['actor_type']
            );

            $this->assertSame(
                (int) $staff->id,
                (int) $log->metadata['actor_id']
            );

            $this->assertArrayHasKey(
                'route_name',
                $log->metadata
            );

            $this->assertSame(
                [],
                $log->metadata['query']
            );

            $serialized = $log->toJson();

            foreach ([
                'SYNTHETIC-QUERY-PASSWORD',
                'SYNTHETIC-QUERY-API-KEY',
                'SYNTHETIC-QUERY-TOKEN',
                'SYNTHETIC-PRIVATE-SEARCH',
                'SYNTHETIC-NESTED-SECRET',
                'SYNTHETIC-PRIVATE-KEY',
                'SYNTHETIC-BODY-PASSWORD',
                'SYNTHETIC-BODY-SECRET',
            ] as $sensitiveValue) {
                $this->assertStringNotContainsString(
                    $sensitiveValue,
                    $serialized
                );
            }

            $this->assertFalse(
                str_contains($serialized, $token),
                'Bearer token must not appear in the audit record.'
            );
        }
    }

    public static function auditCustomerIdentityCases(): array
    {
        return [
            'customer ID matches staff ID' => [true],
            'customer ID has no matching staff' => [false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('auditCustomerIdentityCases')]
    public function test_customer_audit_identity_is_not_attributed_to_staff(
        bool $matchingStaffId
    ): void {
        $staff = $this->makeStaff('Sales');

        $customerRecordId = $matchingStaffId
            ? (int) $staff->id
            : ((int) User::max('id') + 100);

        $customer = new \App\Models\Customer();

        $customer->forceFill([
            'id' => $customerRecordId,
            'customer_id' => 'HFL91001',
            'customer_code' => 'HFL91001',
            'username' => 'synthetic-audit-customer',
            'full_name' => 'Synthetic Audit Customer',
            'email' => 'audit-customer@example.com',
            'password' => bcrypt('synthetic-password'),
            'status' => 'Active',
        ]);

        $customer->save();

        $this->assertSame(
            $matchingStaffId,
            User::whereKey($customer->id)->exists()
        );

        $token = $customer
            ->createToken('synthetic-customer-audit')
            ->plainTextToken;

        $this->withToken($token)
            ->postJson(
                '/api/v1/customer/logout?secret=SYNTHETIC-AUDIT-SECRET'
            )
            ->assertOk();

        $this->assertSame(
            0,
            $customer->tokens()->count()
        );

        $logs = \App\Models\AuditLog::query()
            ->where('route', 'api/v1/customer/logout')
            ->where('method', 'POST')
            ->get();

        $this->assertCount(
            1,
            $logs,
            'Customer action must create an audit record.'
        );

        $log = $logs->first();

        $this->assertNull(
            $log->user_id,
            'Customer ID must never be stored as a staff user ID.'
        );

        $this->assertSame(
            'Customer',
            $log->user_name
        );

        $this->assertSame(
            'customer',
            $log->metadata['actor_type']
        );

        $this->assertSame(
            (int) $customer->id,
            (int) $log->metadata['actor_id']
        );

        $this->assertSame(
            [],
            $log->metadata['query']
        );

        $this->assertSame(
            'success',
            $log->status
        );

        $this->assertSame(
            200,
            (int) $log->response_code
        );

        $this->assertStringNotContainsString(
            'SYNTHETIC-AUDIT-SECRET',
            $log->toJson()
        );

        $this->assertFalse(
            str_contains($log->toJson(), $token)
        );
    }

    public static function staffAvatarDeletionPathCases(): array
    {
        return [
            'valid old avatar' => [
                'staff-avatars/old-avatar.png',
                'staff-avatars/old-avatar.png',
                true,
            ],
            'path outside avatar directory' => [
                'staff-avatars/../private-documents/synthetic.txt',
                'private-documents/synthetic.txt',
                false,
            ],
            'nested avatar directory' => [
                'staff-avatars/nested/synthetic.png',
                'staff-avatars/nested/synthetic.png',
                false,
            ],
            'invalid avatar extension' => [
                'staff-avatars/synthetic.txt',
                'staff-avatars/synthetic.txt',
                false,
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('staffAvatarDeletionPathCases')]
    public function test_staff_avatar_replacement_only_deletes_valid_avatar_paths(
        string $oldPath,
        string $existingFile,
        bool $shouldDelete
    ): void {
        \Illuminate\Support\Facades\Storage::fake('local');

        $disk = \Illuminate\Support\Facades\Storage::disk('local');

        $disk->put(
            $existingFile,
            'Synthetic protected file'
        );

        $disk->put(
            'private-documents/unrelated.txt',
            'Synthetic unrelated file'
        );

        $disk->assertExists($existingFile);

        $staff = $this->makeStaff('Super Admin');

        $staff->forceFill([
            'avatar_path' => $oldPath,
        ])->save();

        $token = $staff
            ->createToken('synthetic-avatar-security')
            ->plainTextToken;

        $response = $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post(
                '/api/v1/auth/me/avatar',
                [
                    'avatar' =>
                        \Illuminate\Http\UploadedFile::fake()
                            ->image('new-avatar.png', 32, 32),
                ]
            )
            ->assertOk()
            ->assertJsonPath('data.id', $staff->id)
            ->assertJsonPath('data.has_avatar', true);

        $newPath = (string) $staff->fresh()->avatar_path;

        $this->assertNotSame($oldPath, $newPath);

        $this->assertMatchesRegularExpression(
            '/\Astaff-avatars\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)\z/i',
            $newPath
        );

        $disk->assertExists($newPath);

        if ($shouldDelete) {
            $disk->assertMissing($existingFile);
        } else {
            $disk->assertExists($existingFile);

            $this->assertSame(
                'Synthetic protected file',
                $disk->get($existingFile)
            );
        }

        $disk->assertExists(
            'private-documents/unrelated.txt'
        );

        $this->assertSame(
            'Synthetic unrelated file',
            $disk->get('private-documents/unrelated.txt')
        );

        $this->assertArrayNotHasKey(
            'avatar_path',
            $response->json('data')
        );
    }

    public static function khqrReplacementCases(): array
    {
        return [
            'same image format' => ['png'],
            'different image format' => ['jpg'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('khqrReplacementCases')]
    public function test_khqr_replacement_preserves_original_uploaded_bytes(
        string $oldExtension
    ): void {
        $originalPublicPath = public_path();

        $testPublicPath = sys_get_temp_dir()
            . '/hfl-khqr-' . bin2hex(random_bytes(12));

        $assets = $testPublicPath . '/assets';

        \Illuminate\Support\Facades\File::ensureDirectoryExists(
            $assets
        );

        $this->app->usePublicPath($testPublicPath);

        try {
            $oldPath = $assets . '/aba-khqr.' . $oldExtension;

            file_put_contents(
                $oldPath,
                'Synthetic existing payment image'
            );

            $staff = $this->makeStaff('Super Admin');

            $token = $staff->createToken(
                'synthetic-khqr-test'
            )->plainTextToken;

            $upload = \Illuminate\Http\UploadedFile::fake()
                ->image('replacement.png', 64, 64);

            $originalBytes = file_get_contents(
                $upload->getRealPath()
            );

            $this->assertNotEmpty($originalBytes);

            $this->withToken($token)
                ->withHeader('Accept', 'application/json')
                ->post('/api/v1/billing/settings/aba-khqr', [
                    'qr' => $upload,
                ])
                ->assertOk()
                ->assertJsonStructure([
                    'data' => ['aba_khqr_url'],
                ]);

            $newPath = $assets . '/aba-khqr.png';

            $this->assertFileExists($newPath);

            $this->assertSame(
                $originalBytes,
                file_get_contents($newPath),
                'The payment image bytes must never be transformed.'
            );

            if ($oldExtension !== 'png') {
                $this->assertFileDoesNotExist($oldPath);
            }

            $this->assertSame(
                [],
                glob($assets . '/.aba-khqr-*.tmp') ?: []
            );
        } finally {
            $this->app->usePublicPath($originalPublicPath);

            \Illuminate\Support\Facades\File::deleteDirectory(
                $testPublicPath
            );
        }
    }

    public function test_khqr_failed_publish_preserves_existing_image(): void
    {
        $originalPublicPath = public_path();

        $testPublicPath = sys_get_temp_dir()
            . '/hfl-khqr-' . bin2hex(random_bytes(12));

        $assets = $testPublicPath . '/assets';

        \Illuminate\Support\Facades\File::ensureDirectoryExists(
            $assets
        );

        $this->app->usePublicPath($testPublicPath);

        try {
            $oldPath = $assets . '/aba-khqr.jpg';

            $oldBytes = 'Synthetic existing payment image';

            file_put_contents($oldPath, $oldBytes);

            // A directory occupying the target filename
            // forces a deterministic publication failure.
            mkdir($assets . '/aba-khqr.png');

            $staff = $this->makeStaff('Super Admin');

            $token = $staff->createToken(
                'synthetic-khqr-failure-test'
            )->plainTextToken;

            $this->withToken($token)
                ->withHeader('Accept', 'application/json')
                ->post('/api/v1/billing/settings/aba-khqr', [
                    'qr' => \Illuminate\Http\UploadedFile::fake()
                        ->image('replacement.png', 64, 64),
                ])
                ->assertStatus(500);

            $this->assertFileExists($oldPath);

            $this->assertSame(
                $oldBytes,
                file_get_contents($oldPath)
            );

            $this->assertDirectoryExists(
                $assets . '/aba-khqr.png'
            );

            $this->assertSame(
                [],
                glob($assets . '/.aba-khqr-*.tmp') ?: []
            );
        } finally {
            $this->app->usePublicPath($originalPublicPath);

            \Illuminate\Support\Facades\File::deleteDirectory(
                $testPublicPath
            );
        }
    }

    public function test_khqr_invalid_upload_preserves_existing_image(): void
    {
        $originalPublicPath = public_path();

        $testPublicPath = sys_get_temp_dir()
            . '/hfl-khqr-' . bin2hex(random_bytes(12));

        $assets = $testPublicPath . '/assets';

        \Illuminate\Support\Facades\File::ensureDirectoryExists(
            $assets
        );

        $this->app->usePublicPath($testPublicPath);

        try {
            $oldPath = $assets . '/aba-khqr.png';

            $oldBytes = 'Synthetic existing payment image';

            file_put_contents($oldPath, $oldBytes);

            $staff = $this->makeStaff('Super Admin');

            $token = $staff->createToken(
                'synthetic-khqr-invalid-test'
            )->plainTextToken;

            $this->withToken($token)
                ->withHeader('Accept', 'application/json')
                ->post('/api/v1/billing/settings/aba-khqr', [
                    'qr' => \Illuminate\Http\UploadedFile::fake()
                        ->create('invalid.txt', 1, 'text/plain'),
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('qr');

            $this->assertFileExists($oldPath);

            $this->assertSame(
                $oldBytes,
                file_get_contents($oldPath)
            );

            $this->assertSame(
                [],
                glob($assets . '/.aba-khqr-*.tmp') ?: []
            );
        } finally {
            $this->app->usePublicPath($originalPublicPath);

            \Illuminate\Support\Facades\File::deleteDirectory(
                $testPublicPath
            );
        }
    }

    public function test_staff_status_changes_revoke_legacy_tokens(): void
    {
        $admin = $this->makeStaff('Super Admin');

        $staff = $this->makeStaff(
            'Sales',
            ['dashboard.view'],
            true
        );

        $staff->update([
            'phone' => '010000901',
            'department' => 'Sales',
        ]);

        $other = $this->makeStaff('Sales');

        $adminToken = $admin
            ->createToken('synthetic-admin')
            ->plainTextToken;

        $staffToken = $staff
            ->createToken('synthetic-staff')
            ->plainTextToken;

        $otherToken = $other
            ->createToken('synthetic-other-staff')
            ->plainTextToken;

        $endpoint = '/api/v1/users/' . $staff->id;

        $payload = [
            'name' => $staff->name,
            'email' => $staff->email,
            'phone' => $staff->phone,
            'department' => 'Sales',
            'role' => 'Sales',
            'permissions' => ['dashboard.view'],
            'is_active' => true,
        ];

        // Ordinary profile updates must preserve sessions.
        $payload['name'] = 'Updated Synthetic Staff';

        $this->withToken($adminToken)
            ->putJson($endpoint, $payload)
            ->assertOk();

        $this->assertSame(
            'Updated Synthetic Staff',
            $staff->fresh()->name
        );

        $this->assertSame(1, $staff->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // Deactivation must revoke existing sessions.
        $payload['is_active'] = false;

        $this->app['auth']->forgetGuards();

        $this->withToken($adminToken)
            ->putJson($endpoint, $payload)
            ->assertOk();

        $this->assertFalse($staff->fresh()->is_active);
        $this->assertSame(0, $staff->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // Simulate a legacy token surviving while inactive.
        $legacyToken = $staff
            ->createToken('synthetic-legacy-staff')
            ->plainTextToken;

        $this->app['auth']->forgetGuards();

        $this->withToken($legacyToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403);

        // Reactivation must revoke the legacy token.
        $payload['is_active'] = true;

        $this->app['auth']->forgetGuards();

        $this->withToken($adminToken)
            ->putJson($endpoint, $payload)
            ->assertOk();

        $this->assertTrue($staff->fresh()->is_active);
        $this->assertSame(0, $staff->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($legacyToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // New login must still be available.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->travelTo(
            \Illuminate\Support\Carbon::parse(
                '2026-12-08 10:30:00',
                'Asia/Phnom_Penh'
            )
        );

        try {
            $response = $this->postJson(
                '/api/v1/auth/login',
                [
                    'login' => $staff->email,
                    'password' => 'test-password-123',
                ]
            )->assertOk();

            $newToken = $response->json('data.token');

            $this->assertIsString($newToken);
            $this->assertNotEmpty($newToken);
            $this->assertNotSame($legacyToken, $newToken);

            $this->app['auth']->forgetGuards();

            $this->withToken($newToken)
                ->getJson('/api/v1/auth/me')
                ->assertOk()
                ->assertJsonPath('data.id', $staff->id);
        } finally {
            $this->travelBack();
        }

        // Unrelated staff sessions remain valid.
        $this->assertSame(1, $other->tokens()->count());
        $this->assertSame(1, $admin->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $other->id);
    }

    public function test_staff_password_reset_revokes_only_target_sessions(): void
    {
        $admin = $this->makeStaff('Super Admin');
        $staff = $this->makeStaff('Sales');
        $other = $this->makeStaff('Sales');

        $adminToken = $admin
            ->createToken('synthetic-reset-admin')
            ->plainTextToken;

        $firstToken = $staff
            ->createToken('synthetic-first-session')
            ->plainTextToken;

        $secondToken = $staff
            ->createToken('synthetic-second-session')
            ->plainTextToken;

        $otherToken = $other
            ->createToken('synthetic-other-session')
            ->plainTextToken;

        $newPassword = 'Synthetic-New-Password-2026';

        $this->assertSame(2, $staff->tokens()->count());

        $this->withToken($adminToken)
            ->postJson(
                '/api/v1/users/' . $staff->id . '/reset-password',
                ['password' => $newPassword]
            )
            ->assertOk();

        $this->assertTrue(
            \Illuminate\Support\Facades\Hash::check(
                $newPassword,
                $staff->fresh()->password
            )
        );

        $this->assertFalse(
            \Illuminate\Support\Facades\Hash::check(
                'test-password-123',
                $staff->fresh()->password
            )
        );

        $this->assertSame(0, $staff->tokens()->count());

        foreach ([$firstToken, $secondToken] as $token) {
            $this->app['auth']->forgetGuards();

            $this->withToken($token)
                ->getJson('/api/v1/auth/me')
                ->assertStatus(401);
        }

        $this->assertSame(1, $other->tokens()->count());
        $this->assertSame(1, $admin->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_staff_disable_preserves_record_and_revokes_sessions(): void
    {
        $admin = $this->makeStaff('Super Admin');
        $staff = $this->makeStaff('Sales');

        $adminToken = $admin
            ->createToken('synthetic-disable-admin')
            ->plainTextToken;

        $staffToken = $staff
            ->createToken('synthetic-disable-staff')
            ->plainTextToken;

        $this->withToken($adminToken)
            ->deleteJson('/api/v1/users/' . $staff->id)
            ->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $staff->id,
        ]);

        $this->assertFalse($staff->fresh()->is_active);

        $this->assertSame(0, $staff->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $this->assertSame(1, $admin->tokens()->count());
    }

    public function test_staff_management_cannot_reset_super_admin_password(): void
    {
        $admin = $this->makeStaff('Super Admin');
        $target = $this->makeStaff('Super Admin');

        $originalHash = $target->password;

        $adminToken = $admin
            ->createToken('synthetic-protected-admin')
            ->plainTextToken;

        $targetToken = $target
            ->createToken('synthetic-protected-target')
            ->plainTextToken;

        $this->withToken($adminToken)
            ->postJson(
                '/api/v1/users/' . $target->id . '/reset-password',
                [
                    'password' => 'Synthetic-New-Password-2026',
                ]
            )
            ->assertStatus(403);

        $this->assertSame(
            $originalHash,
            $target->fresh()->password
        );

        $this->assertSame(1, $target->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withToken($targetToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_staff_login_rejects_malformed_password_hashes(): void
    {
        config([
            'hashing.driver' => 'bcrypt',
            'hashing.bcrypt.verify' => true,
        ]);

        $password = 'test-password-123';

        $invalidHashes = [
            $password,
            hash('sha256', $password),
            '$2y$12$invalid-bcrypt-hash',
        ];

        $staff = $this->makeStaff('Sales');

        foreach ($invalidHashes as $storedHash) {
            $staff->forceFill([
                'password' => $storedHash,
            ])->save();

            $this->assertSame(
                $storedHash,
                $staff->fresh()->password
            );

            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            $this->postJson(
                '/api/v1/auth/login',
                [
                    'login' => $staff->email,
                    'password' => $password,
                ]
            )
                ->assertStatus(401)
                ->assertJsonPath('success', false)
                ->assertJsonPath('message', 'Invalid credentials')
                ->assertJsonMissingPath('data.token')
                ->assertDontSee($storedHash, false);

            $this->assertSame(
                0,
                $staff->tokens()->count()
            );

            $this->assertSame(
                $storedHash,
                $staff->fresh()->password
            );
        }
    }

    public function test_password_byte_limit_staff_creation(): void
    {
        $admin = $this->makeStaff('Super Admin');

        $adminToken = $admin
            ->createToken('synthetic-password-admin')
            ->plainTextToken;

        $payload = [
            'name' => 'Synthetic Password Limit Staff',
            'email' => 'password-limit-staff@example.com',
            'phone' => '010000902',
            'department' => 'Sales',
            'role' => 'Sales',
            'permissions' => [],
        ];

        foreach ([
            str_repeat('A', 73),
            str_repeat("\u{1780}", 25),
            "Synthetic\0Password",
        ] as $password) {
            $this->app['auth']->forgetGuards();

            $this->withToken($adminToken)
                ->postJson(
                    '/api/v1/users',
                    array_merge($payload, ['password' => $password])
                )
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');

            $this->assertDatabaseMissing('users', [
                'email' => $payload['email'],
            ]);
        }

        $valid = str_repeat("\u{1780}", 24);

        $this->assertSame(72, strlen($valid));

        $this->app['auth']->forgetGuards();

        $this->withToken($adminToken)
            ->postJson(
                '/api/v1/users',
                array_merge($payload, ['password' => $valid])
            )
            ->assertOk();

        $staff = \App\Models\User::where(
            'email',
            $payload['email']
        )->firstOrFail();

        $this->assertTrue(
            \Illuminate\Support\Facades\Hash::check(
                $valid,
                $staff->password
            )
        );
    }

    public function test_password_byte_limit_staff_reset(): void
    {
        $admin = $this->makeStaff('Super Admin');
        $staff = $this->makeStaff('Sales');

        $adminToken = $admin
            ->createToken('synthetic-reset-admin')
            ->plainTextToken;

        $staff->createToken('synthetic-existing-session');

        $originalHash = $staff->password;

        $endpoint = '/api/v1/users/' .
            $staff->id . '/reset-password';

        foreach ([
            str_repeat('A', 73),
            str_repeat("\u{1780}", 25),
            "Synthetic\0Password",
        ] as $password) {
            $this->app['auth']->forgetGuards();

            $this->withToken($adminToken)
                ->postJson($endpoint, [
                    'password' => $password,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');

            $this->assertSame(
                $originalHash,
                $staff->fresh()->password
            );

            $this->assertSame(1, $staff->tokens()->count());
        }

        $valid = str_repeat('B', 72);

        $this->app['auth']->forgetGuards();

        $this->withToken($adminToken)
            ->postJson($endpoint, [
                'password' => $valid,
            ])
            ->assertOk();

        $this->assertTrue(
            \Illuminate\Support\Facades\Hash::check(
                $valid,
                $staff->fresh()->password
            )
        );

        $this->assertSame(0, $staff->tokens()->count());
        $this->assertSame(1, $admin->tokens()->count());
    }

    public function test_test_data_api_hides_customer_credentials(): void
    {
        $storedHash = \Illuminate\Support\Facades\Hash::make(
            'Synthetic-Test-Data-Password'
        );

        $customer = \App\Models\Customer::create([
            'customer_id' => 'HFLTEST99001',
            'customer_code' => 'HFLTEST99001',
            'username' => 'synthetic-test-data-customer',
            'full_name' => 'Synthetic Test Data Customer',
            'password' => $storedHash,
            'status' => 'Active',
        ]);

        $normalCustomer = \App\Models\Customer::create([
            'customer_id' => 'HFL99002',
            'customer_code' => 'HFL99002',
            'username' => 'synthetic-normal-customer',
            'full_name' => 'Synthetic Normal Customer',
            'password' => $storedHash,
            'status' => 'Active',
        ]);

        $staff = $this->makeStaff(
            'Sales',
            ['test-data.manage']
        );

        $token = $staff->createToken(
            'synthetic-test-data-access'
        )->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/test-data')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.customers')
            ->assertJsonPath(
                'data.customers.0.id',
                $customer->id
            )
            ->assertJsonPath(
                'data.customers.0.customer_id',
                'HFLTEST99001'
            )
            ->assertJsonPath(
                'data.customers.0.full_name',
                'Synthetic Test Data Customer'
            )
            ->assertJsonMissingPath('data.customers.0.password')
            ->assertJsonMissingPath('data.customers.0.remember_token')
            ->assertDontSee($storedHash, false)
            ->assertDontSee('HFL99002');

        $response->assertJsonStructure([
            'success',
            'data' => [
                'customers',
                'quotations',
                'invoices',
                'payments',
                'incomes',
            ],
        ]);

        // Removing credentials from the response must not alter the database.
        $this->assertSame(
            $storedHash,
            $customer->fresh()->password
        );

        $this->assertSame(
            $storedHash,
            $normalCustomer->fresh()->password
        );
    }

    public function test_test_data_api_rejects_unauthorized_accounts(): void
    {
        $this->getJson('/api/v1/test-data')
            ->assertStatus(401);

        $staff = $this->makeStaff('Sales', []);

        $staffToken = $staff->createToken(
            'synthetic-no-test-data-permission'
        )->plainTextToken;

        $this->app['auth']->forgetGuards();

        $this->withToken($staffToken)
            ->getJson('/api/v1/test-data')
            ->assertStatus(403);

        $customer = \App\Models\Customer::create([
            'customer_id' => 'HFL99003',
            'customer_code' => 'HFL99003',
            'username' => 'synthetic-unauthorized-customer',
            'full_name' => 'Synthetic Unauthorized Customer',
            'password' => \Illuminate\Support\Facades\Hash::make(
                'Synthetic-Customer-Password'
            ),
            'status' => 'Active',
        ]);

        $customerToken = $customer->createToken(
            'synthetic-customer-access'
        )->plainTextToken;

        $this->app['auth']->forgetGuards();

        $this->withToken($customerToken)
            ->getJson('/api/v1/test-data')
            ->assertStatus(403);
    }

    public function test_development_seeders_reject_unsafe_environments(): void
    {
        $this->assertSame(
            ':memory:',
            \Illuminate\Support\Facades\DB::connection()
                ->getDatabaseName()
        );

        $staff = $this->makeStaff('Sales');

        $originalEnvironment = app()->environment();

        $tables = [
            'users',
            'customers',
            'shipping_modes',
            'quotations',
            'invoices',
            'payments',
            'incomes',
            'personal_access_tokens',
        ];

        $counts = [];

        foreach ($tables as $table) {
            $counts[$table] =
                \Illuminate\Support\Facades\DB::table($table)->count();
        }

        try {
            foreach (['production', 'staging', 'unknown'] as $environment) {
                app()->instance('env', $environment);

                foreach ([
                    \Database\Seeders\DatabaseSeeder::class,
                    \Database\Seeders\TestDataSeeder::class,
                ] as $seederClass) {
                    $blocked = false;

                    try {
                        (new $seederClass())->run();
                    } catch (\LogicException $exception) {
                        $this->assertSame(
                            'Development seeders are allowed only in local or testing environments.',
                            $exception->getMessage()
                        );

                        $blocked = true;
                    }

                    $this->assertTrue(
                        $blocked,
                        $seederClass . ' must reject ' . $environment
                    );

                    foreach ($counts as $table => $count) {
                        $this->assertDatabaseCount($table, $count);
                    }
                }
            }
        } finally {
            app()->instance('env', $originalEnvironment);
        }

        $this->assertDatabaseHas('users', [
            'id' => $staff->id,
        ]);

        $this->assertSame('Sales', $staff->fresh()->role);
        $this->assertTrue($staff->fresh()->is_active);
    }

    private function staffMockReadEndpoints(): array
    {
        return [
            '/api/v1/china-sync/mock/status',
            '/api/v1/china-sync/mock/data',
            '/api/v1/china-sync/mock/packages',
            '/api/v1/china-sync/mock/packages/SYNTHETIC-TRACKING',
            '/api/v1/china-sync/mock/containers',
            '/api/v1/china-sync/mock/containers/SYNTHETIC-CONTAINER',
        ];
    }

    private function assertStaffMockDenied(
        int $status,
        ?string $token = null
    ): void {
        foreach ($this->staffMockReadEndpoints() as $endpoint) {
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            if ($token !== null) {
                $this->withToken($token);
            }

            $this->getJson($endpoint)
                ->assertStatus($status);
        }

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        if ($token !== null) {
            $this->withToken($token);
        }

        $this->postJson('/api/v1/china-sync/mock/sync', [
            'Token' => 'synthetic-isolated-mock-test-token',
        ])->assertStatus($status);
    }

    public function test_staff_mock_security_rejects_guests(): void
    {
        $this->assertStaffMockDenied(401);
    }

    public function test_staff_mock_security_rejects_unauthorized_accounts(): void
    {
        $staff = $this->makeStaff('Sales', []);

        $inactive = $this->makeStaff(
            'Super Admin',
            ['*'],
            false
        );

        $customer = \App\Models\Customer::create([
            'customer_id' => 'HFL99006',
            'customer_code' => 'HFL99006',
            'username' => 'synthetic-mock-customer',
            'full_name' => 'Synthetic Mock Security Customer',
            'status' => 'Active',
        ]);

        foreach ([$staff, $inactive, $customer] as $account) {
            $token = $account
                ->createToken('synthetic-mock-security')
                ->plainTextToken;

            $this->assertStaffMockDenied(403, $token);
        }
    }

    public function test_staff_mock_security_separates_view_and_manage_permissions(): void
    {
        $viewer = $this->makeStaff(
            'Sales',
            ['china_sync.view']
        );

        $manager = $this->makeStaff(
            'Sales',
            ['china_sync.manage']
        );

        $viewerToken = $viewer
            ->createToken('synthetic-mock-viewer')
            ->plainTextToken;

        $managerToken = $manager
            ->createToken('synthetic-mock-manager')
            ->plainTextToken;

        foreach ($this->staffMockReadEndpoints() as $endpoint) {
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            $this->withToken($viewerToken)
                ->getJson($endpoint)
                ->assertJsonPath('success', false)
                ->assertJsonPath('status', 'disabled');

            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            $this->withToken($managerToken)
                ->getJson($endpoint)
                ->assertStatus(403);
        }

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->withToken($viewerToken)
            ->postJson('/api/v1/china-sync/mock/sync')
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->withToken($managerToken)
            ->postJson('/api/v1/china-sync/mock/sync')
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'disabled');
    }

    public function test_staff_mock_security_never_enables_legacy_mock_sync(): void
    {
        config([
            'china_mock.enabled' => true,
            'china_mock.token' =>
                'synthetic-isolated-mock-test-token',
        ]);

        $admin = $this->makeStaff('Super Admin', ['*']);

        $token = $admin
            ->createToken('synthetic-mock-admin')
            ->plainTextToken;

        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Queue::fake();

        $tables = [
            'customers',
            'packages',
            'containers',
            'container_packages',
            'shipments',
            'tracking_events',
            'container_tracking_events',
            'package_sync_logs',
        ];

        $snapshot = static function (array $tables): array {
            $result = [];

            foreach ($tables as $table) {
                $rows = \Illuminate\Support\Facades\DB::table($table)
                    ->get()
                    ->map(static fn ($row) => serialize((array) $row))
                    ->all();

                sort($rows, SORT_STRING);

                $result[$table] = hash(
                    'sha256',
                    serialize($rows)
                );
            }

            return $result;
        };

        $before = $snapshot($tables);

        $originalEnvironment = app()->environment();

        try {
            foreach ([
                'production',
                'staging',
                'local',
                'testing',
            ] as $environment) {
                app()->instance('env', $environment);

                foreach ($this->staffMockReadEndpoints() as $endpoint) {
                    $this->app['auth']->forgetGuards();
                    $this->flushHeaders();

                    $this->withToken($token)
                        ->getJson($endpoint)
                        ->assertJsonPath('success', false)
                        ->assertJsonPath('status', 'disabled');
                }

                $this->app['auth']->forgetGuards();
                $this->flushHeaders();

                $this->withToken($token)
                    ->postJson('/api/v1/china-sync/mock/sync', [
                        'force' => true,
                        'Token' =>
                            'synthetic-isolated-mock-test-token',
                    ])
                    ->assertJsonPath('success', false)
                    ->assertJsonPath('status', 'disabled');

                $this->assertSame(
                    $before,
                    $snapshot($tables)
                );
            }
        } finally {
            app()->instance('env', $originalEnvironment);
        }

        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_guest_cannot_access_dashboard(): void
    {
        $this->getJson('/api/v1/dashboard')
            ->assertStatus(401);
    }

    public function test_staff_without_permission_gets_403(): void
    {
        Sanctum::actingAs($this->makeStaff());

        $this->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    public function test_staff_with_permission_passes_authorization(): void
    {
        Sanctum::actingAs(
            $this->makeStaff('Sales', ['dashboard.view'])
        );

        $response = $this->getJson('/api/v1/dashboard');

        $this->assertNotEquals(401, $response->status());
        $this->assertNotEquals(403, $response->status());
    }

    public function test_inactive_staff_gets_403(): void
    {
        Sanctum::actingAs(
            $this->makeStaff('Sales', ['dashboard.view'], false)
        );

        $this->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    public function test_super_admin_passes_permission_check(): void
    {
        Sanctum::actingAs(
            $this->makeStaff('Super Admin')
        );

        $response = $this->getJson('/api/v1/dashboard');

        $this->assertNotEquals(401, $response->status());
        $this->assertNotEquals(403, $response->status());
    }

    public function test_regular_staff_cannot_access_staff_management(): void
    {
        Sanctum::actingAs(
            $this->makeStaff('Admin', ['dashboard.view'])
        );

        $this->getJson('/api/v1/users')
            ->assertStatus(403);
    }
}
