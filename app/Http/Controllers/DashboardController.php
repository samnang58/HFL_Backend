<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\Container;
use App\Models\Invoice;
use App\Models\Income;
use App\Models\Expense;
use App\Models\TrackingEvent;
use App\Models\PackageSyncLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends ApiController
{
    public function index()
    {
        $packageQuery = Package::query();

        $metrics = \App\Services\PackageDashboardMetrics::calculate($packageQuery);
        $packages = (int) $metrics->packages;

        $legacyPackages = Schema::hasTable('legacy_packages')
            ? DB::table('legacy_packages')->count()
            : 0;

        $legacyTrackingEvents = Schema::hasTable('legacy_package_history')
            ? DB::table('legacy_package_history')->count()
            : 0;
        $containers = Container::count();
        $shipments = Shipment::count();

        $inTransit = (int) $metrics->in_transit;
        $waitingReceive = (int) $metrics->waiting_receive;
        $arrivedCambodia = (int) $metrics->arrived_cambodia;
        $readyBilling = (int) $metrics->ready_billing;
        $readyDelivery = (int) $metrics->ready_delivery;
        $delivered = (int) $metrics->delivered;
        $chinaWarehouse = (int) $metrics->china_warehouse;

        $totalCbm = (float) $metrics->total_cbm;
        $totalWeight = (float) $metrics->total_weight;

        $income = (float) Income::where('is_test', false)->sum('amount');
        // Only expenses that were really paid reduce profit (same rule as Finance Control Center).
        $expense = (float) Expense::where('status', 'Paid')->sum('amount');
        $outstanding = (float) Invoice::where('is_test', false)->sum('outstanding');

        $recentActivities = TrackingEvent::query()
            ->orderByDesc('event_at')
            ->limit(5)
            ->get([
                'id', 'tracking_number', 'status', 'location', 'warehouse', 'note', 'event_at',
            ]);

        $lastSync = PackageSyncLog::latest('synced_at')->first();

        return $this->ok([
            'customers' => Customer::count(),
            'packages' => $packages,
            'historical_packages' => $legacyPackages,
            'historical_tracking_events' => $legacyTrackingEvents,
            'total_package_records' => $packages + $legacyPackages,
            'containers' => $containers,
            'shipments' => $shipments,
            'in_transit' => $inTransit,
            'china_warehouse' => $chinaWarehouse,
            'arrived_cambodia' => $arrivedCambodia,
            'waiting_receive' => $waitingReceive,
            'ready_billing' => $readyBilling,
            'ready_delivery' => $readyDelivery,
            'delivered' => $delivered,
            'total_cbm' => round($totalCbm, 4),
            'total_weight' => round($totalWeight, 2),
            'delivered_rate' => $packages > 0 ? round(($delivered / $packages) * 100) : 0,
            'total_income' => $income,
            'total_expense' => $expense,
            'net_profit' => $income - $expense,
            'outstanding' => $outstanding,
            'recent_activities' => $recentActivities,
            'last_sync' => $lastSync,
            'china_api_mode' => (strtolower(trim((string) config('china_waybill.mode'))) === 'real' ? 'real' : 'disabled'),
        ], 'Live dashboard data');
    }
}
