<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Models\PackageSyncLog;
use App\Models\Container;
use App\Models\Shipment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Pricing;
use App\Models\TrackingEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Models\Customer;
use App\Services\ChinaWayBillService;

class PackageController extends CrudController
{
    protected string $model = Package::class;

    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $package = Package::query()->lockForUpdate()->findOrFail($id);
            $schema = DB::connection()->getSchemaBuilder();
            if ($schema->hasColumn('hfl_china_inbox', 'photo_package_id')
                && DB::table('hfl_china_inbox')->where('photo_package_id', $package->id)->exists()) {
                return response()->json(['message' => 'Review linked China warehouse photos before deletion.'], 409);
            }
            if ($schema->hasTable('hfl_waybill_links') &&
                DB::table('hfl_waybill_links')->where('package_id',$package->id)->exists()) {
                return response()->json(['message'=>'Package has reviewed waybill history.'],409);
            }
            return parent::destroy($id);
        });
    }

    /**
     * Global package totals, independent of list pagination.
     */
    public function summary()
    {
        $totals = DB::table('packages')
            ->selectRaw('
                COUNT(*) AS total_packages,
                COALESCE(SUM(total_cbm), 0) AS total_cbm,
                COALESCE(SUM(total_weight), 0) AS total_weight
            ')
            ->first();

        return $this->ok([
            'total_packages' => (int) $totals->total_packages,
            'total_cbm' => (string) $totals->total_cbm,
            'total_weight' => (string) $totals->total_weight,
        ]);
    }


    protected array $rules = [
        'code'             => 'nullable|string',
        'tracking_number'  => 'nullable|string',
        'china_waybill_number' => 'nullable|string|max:255',
        'hfl_package_code' => 'nullable|string|max:255|unique:packages,hfl_package_code',
        'customer_id'     => 'required|string|exists:customers,customer_id',
        'customer_name'   => 'nullable|string',
        'supplier'        => 'nullable|string',
        'product_name'    => 'nullable|string',
        'product_category' => 'nullable|string',
        'quantity'        => 'nullable|integer|min:0',

        'shipping_mode'   => 'required|in:SEA,LAND,AIR',
        'pricing_type'    => 'required|in:GC,SC',

        'from_warehouse'  => 'nullable|string',
        'to_warehouse'    => 'nullable|string',
        'status'          => 'nullable|string',
        'shipping_date'   => 'nullable|date_format:Y-m-d',
        'eta'             => 'nullable|date_format:Y-m-d',

        'boxes'           => 'nullable|array',

        'delivery_fee'    => 'nullable|numeric|min:0',
        'handling_fee'    => 'nullable|numeric|min:0',
        'warehouse_fee'   => 'nullable|numeric|min:0',
        'other_fee'       => 'nullable|numeric|min:0',
        'discount'        => 'nullable|numeric|min:0',
    ];

    protected function searchColumns(): array
    {
        return [
            'package_id',
            'code',
            'tracking_number',
            'china_waybill_number',
            'hfl_package_code',
            'customer_id',
            'customer_name',
            'product_name',
        ];
    }

    /**
     * Package 360: return the package and its connected logistics records.
     */
    public function show($id)
    {
        $package = Package::with(['customer', 'containers'])
            ->findOrFail($id);

        $tracking = \App\Support\BoundedReport::rows(
            TrackingEvent::forPackage($package)
                ->orderByDesc('event_at')
                ->orderByDesc('id')
        );

        $containers = $package->containers;
        $numbers = $containers->pluck('container_number')
            ->filter()->values()->all();

        $packageKey = (string) $package->getKey();

        $matchesShipment = static function ($shipment) use ($packageKey) {
            $ids = is_array($shipment->package_ids)
                ? $shipment->package_ids
                : json_decode((string) $shipment->package_ids, true);

            return is_array($ids) && collect($ids)->contains(
                fn ($id) =>
                    \App\Support\CanonicalDatabaseId::normalize($id)
                    === $packageKey
            );
        };

        $shipmentQuery = Shipment::query();

        if ($numbers !== []) {
            $shipmentQuery->whereIn('container_number', $numbers);
        }

        $shipments = self::matchingPackageRecords(
            $shipmentQuery, $matchesShipment
        );

        if ($shipments->isEmpty() && $numbers !== []) {
            $shipments = self::matchingPackageRecords(
                Shipment::query(), $matchesShipment
            );
        }

        $customerId = $package->customer_id;

        $invoices = collect();
        $payments = collect();

        if (is_string($customerId) && trim($customerId) !== '') {
            $invoices = self::matchingPackageRecords(
                Invoice::query()
                    ->where('is_test', false)
                    ->where('customer_id', $customerId),
                static function ($invoice) use ($customerId, $packageKey) {
                    if ($invoice->customer_id !== $customerId) {
                        return false;
                    }

                    $items = is_array($invoice->items)
                        ? $invoice->items
                        : json_decode((string) $invoice->items, true);

                    return is_array($items) && collect($items)->contains(
                        fn ($item) => is_array($item)
                            && \App\Support\CanonicalDatabaseId::normalize(
                                $item['package_id'] ?? null
                            ) === $packageKey
                    );
                }
            );

            if ($invoices->isNotEmpty()) {
                $payments = \App\Support\BoundedReport::rows(
                    Payment::forInvoiceIds($invoices->pluck('id'))
                        ->where('is_test', false)
                        ->where('customer_id', $customerId)
                        ->latest()
                )->filter(
                    fn ($payment) => $payment->customer_id === $customerId
                )->values();
            }
        }

        return $this->ok([
            'package' => $package,
            'customer' => $package->customer,
            'containers' => $containers,
            'shipments' => $shipments,
            'tracking' => $tracking,
            'invoices' => $invoices,
            'payments' => $payments,
            'connections' => [
                'containers' => $containers->count(),
                'shipments' => $shipments->count(),
                'tracking_events' => $tracking->count(),
                'invoices' => $invoices->count(),
                'payments' => $payments->count(),
            ],
        ], 'Package 360');
    }

    /**
     * Create package
     * Automatically:
     * 1. Calculate CBM
     * 2. Find active pricing
     * 3. Apply pricing
     * 4. Calculate shipping cost
     * 5. Calculate grand total
     */
    /**
     * Staff-uploaded product photos (in addition to the ones from the China API).
     * Files go to public/uploads/package-images/{package id}/ and only the relative
     * path is stored, so the address keeps working when the domain changes.
     */
    public function uploadImages(Request $request, $id)
    {
        $package = Package::findOrFail($id);

        $request->validate([
            'images' => 'required|array|min:1|max:10',
            'images.*' => 'file|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=6000,max_height=6000',
        ], [
            'images.*.mimes' => 'Only JPG, PNG or WEBP photos are allowed.',
            'images.*.max' => 'Each photo must be 5 MB or smaller.',
            'images.*.file' => 'The photo could not be uploaded. Try a smaller image.',
        ]);

        $existing = is_array($package->custom_images) ? $package->custom_images : [];
        $files = $request->file('images');

        if (count($existing) + count($files) > 10) {
            return $this->fail('A package can have at most 10 uploaded photos.', [], 422);
        }

        $dir = public_path('uploads/package-images/' . $package->id);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        foreach ($files as $file) {
            $name = Str::lower(Str::random(16)) . '.' . $file->extension();
            $file->move($dir, $name);
            $existing[] = '/uploads/package-images/' . $package->id . '/' . $name;
        }

        $package->custom_images = array_values($existing);
        $package->save();

        return $this->ok($package->fresh(), 'Photos uploaded.');
    }

    public function deleteImage(Request $request, $id)
    {
        $package = Package::findOrFail($id);
        $data = $request->validate(['url' => 'required|string']);

        $existing = is_array($package->custom_images) ? $package->custom_images : [];

        if (!in_array($data['url'], $existing, true)) {
            return $this->fail('This photo is not an uploaded photo of the package.', [], 404);
        }

        $pattern = '~\A/uploads/package-images/'
            . preg_quote((string) $package->id, '~')
            . '/[a-z0-9]{16}\.(?:jpg|jpeg|png|webp)\z~';

        if (preg_match($pattern, $data['url']) !== 1) {
            return $this->fail(
                'This photo is not an uploaded photo of the package.',
                [],
                404
            );
        }

        $file = public_path(ltrim($data['url'], '/'));
        if (is_file($file)) {
            @unlink($file);
        }

        $package->custom_images = array_values(array_filter($existing, fn ($u) => $u !== $data['url']));
        $package->save();

        return $this->ok($package->fresh(), 'Photo removed.');
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules);

        // Package ID is generated from the database row ID after insert.
        // Do not use Package::count()+1: deletions/concurrent requests can create duplicates.
        // China tracking/waybill remains the original seller/courier number and is never replaced.
        $data['package_id'] = 'TMP-PKG-' . \Illuminate\Support\Str::uuid();
        $data['code'] = $data['code'] ?? null;
        $data['tracking_number'] = $data['tracking_number'] ?? null;

        $data = $this->calculateAndApplyPricing($data);

        $package = Package::create($data);
        $package->package_id = 'PKG-' . str_pad((string) $package->id, 6, '0', STR_PAD_LEFT);
        $package->code = $package->code ?: 'HFL-' . str_pad((string) $package->id, 6, '0', STR_PAD_LEFT);
        $package->save();

        TrackingEvent::create([
            'tracking_number' => $package->tracking_number,
            'package_id'      => $package->id,
            'status'          => $package->status ?? 'CREATED',
            'location'        => $package->from_warehouse,
            'staff_name'      => 'System',
            'note'            => 'Package created',
            'event_at'        => now(),
        ]);

        return $this->ok($package, 'Created');
    }

    /**
     * Recalculate the package CBM/weight pricing snapshot after warehouse measurement.
     */
    public function recalculatePricing(Package $package): Package
    {
        $data = $this->calculateAndApplyPricing($package->toArray());
        unset($data['id'], $data['created_at'], $data['updated_at']);
        $package->update($data);

        return $package->fresh();
    }

    /**
     * Update package
     *
     * Pricing is recalculated when package information changes.
     */
    public function update(Request $request, $id)
    {
        $package = Package::findOrFail($id);

        $oldStatus = $package->status;

        $rules = $this->rules;

        foreach ($rules as $field => $rule) {
            $rules[$field] = str_replace('required|', '', $rule);
        }

        // The package being edited must not collide with its own code.
        $rules['hfl_package_code'] = [
            'nullable', 'string', 'max:255',
            \Illuminate\Validation\Rule::unique('packages', 'hfl_package_code')->ignore($package->id),
        ];

        $data = $request->validate($rules);

        // Package status is controlled by the operational endpoints. The generic
        // CRUD update must never bypass the logistics workflow.
        if (array_key_exists('status', $data) && $data['status'] !== null && $data['status'] !== $oldStatus) {
            return $this->fail(
                "Package status cannot be changed through the generic update endpoint. Use the operational workflow action for {$data['status']}.",
                ['status' => ['Current package status: ' . ($oldStatus ?: 'Unknown')]],
                422
            );
        }

        // Once billing starts, package financial/measurement data is locked.
        // This prevents editing CBM/rates after an invoice or payment exists.
        $lockedStatuses = [
            'Ready for Billing',
            'Invoiced',
            'Partially Paid',
            'Ready for Delivery',
            'Scheduled',
            'Out for Delivery',
            'Delivered',
            'Cancelled',
            'Returned',
            'Customer Received',
        ];
        $financialFields = [
            'boxes', 'shipping_mode', 'pricing_type', 'from_warehouse', 'to_warehouse',
            'delivery_fee', 'handling_fee', 'warehouse_fee', 'other_fee', 'discount',
        ];

        if (in_array($oldStatus, $lockedStatuses, true)) {
            $attemptedLockedFields = array_values(array_intersect(array_keys($data), $financialFields));
            if ($attemptedLockedFields) {
                return $this->fail(
                    'Package measurement and billing fields are locked after billing starts.',
                    ['fields' => $attemptedLockedFields],
                    422
                );
            }
        }

        $merged = array_merge(
            $package->toArray(),
            $data
        );

        // Recalculate only before the billing lock. Billing/Payment use the
        // database snapshot already stored on the package/invoice.
        if (!in_array($oldStatus, $lockedStatuses, true)) {
            $merged = $this->calculateAndApplyPricing($merged);
        }

        unset($merged['status']);
        $package->update($merged);

        $newStatus = $package->status;

        if ($newStatus !== $oldStatus) {
            TrackingEvent::create([
                'tracking_number' => $package->tracking_number,
                'package_id'      => $package->id,
                'status'          => $newStatus,
                'location'        =>
                    $package->warehouse_location
                    ?? $package->to_warehouse,
                'staff_name'      => 'Operations',
                'note'            => 'Package status changed',
                'event_at'        => now(),
            ]);
        }

        return $this->ok($package, 'Updated');
    }


    /**
     * Resolve the active database pricing for a package without forcing warehouse staff
     * to manually choose a rate. Matching is deterministic and never invents a price:
     * 1) exact route, 2) normalized warehouse name (e.g. "Yiwu Warehouse" -> "Yiwu"),
     * 3) generic China-origin pricing, only when that rule is explicitly configured.
     */
    public function findActivePricingForPackage(
        string $shippingMode,
        string $pricingType,
        string $origin,
        string $destination
    ): ?Pricing {
        return app(\App\Services\PackagePricingService::class)->findActivePricingForPackage(...func_get_args());
    }

    /**
     * Scan a package using any operational identifier.
     * Returns the package 360 payload so warehouse staff can immediately act on it.
     */

    public function scan(Request $request)
    {
        $value = trim((string) $request->input('value', ''));
        if ($value === '') {
            return $this->fail('Scan value is required.', [], 422);
        }

        $package = Package::with(['customer', 'containers'])->where(function ($q) use ($value) {
            foreach ([
                'package_id', 'code', 'tracking_number', 'china_waybill_number', 'hfl_package_code', 'customer_id',
                'customer_name', 'product_name',
            ] as $column) {
                $q->orWhere($column, $value);
            }
        })->first();

        if (!$package) {
            return $this->fail('Package not found: '.$value, [], 404);
        }

        return $this->show($package->id);
    }

    /**
     * Confirm physical receipt at a China warehouse.
     * This is intentionally separate from China API synchronization: API sync imports
     * the record, while this action confirms that warehouse staff physically received it.
     */

    /**
     * Update movement for one package only.
     * Financial workflow statuses are intentionally preserved.
     */
    public function updateMovement(Request $request, $id)
    {
        $data = $request->validate([
            'status' => 'required|string|in:Pending,Loading,Departed China,In Transit,Cambodia Port,Customs,Cambodia Warehouse,Received,Received at China Warehouse',
            'location' => 'required|string|max:255',
            'note' => 'nullable|string|max:1000',
        ]);

        return DB::transaction(function () use ($id, $data) {
            $package = Package::whereKey($id)->lockForUpdate()->firstOrFail();

            $transportStatuses = [
                'Order Created',
                'Received at China Warehouse',
                'Waiting Shipment',
                'Pending',
                'Loading',
                'Departed China',
                'In Transit',
                'Cambodia Port',
                'Customs',
                'Cambodia Warehouse',
                'Received',
            ];

            $package->warehouse_location = $data['location'];

            // Do not overwrite billing, payment, delivery, or pickup workflow states.
            if (in_array($package->status, $transportStatuses, true)) {
                $package->status = $data['status'];
            }

            $package->save();

            TrackingEvent::create([
                'tracking_number' => $package->tracking_number,
                'package_id' => $package->id,
                'status' => $data['status'],
                'location' => $data['location'],
                'warehouse' => $data['location'],
                'staff_name' => auth()->user()?->name ?? 'Operations',
                'note' => $data['note'] ?? 'Package movement updated',
                'event_at' => now(),
            ]);

            return $this->ok(
                $package->fresh(['customer', 'containers']),
                'Package movement updated successfully.'
            );
        });
    }

    public function receiveChina(Request $request, $id)
    {
        $data = $request->validate([
            'warehouse_location' => 'required|string|max:255',
            'note' => 'nullable|string|max:1000',
        ]);

        return DB::transaction(function () use ($id, $data) {
            $package = Package::findOrFail($id);
            $oldStatus = $package->status;
            $oldLocation = $package->warehouse_location;

            if (!in_array($oldStatus, ['Order Created', 'Received at China Warehouse', 'Waiting Shipment'], true)) {
                return $this->fail(
                    'China warehouse receipt cannot move a package backwards from its current workflow stage.',
                    ['package_status' => $oldStatus],
                    422
                );
            }

            $package->warehouse_location = $data['warehouse_location'];
            $package->received_at = $package->received_at ?: now();
            $package->status = 'Received at China Warehouse';

            // Generate HFL's new tracking number only when the China
            // warehouse physically confirms receipt. The China delivery/courier
            // number remains in china_waybill_number and is never overwritten.
            $oldTrackingNumber = $package->tracking_number;
            if (empty($package->tracking_number)) {
                $package->tracking_number = $this->generateHflTrackingNumber($package->id);
            }

            // Keep the separate internal HFL package code as a second identifier.
            if (empty($package->hfl_package_code)) {
                $package->hfl_package_code = $this->generateHflPackageCode($package->id);
            }

            $package->save();

            // Re-key earlier China-warehouse tracking events to the new HFL
            // tracking number so the complete history remains visible from the
            // HFL tracking number after receipt.
            TrackingEvent::forPackage($package)
                ->update(['tracking_number' => $package->tracking_number]);

            if ($oldStatus !== $package->status || $oldLocation !== $package->warehouse_location) {
                TrackingEvent::create([
                    'tracking_number' => $package->tracking_number,
                    'package_id' => $package->id,
                    'status' => $package->status,
                    'location' => $data['warehouse_location'],
                    'warehouse' => 'China Warehouse',
                    'staff_name' => auth()->user()?->name ?? 'China Warehouse',
                    'note' => $data['note'] ?? 'Package physically received at China warehouse',
                    'event_at' => now(),
                ]);
            }

            return $this->ok($package->fresh(['customer', 'containers']), 'Package received at China warehouse.');
        });
    }

    /**
     * Generate the internal HFL China warehouse package code.
     *
     * Example format: YC1000202930
     * The code is intentionally different from the seller/courier waybill.
     */
    /**
     * Generate HFL's new warehouse tracking number.
     * Example: YC100200300
     * This is different from the China delivery/courier waybill.
     */
    private function generateHflTrackingNumber(int $packageId): string
    {
        $number = 100200299 + $packageId;
        $tracking = 'YC' . str_pad((string) $number, 9, '0', STR_PAD_LEFT);

        while (Package::where('tracking_number', $tracking)->exists()) {
            $number++;
            $tracking = 'YC' . str_pad((string) $number, 9, '0', STR_PAD_LEFT);
        }

        return $tracking;
    }

    private function generateHflPackageCode(int $packageId): string
    {
        $number = 1000202929 + $packageId;
        $code = 'YC' . str_pad((string) $number, 10, '0', STR_PAD_LEFT);

        while (Package::where('hfl_package_code', $code)->exists()) {
            $number++;
            $code = 'YC' . str_pad((string) $number, 10, '0', STR_PAD_LEFT);
        }

        return $code;
    }

    /**
     * Sync packages from China API.
     */
    public function syncChina(Request $request)
    {
        $user = $request->user();

        if (
            !$user instanceof \App\Models\User ||
            !$user->is_active ||
            !$user->hasPermission('packages.manage')
        ) {
            return $this->fail(
                'China synchronization is not authorized.',
                [],
                403
            );
        }

        if (
            config('china_waybill.background_submission_enabled') !== true ||
            !\App\Services\ChinaWayBillSubmissionService::integrationEnabled()
        ) {
            return $this->fail(
                'China synchronization is currently disabled.',
                [],
                503
            );
        }

        $filters = $request->validate([
            'inside_no' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        if (
            isset($filters['date_from'], $filters['date_to']) &&
            $filters['date_to'] < $filters['date_from']
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'date_to' => ['The end date must not precede the start date.'],
            ]);
        }

        try {
            $run = app(
                \App\Services\ChinaWayBillSubmissionService::class
            )->submit(
                $filters,
                'api',
                (int) $user->getKey()
            );
        } catch (
            \Illuminate\Auth\Access\AuthorizationException |
            \Illuminate\Validation\ValidationException $e
        ) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fail(
                'China synchronization could not be queued.',
                [],
                503
            )->header('Cache-Control', 'no-store, private');
        }

        if ($run === null) {
            return $this->fail(
                'A China synchronization is already active.',
                [],
                409
            )->header('Cache-Control', 'no-store, private');
        }

        return $this->ok(
            ChinaWayBillRunController::publicSummary($run),
            'China synchronization queued.'
        )->setStatusCode(202)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Sync history.
     */
    public function syncLogs(Request $request)
    {
        return $this->ok(
            PackageSyncLog::latest('synced_at')
                ->paginate(
                    (int) $request->input('per_page', 20)
                ),
            'Sync logs'
        );
    }



    /**
     * Calculate CBM / weight and automatically apply active pricing.
     */
    private function calculateAndApplyPricing(array $data): array
    {
        return app(\App\Services\PackagePricingService::class)->calculateAndApplyPricing($data);
    }

    private static function matchingPackageRecords(
        \Illuminate\Database\Eloquent\Builder $query,
        \Closure $matches
    ): \Illuminate\Support\Collection {
        $result = collect();

        foreach ($query->lazyById(250) as $record) {
            if (!$matches($record)) {
                continue;
            }

            if ($result->count() >= 5000) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'package' => ['Package history exceeds the safe result limit.'],
                ]);
            }

            $result->push($record);
        }

        return $result;
    }

}
