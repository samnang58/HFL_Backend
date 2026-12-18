<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerSyncLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerController extends CrudController
{
    protected string $model = Customer::class;

    protected array $rules = [
        'full_name' => 'required|string|max:255',
        'company_name' => 'nullable|string|max:255',
        'username' => ['nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
        'password' => 'nullable|string|min:6|max:100',
        'phone' => 'nullable|string|max:50',
        'telegram' => 'nullable|string|max:100',
        'email' => 'nullable|email',
        'address' => 'nullable|string',
        'province' => 'nullable|string',
        'customer_group' => 'nullable|string',
        'sales_owner' => 'nullable|string|max:255',
        'sales_owner_id' => 'nullable|integer|exists:users,id',
        'registration_date' => 'nullable|date_format:Y-m-d',
        'status' => 'nullable|string',
        'notes' => 'nullable|string',
        'created_by' => 'nullable|integer|exists:users,id',
    ];

    private static function validateRegisteredCustomerId($attribute, $value, $fail): void
    {
        if (!is_string($value) || preg_match('/^[A-Z0-9]{3,20}$/D', $value) !== 1) {
            $fail('Customer ID must contain a registered prefix and 1–12 letters/numbers.');
            return;
        }

        // Resolve the ID using registered prefixes, not an alphabetic-only regex.
        // Overlapping prefixes are disallowed when registering new ones.
        $prefixes = DB::table('customer_id_prefixes')->pluck('prefix');
        foreach ($prefixes as $prefix) {
            if (is_string($prefix)
                && preg_match('/^[A-Z0-9]{2,8}$/D', $prefix) === 1
                && str_starts_with($value, $prefix)
                && preg_match('/^[A-Z0-9]{1,12}$/D', substr($value, strlen($prefix))) === 1) {
                return;
            }
        }

        $fail('Customer ID needs a registered prefix and 1–12 letters/numbers.');
    }

    protected function searchColumns(): array
    {
        return [
            'customer_id',
            'customer_code',
            'username',
            'full_name',
            'company_name',
            'phone',
            'email',
        ];
    }

    public function index(Request $request)
    {
        $query = Customer::query()
            ->where(function ($q) {
                $q->whereNull('customer_id')
                  ->orWhere('customer_id', 'not like', 'HFLTEST%');
            })
            ->with([
                'salesOwner:id,name,email,role',
                'createdBy:id,name,email,role'
            ]);

        // Opt-in response shape: existing dropdown and legacy consumers
        // continue to receive the original array until individually migrated.
        if ($request->has('paginate')) {
            $request->validate(['paginate' => 'required|boolean']);

            if ($request->boolean('paginate')) {
                return $this->paginatedCustomers($request, $query);
            }
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                foreach ($this->searchColumns() as $column) {
                    $q->orWhere($column, 'like', '%' . $search . '%');
                }
            });
        }

        return $this->ok(
            $query->orderByDesc('id')->get(),
            'Customers retrieved successfully'
        );
    }

    private function paginatedCustomers(
        Request $request,
        \Illuminate\Database\Eloquent\Builder $query
    ) {
        $data = $request->validate([
            'search' => 'nullable|string|max:100',
            'page' => 'sometimes|required|integer|min:1|max:100000',
            'per_page' => 'sometimes|required|integer|min:1|max:100',
            'customer_group' => 'nullable|string|max:255',
            'status' => 'nullable|in:Active,Inactive',
            'sales_owner_id' => 'nullable|integer|min:1',
        ]);

        // Global summaries use the same visibility scope, not the current page.
        // Opt-in pagination callers receive these extra fields; legacy arrays do not change.
        // Compute global totals and group choices in one database round trip.
        // Empty group names contribute to totals, but not to the group choices.
        $groupSummaries = (clone $query)->toBase()->selectRaw(
            "COALESCE(customer_group, 'General') AS group_name, "
            . "COUNT(*) AS total, "
            . "COALESCE(SUM(CASE WHEN LOWER(COALESCE(status, 'Active')) = 'active' THEN 1 ELSE 0 END), 0) AS active, "
            . "COALESCE(SUM(CASE WHEN TRIM(COALESCE(company_name, '')) <> '' THEN 1 ELSE 0 END), 0) AS companies"
        )->groupByRaw("COALESCE(customer_group, 'General')")
            ->orderBy('group_name')->get();
        $summary = (object) [
            'total' => 0, 'active' => 0, 'companies' => 0,
        ];
        $groups = [];
        foreach ($groupSummaries as $group) {
            $summary->total += (int) $group->total;
            $summary->active += (int) $group->active;
            $summary->companies += (int) $group->companies;
            if ($group->group_name !== '') {
                $groups[] = $group->group_name;
            }
        }

        $search = trim($data['search'] ?? '');
        if ($search !== '') {
            // Treat LIKE metacharacters literally, without interpolating input.
            $pattern = '%' . strtr($search, [
                '!' => '!!', '%' => '!%', '_' => '!_',
            ]) . '%';

            $query->where(function ($q) use ($pattern) {
                foreach ($this->searchColumns() as $column) {
                    $q->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$pattern]);
                }
                $q->orWhereRaw("sales_owner LIKE ? ESCAPE '!'", [$pattern]);
                $q->orWhereHas('salesOwner', function ($owner) use ($pattern) {
                    $owner->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
                });
            });
        }

        if (isset($data['customer_group'])) {
            $query->where(function ($q) use ($data) {
                $q->where('customer_group', $data['customer_group']);
                if ($data['customer_group'] === 'General') {
                    $q->orWhereNull('customer_group');
                }
            });
        }

        if (isset($data['status'])) {
            $query->where(function ($q) use ($data) {
                $q->where('status', $data['status']);
                if ($data['status'] === 'Active') {
                    $q->orWhereNull('status');
                }
            });
        }

        if (isset($data['sales_owner_id'])) {
            $query->where('sales_owner_id', $data['sales_owner_id']);
        }

        $page = $query->orderByDesc('id')->paginate(
            (int) ($data['per_page'] ?? 50),
            ['*'],
            'page',
            (int) ($data['page'] ?? 1)
        )->appends(['paginate' => 1] + $data)->toArray();
        $page['stats'] = [
            'total' => (int) $summary->total,
            'active' => (int) $summary->active,
            'inactive' => (int) $summary->total - (int) $summary->active,
            'companies' => (int) $summary->companies,
        ];
        $page['groups'] = $groups;

        return $this->ok($page, 'Customers retrieved successfully');
    }

    public function show360($id)
    {
        $customer = Customer::where(function ($q) {
                $q->whereNull('customer_id')
                  ->orWhere('customer_id', 'not like', 'HFLTEST%');
            })->with('salesOwner:id,name,email,role')->findOrFail($id);

        $packages = \App\Models\Package::where('customer_id', $customer->customer_id)
            ->with('containers')
            ->orderByDesc('id')->get();

        $containerIds = $packages->flatMap(fn ($p) => $p->containers->pluck('id'))->unique()->values();
        $containers = $containerIds->isEmpty() ? collect() : \App\Models\Container::with('shipment')->whereIn('id', $containerIds)->get();

        $shipmentIds = $containers->pluck('shipment_id')->filter()->unique()->values();
        $shipments = $shipmentIds->isEmpty() ? collect() : \App\Models\Shipment::with(['containers','trackingEvents'])->whereIn('id', $shipmentIds)->get();

        $packageIds = $packages->pluck('id');
        $tracking = $packageIds->isEmpty() ? collect() : \App\Models\TrackingEvent::forPackageIds($packageIds)->orderByDesc('event_at')->get();

        $invoices = \App\Models\Invoice::where('customer_id', $customer->customer_id)
            ->where('is_test', false)->orderByDesc('created_at')->get();
        $payments = \App\Models\Payment::where('customer_id', $customer->customer_id)
            ->where('is_test', false)->orderByDesc('paid_at')->get();

        $invoiced = (float) $invoices->sum('grand_total');
        $paid = (float) $payments->where('status', 'Confirmed')->sum('amount');

        return $this->ok([
            'customer' => $customer,
            'packages' => $packages,
            'containers' => $containers,
            'shipments' => $shipments,
            'tracking' => $tracking,
            'invoices' => $invoices,
            'payments' => $payments,
            'summary' => [
                'packages' => $packages->count(),
                'containers' => $containers->count(),
                'shipments' => $shipments->count(),
                'total_cbm' => (float) $packages->sum('total_cbm'),
                'total_weight' => (float) $packages->sum('total_weight'),
                'invoiced' => $invoiced,
                'paid' => $paid,
                'outstanding' => max(0, $invoiced - $paid),
            ],
        ], 'Customer 360');
    }

    public function show($id)
    {
        $customer = Customer::where(function ($q) {
                $q->whereNull('customer_id')
                  ->orWhere('customer_id', 'not like', 'HFLTEST%');
            })->with([
            'salesOwner:id,name,email,role'
        ])->findOrFail($id);

        return $this->ok(
            $customer,
            'Customer retrieved successfully'
        );
    }

    public function store(Request $request)
    {
        $rules = $this->rules;
        // The new Customer ID is entered manually in Customer Management.
        $rules['customer_id'] = [
            'required',
            'string',
            static function ($attribute, $value, $fail) { self::validateRegisteredCustomerId($attribute, $value, $fail); },
            Rule::unique('customers', 'customer_id'),
            Rule::unique('customers', 'customer_code'),
            Rule::unique('customers', 'username'),
        ];
        $rules['username'][] = Rule::unique('customers', 'username');
        $rules['username'][] = Rule::unique('customers', 'customer_id');
        $rules['password'] = [
            'bail',
            'required',
            'string',
            'min:6',
            'max:100',
            static function ($attribute, $value, $fail): void {
                if (is_string($value) && (
                    strlen($value) > 72 || str_contains($value, "\0")
                )) {
                    $fail('The password must not exceed 72 bytes or contain null bytes.');
                }
            },
        ];

        $data = $request->validate($rules, [
            'username.regex' => 'Username may only contain letters, numbers, dot, underscore and dash.',
            'username.unique' => 'This username is already used by another customer.',
            'customer_id.required' => 'Please enter a manual Customer ID (registered prefix plus letters/numbers).',
            'customer_id.regex' => 'Customer ID must use a registered prefix followed by 1–12 letters/numbers.',
            'customer_id.unique' => 'This Customer ID is already in use.',
            'password.required' => 'Password is required so the customer can sign in.',
        ]);

        // Use the exact manual ID as the existing customer_id and the unique customer_code.
        // This keeps Customer Management, Packages and Finance using the same public ID.
        $customerId = $data['customer_id'];
        $data['customer_code'] = $customerId;

        // Preserve the existing username behaviour, including the blank = Customer ID option.
        if (empty($data['username']) && Customer::where('username', $customerId)->exists()) {
            throw ValidationException::withMessages([
                'username' => 'Customer ID is already used as another account username.',
            ]);
        }
        $data['username'] = ($data['username'] ?? null) ?: $customerId;
        $data['password'] = Hash::make($data['password']);
        $data['status'] = $data['status'] ?? 'Active';
        $data['registration_date'] =
            $data['registration_date'] ?? now()->toDateString();
        $data['created_by'] = $request->user()?->id;

        // Make sure selected user is a Sales user
        if (!empty($data['sales_owner_id'])) {
            $salesOwner = User::where('id', $data['sales_owner_id'])
                ->where('role', 'Sales')
                ->first();

            if (!$salesOwner) {
                return $this->fail(
                    'Selected Sales Owner is not a valid Sales user.',
                    [],
                    422
                );
            }

            // Keep old text field synchronized
            $data['sales_owner'] = $salesOwner->name;
        }

        $customer = DB::transaction(function () use ($data) {
            $customer = Customer::create($data);

            if (strcasecmp(trim((string) $customer->status), "Active") === 0) {
                CustomerSyncLog::create([
                    "customer_id" => $customer->customer_id,
                    "status" => "pending",
                ]);
            }

            return $customer;
        });

        return $this->ok(
            $customer->load('salesOwner:id,name,email,role'),
            'Customer created successfully'
        );
    }

    public function update(Request $request, $id)
    {
        // Editing keeps the existing database primary key; only an explicit
        // customer_id field requests a public Customer ID change.
        return DB::transaction(function () use ($request, $id) {
            $customer = Customer::where(function ($q) {
                    $q->whereNull('customer_id')
                      ->orWhere('customer_id', 'not like', 'HFLTEST%');
                })->lockForUpdate()->findOrFail($id);

            $rules = $this->rules;
            $rules['password'] = [
                'bail',
                'nullable',
                'string',
                'min:6',
                'max:100',
                static function ($attribute, $value, $fail): void {
                    if (is_string($value) && (
                        strlen($value) > 72 || str_contains($value, "\0")
                    )) {
                        $fail('The password must not exceed 72 bytes or contain null bytes.');
                    }
                },
            ];
            $rules['username'][] = Rule::unique('customers', 'username')->ignore($customer->id);
            $rules['username'][] = Rule::unique('customers', 'customer_id')->ignore($customer->id);
            $rules['customer_id'] = [
                'sometimes', 'required', 'string',
                static function ($attribute, $value, $fail) { self::validateRegisteredCustomerId($attribute, $value, $fail); },
                Rule::unique('customers', 'customer_id')->ignore($customer->id),
                Rule::unique('customers', 'customer_code')->ignore($customer->id),
                Rule::unique('customers', 'username')->ignore($customer->id),
            ];

            $data = $request->validate($rules, [
                'username.regex' => 'Username may only contain letters, numbers, dot, underscore and dash.',
                'username.unique' => 'This username is already used by another customer.',
                'customer_id.regex' => 'Customer ID must use a registered prefix followed by 1–12 letters/numbers.',
                'customer_id.unique' => 'This Customer ID is already used by another customer.',
            ]);

            // The creator and database id never change on edit.
            unset($data['created_by']);

            if (array_key_exists('customer_id', $data)) {
                $newId = $data['customer_id'];
                $previousId = (string) ($customer->customer_id ?? '');
                $previousCode = (string) ($customer->customer_code ?? '');

                if ($newId !== $previousId || ($previousCode !== '' && $newId !== $previousCode)) {
                    $references = [];
                    $keys = ['customer_id', 'customer_code', 'customer_db_id', 'customer_pk',
                        'customer_record_id', 'customer_username', 'client_id', 'client_code'];
                    $schema = DB::connection()->getSchemaBuilder();
                    foreach ($schema->getTables() as $table) {
                        $name = $table['name'];
                        if ($name === 'customers') continue;
                        if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
                            throw ValidationException::withMessages(['customer_id' => 'Review nonstandard tables first.']);
                        }
                        foreach ($schema->getColumns($name) as $column) {
                            if (in_array($column['name'], $keys, true)) {
                                $references[] = (object) [
                                    'TABLE_NAME' => $name, 'COLUMN_NAME' => $column['name'],
                                    'DATA_TYPE' => $column['type_name'],
                                ];
                            }
                        }
                    }

                    $oldIdentifiers = array_values(array_unique(array_filter([
                        $previousId, $previousCode, (string) ($customer->username ?? ''),
                    ], static fn ($value) => $value !== '')));

                    foreach ($references as $ref) {
                        $table = (string) $ref->TABLE_NAME;
                        $column = (string) $ref->COLUMN_NAME;
                        $type = strtolower((string) $ref->DATA_TYPE);

                        if (!preg_match('/^[A-Za-z0-9_]+$/D', $table)
                            || !preg_match('/^[A-Za-z0-9_]+$/D', $column)) {
                            throw ValidationException::withMessages([
                                'customer_id' => 'Customer ID cannot be changed until linked records are reviewed.',
                            ]);
                        }

                        $numericTypes = ['bigint', 'int', 'integer', 'smallint', 'mediumint', 'tinyint', 'decimal'];
                        $textTypes = ['varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext'];

                        if (in_array($type, $numericTypes, true)) {
                            $values = [(int) $customer->id];
                        } elseif (in_array($type, $textTypes, true)) {
                            $values = $oldIdentifiers;
                        } else {
                            throw ValidationException::withMessages([
                                'customer_id' => 'Customer ID change needs a linked-record review.',
                            ]);
                        }

                        if ($values && DB::table($table)->whereIn($column, $values)->exists()) {
                            throw ValidationException::withMessages([
                                'customer_id' => 'This customer has related records. Keep the existing Customer ID, or migrate its references first.',
                            ]);
                        }
                    }
                }

                // Keep both public ID columns aligned when ID edit is requested.
                $data['customer_code'] = $newId;
            }

            // Empty username/password preserve the existing login details.
            if (empty($data['username'])) {
                unset($data['username']);
            }

            if (!empty($data['password'])) {
                $data['password'] = Hash::make($data['password']);
            } else {
                unset($data['password']);
            }

            // The Sales Owner selected when the customer was created
            // remains the owner. Editing profile details never transfers it.
            if (
                array_key_exists('sales_owner_id', $data)
                && (string) ($data['sales_owner_id'] ?? '')
                    !== (string) ($customer->sales_owner_id ?? '')
            ) {
                throw ValidationException::withMessages([
                    'sales_owner_id' =>
                        'Original Sales Owner cannot be changed after customer creation.',
                ]);
            }

            // Ignore an unchanged owner sent by the frontend, and protect
            // the legacy text field from independent modification.
            unset($data['sales_owner_id'], $data['sales_owner']);

            $customer->update($data);

            // Revoke sessions after credential, status or identity changes.
            // Reactivation and identity changes require a fresh login.
            // Ordinary profile edits continue to preserve sessions.
            if ($customer->wasChanged([
                'password',
                'status',
                'username',
                'customer_id',
                'customer_code',
            ])) {
                $customer->tokens()->delete();
            }

            // Record customer changes for future YangCheng sync.
            // No external HTTP request is made here.
            if (
                $customer->wasChanged(['full_name', 'status', 'customer_id', 'customer_code']) &&
                is_string($customer->customer_id) &&
                $customer->customer_id === $customer->customer_code &&
                preg_match('/^[A-Z0-9]{3,20}$/D', $customer->customer_id) === 1 &&
                !str_starts_with($customer->customer_id, 'HFLTEST')
            ) {
                $prior = CustomerSyncLog::where('customer_id', $customer->customer_id)->lockForUpdate()->first();
                if ($prior && $prior->status === 'pending' && $prior->attempts > 0) {
                    throw ValidationException::withMessages(['customer_id' => 'Reconcile pending China delivery before changing sync fields.']);
                }
                CustomerSyncLog::updateOrCreate(
                    ['customer_id' => $customer->customer_id],
                    [
                        'status' => 'pending',
                        'attempts' => 0,
                        'delivery_key' => null,
                        'delivery_hash' => null,
                        'last_error' => null,
                        'last_attempt_at' => null,
                        'synced_at' => null,
                    ]
                );
            }

            // Record changed field names only, never their values.
            // Audit and customer update share the same DB transaction.
            $auditableFields = [
                'full_name',
                'company_name',
                'username',
                'phone',
                'telegram',
                'email',
                'address',
                'province',
                'customer_group',
                'registration_date',
                'status',
                'notes',
                'customer_id',
                'customer_code',
            ];

            $changedFields = array_values(array_intersect(
                array_keys($customer->getChanges()),
                $auditableFields
            ));

            if ($changedFields !== []) {
                \App\Models\AuditLog::create([
                    'user_id' => $request->user()?->id,
                    'user_name' => $request->user()?->name ?? 'System',
                    'action' => 'CUSTOMER_PROFILE_UPDATED',
                    'method' => strtoupper($request->method()),
                    'route' => $request->path(),
                    'entity_type' => 'customers',
                    'entity_id' => (string) $customer->id,
                    'status' => 'success',
                    'response_code' => 200,
                    'metadata' => [
                        'changed_fields' => $changedFields,
                    ],
                ]);
            }

            return $this->ok(
                $customer->fresh()->load(
                    'salesOwner:id,name,email,role',
                    'createdBy:id,name,email,role'
                ),
                'Customer updated successfully'
            );
        });
    }


    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $customer = Customer::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (DB::connection()->getSchemaBuilder()->hasTable('hfl_china_inbox')
                && DB::table('hfl_china_inbox')->where('customer_pk', $customer->id)->exists()) {
                return response()->json(['message' => 'Customer has China waybill history. Keep the record.'], 409);
            }

            $identifiers = array_values(array_unique(array_filter([
                (string) ($customer->customer_id ?? ''),
                (string) ($customer->customer_code ?? ''),
                (string) ($customer->username ?? ''),
            ], static fn ($value) => $value !== '')));

            $tables = [
                'customer_sync_logs',
                'deliveries',
                'incomes',
                'invoices',
                'legacy_packages',
                'notifications',
                'packages',
                'payments',
                'quotations',
                'telegram_customer_links',
                'telegram_notification_logs',
            ];

            foreach ($tables as $table) {
                if (
                    $identifiers &&
                    DB::table($table)
                        ->whereIn('customer_id', $identifiers)
                        ->exists()
                ) {
                    return $this->fail(
                        'This customer has related records. Set the customer status to Inactive instead.',
                        [],
                        409
                    );
                }
            }

            // Remove personal access tokens inside the same transaction.
            $customer->tokens()->delete();
            $customer->delete();

            return $this->ok(null, 'Customer deleted successfully');
        });
    }

}
