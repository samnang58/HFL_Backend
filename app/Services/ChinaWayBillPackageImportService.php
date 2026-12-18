<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PackageSyncLog;
use App\Models\Container;
use App\Models\Shipment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Pricing;
use App\Models\TrackingEvent;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Models\Customer;

final class ChinaWayBillPackageImportService
{
    public function synchronize(
        array $filters,
        ?callable $onFetched = null,
        ?callable $onFinalizing = null
    ): array
    {
        if (config('hfl_exchange.review') === true || !config('hfl_erpnext_auto.china_sync_enabled', false)) {
            throw new \RuntimeException(
                'China synchronization is disabled.'
            );
        }

        $budget = app(ChinaWayBillImportBudget::class);
        $started = now();
        try {
            $result = app(ChinaWayBillService::class)->queryAll(
                $filters['inside_no'] ?? null,
                $filters['date_from'] ?? null,
                $filters['date_to'] ?? null,
                $budget
            );
            $budget->checkFetch();

            $rows = $result['rows'];

            $budget->checkRows(count($rows));
            $budget->checkImport();

            // Record fetched data before the outer import
            // transaction starts. These are not committed-row counts.
            if ($onFetched !== null) {
                $onFetched(count($rows), $result['pages']);
            }

            $budget->checkImport();
            $created = 0; $updated = 0; $duplicates = 0; $failed = 0; $containers = 0; $containerPackages = 0; $errors = [];

            return DB::transaction(function () use ($rows, $budget, &$created, &$updated, &$duplicates, &$failed, &$containers, &$containerPackages, &$errors, $result, $started, $onFinalizing) {
                if (!DB::connection()->getQueryGrammar()->supportsSavepoints()) {
                    throw new \RuntimeException(
                        'China import requires database savepoint support.'
                    );
                }

                foreach ($rows as $row) {
                    $budget->checkImport();

                    $rowLevel = DB::transactionLevel();

                    try {
                        $rowResult = DB::transaction(function () use ($row) {
                            // Counters are local to this savepoint.
                            $created = 0;
                            $updated = 0;
                            $duplicates = 0;
                            $containers = 0;
                            $containerPackages = 0;

                            $tracking = trim((string)($row['Number'] ?? $row['tracking_number'] ?? $row['trackingNumber'] ?? $row['tracking'] ?? ''));
                            if ($tracking === '') throw new \RuntimeException('Missing China waybill Number.');

                            $customerId = trim((string)($row['CustomerNumber'] ?? $row['CustomerId'] ?? $row['customer_id'] ?? ''));
                            if ($customerId === '') {
                                $nextCustomer = ((int) Customer::where('customer_id', 'like', 'HFL%')->count()) + 1;
                                do {
                                    $customerId = 'HFL' . str_pad((string) $nextCustomer, 5, '0', STR_PAD_LEFT);
                                    $nextCustomer++;
                                } while (Customer::where('customer_id', $customerId)->exists());
                            }
                            $customerName = trim((string)($row['CustomerName'] ?? $row['customer_name'] ?? '')) ?: $customerId;
                            Customer::firstOrCreate(['customer_id'=>$customerId], [
                                'full_name'=>$customerName,
                                'company_name'=>$customerName,
                                'status'=>'Active',
                                'registration_date'=>now()->toDateString(),
                            ]);

                            $insideNo = trim((string)($row['InsideNO'] ?? $row['ExternalNO'] ?? ''));
                            $existing = Package::where('china_waybill_number', $tracking)
                                ->orWhere('tracking_number', $tracking)
                                ->first();
                            $data = $this->mapChinaPackage($row, $existing);
                            $data['customer_id'] = $customerId;
                            $data['customer_name'] = $customerName;
                            // Number from China is the original delivery/courier tracking.
                            // Never overwrite an existing HFL tracking number.
                            $data['tracking_number'] = $existing?->tracking_number;
                            $data['china_waybill_number'] = $tracking;
                            $data = app(PackagePricingService::class)->calculateAndApplyPricing($data);
                            if ($existing) {
                                $existing->update($data);
                                $package = $existing->fresh();
                                $updated++; $duplicates++;
                            } else {
                                $data['package_id']='TMP-PKG-'.(string) \Illuminate\Support\Str::uuid();
                                $package=Package::create($data);
                                $package->package_id='PKG-'.str_pad((string)$package->id,6,'0',STR_PAD_LEFT);
                                $package->code=$package->code ?: 'HFL-'.str_pad((string)$package->id,6,'0',STR_PAD_LEFT);
                                $package->save();
                                TrackingEvent::create([
                                    'tracking_number'=>$package->tracking_number ?: $package->china_waybill_number,
                                    'package_id'=>$package->id,
                                    'status'=>$package->status ?: 'Received at China Warehouse',
                                    'location'=>$package->from_warehouse ?: 'China Warehouse',
                                    'staff_name'=>'China API','note'=>'Imported from China API','event_at'=>now(),
                                ]);
                                $created++;
                            }

                            if ($insideNo !== '') {
                                $container = Container::firstOrCreate(['container_number'=>$insideNo], [
                                    'container_type'=>config('china_waybill.defaults.container_type'),
                                    'shipping_mode'=>$package->shipping_mode ?: config('china_waybill.defaults.shipping_mode'),
                                    'origin'=>$package->from_warehouse ?: config('china_waybill.defaults.origin'),
                                    'destination'=>$package->to_warehouse ?: config('china_waybill.defaults.destination'),
                                    'current_location'=>config('china_waybill.defaults.location'),
                                    'status'=>config('china_waybill.defaults.container_status'),
                                ]);
                                if ($container->wasRecentlyCreated) {
                                    $containers++;
                                    \App\Models\ContainerTrackingEvent::create([
                                        'container_id'=>$container->id,
                                        'location'=>$container->current_location ?: 'China Warehouse',
                                        'status'=>$container->status ?: 'Loading',
                                        'event_date'=>now(),
                                        'remarks'=>'Container discovered from China API',
                                    ]);
                                }
                                if (!$container->packages()->where('packages.id',$package->id)->exists()) {
                                    $container->packages()->attach($package->id, ['loaded_at'=>now()]);
                                    $containerPackages++;
                                }
                            }

                            return compact(
                                'created',
                                'updated',
                                'duplicates',
                                'containers',
                                'containerPackages'
                            );
                        });

                        // Merge counters only after row success.
                        $created += $rowResult['created'];
                        $updated += $rowResult['updated'];
                        $duplicates += $rowResult['duplicates'];
                        $containers += $rowResult['containers'];
                        $containerPackages += $rowResult['containerPackages'];
                    } catch (\Throwable $e) {
                        // Transaction-level failures must abort the batch.
                        if (
                            $e instanceof \Illuminate\Database\DeadlockException ||
                            DB::transactionLevel() !== $rowLevel ||
                            !DB::connection()->getPdo()->inTransaction()
                        ) {
                            throw $e;
                        }


                        $failed++;
                        $errors[] = 'China package row could not be imported.';
                    }
                }
                // Preserve the existing execution budget.
                $budget->checkImport();

                $status = $failed === 0
                    ? 'success'
                    : (($created + $updated) === 0
                        ? 'failed'
                        : 'partial');
                PackageSyncLog::create([
                    'source'=>'china_api','status'=>$status,'received'=>count($rows),'created_count'=>$created,
                    'updated_count'=>$updated,'duplicate_count'=>$duplicates,'failed_count'=>$failed,
                    'message'=>(app(ChinaWayBillService::class)->isMock() ? '[FAKE China API] ' : '').'China packages and containers synchronization completed.','errors'=>$errors,'containers_created'=>$containers,'packages_attached'=>$containerPackages,'synced_at'=>$started,
                ]);
                $summary = [
                    'received'=>count($rows),'created'=>$created,'updated'=>$updated,'duplicates'=>$duplicates,
                    'failed'=>$failed,'containers_created'=>$containers,'packages_attached'=>$containerPackages,
                    'mode'=>app(ChinaWayBillService::class)->isMock() ? 'mock' : 'real','pages'=>$result['pages'],'reported_count'=>$result['count'],'synced_at'=>$started,'errors'=>$errors,
                ];

                // Production run finalization shares this
                // transaction with logistics records and the log.
                if ($onFinalizing !== null) {
                    $onFinalizing($summary);
                }

                $budget->checkImport();

                return $summary;
            });
        } catch (\Throwable $e) {
            PackageSyncLog::create([
                'source' => 'china_api',
                'status' => 'failed',
                'message' => 'China API synchronization failed.',
                'failed_count' => 1,
                'synced_at' => $started,
            ]);
            throw new \RuntimeException('China API synchronization failed.');
        }
    }

    private function mapChinaPackage(
        array $row,
        ?Package $existing = null
    ): array {
        validator($row, [
            'shipping_date' => 'nullable|date_format:Y-m-d',
            'eta' => 'nullable|date_format:Y-m-d',
        ])->validate();

        return [

            'code' =>
                $row['code']
                ?? $row['package_code']
                ?? $existing?->code,

            // HFL tracking is created at physical China-warehouse receipt.
            // Upstream China delivery number is stored separately below.
            'tracking_number' => $existing?->tracking_number,

            'customer_id' =>
                $row['customer_id']
                ?? $row['customerId']
                ?? $existing?->customer_id,

            'customer_name' =>
                $row['customer_name']
                ?? $row['customerName']
                ?? $existing?->customer_name,

            'supplier' =>
                $row['supplier']
                ?? $existing?->supplier,

            'product_name' =>
                $row['product_name']
                ?? $row['productName']
                ?? $row['GoodsName']
                ?? $row['name']
                ?? $existing?->product_name,

            'product_category' =>
                $row['product_category']
                ?? $row['category']
                ?? $existing?->product_category,

            'quantity' =>
                (int) (
                    $row['quantity']
                    ?? $existing?->quantity
                    ?? 0
                ),

            'shipping_mode' =>
                $row['shipping_mode']
                ?? $row['shippingMode']
                ?? $existing?->shipping_mode
                ?? 'LAND',

            // STEP 212: Use only explicit source classification.
            'pricing_type' => (static function () use ($row, $existing): ?string {
                $type = strtoupper(trim((string) (
                    $row['pricing_type'] ?? $row['pricingType'] ?? ''
                )));
                $category = strtolower(trim((string) (
                    $row['product_category'] ?? $row['category'] ?? ''
                )));

                if ($category === 'sensitive') {
                    // Conflicting source labels require manual review.
                    return $type === 'GC' ? null : 'SC';
                }

                if (in_array($type, ['GC', 'SC'], true)) {
                    return $type;
                }

                $previous = strtoupper(trim((string) (
                    $existing?->pricing_type ?? ''
                )));
                return in_array($previous, ['GC', 'SC'], true)
                    ? $previous : null;
            })(),

            'from_warehouse' =>
                $row['from_warehouse']
                ?? $row['warehouse']
                ?? $existing?->from_warehouse
                ?? 'China Warehouse',

            'to_warehouse' =>
                $row['to_warehouse']
                ?? $existing?->to_warehouse,

            'status' =>
                $row['status']
                ?? $existing?->status
                ?? 'Received at China Warehouse',

            'shipping_date' =>
                $row['shipping_date']
                ?? $existing?->shipping_date,

            'eta' =>
                $row['eta']
                ?? $existing?->eta,

            'boxes' =>
                $row['boxes']
                ?? $existing?->boxes
                ?? [],

            'total_cbm' => isset($row['CustomerVolume']) ? (float)$row['CustomerVolume'] : ($existing?->total_cbm ?? 0),
            'box_count' => isset($row['ExpressQTY']) ? (int)$row['ExpressQTY'] : ($existing?->box_count ?? 0),
            'china_waybill_number' => $row['Number']
                ?? $row['tracking_number']
                ?? $row['trackingNumber']
                ?? $row['tracking']
                ?? $existing?->china_waybill_number,
            'china_container_number' => $row['InsideNO'] ?? $row['ExternalNO'] ?? null,

            // Product photos from the China API (keep the old ones if none arrive).
            'product_images' => (function () use ($row, $existing) {
                $images = app(ChinaWayBillService::class)->extractImages($row);
                return !empty($images) ? $images : ($existing?->product_images ?: null);
            })(),

            'warehouse_location' =>
                $row['warehouse_location']
                ?? $row['location']
                ?? $existing?->warehouse_location,

            'received_at' =>
                $row['received_at']
                ?? $existing?->received_at,
        ];
    }
}
