<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StaffSalesPerformanceController extends ApiController
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'period' => 'nullable|in:day,week,month,year',
            'date' => 'nullable|date_format:Y-m-d',
        ]);

        $period = $data['period'] ?? 'month';
        $timezone = 'Asia/Phnom_Penh';

        $day = isset($data['date'])
            ? CarbonImmutable::parse($data['date'], $timezone)
            : CarbonImmutable::now($timezone);

        $start = match ($period) {
            'day' => $day->startOfDay(),
            'week' => $day->startOfWeek(),
            'month' => $day->startOfMonth(),
            'year' => $day->startOfYear(),
        };

        $end = match ($period) {
            'day' => $start->addDay(),
            'week' => $start->addWeek(),
            'month' => $start->addMonth(),
            'year' => $start->addYear(),
        };

        // MySQL session timezone is UTC+7 on this Mac.
        // Compare TIMESTAMP values using Cambodia-local boundaries.
        $fromDb = $start->format('Y-m-d H:i:s');
        $toDb = $end->format('Y-m-d H:i:s');

        if (!Schema::hasColumn('customers', 'sales_owner_id')) {
            return response()->json([
                'message' => 'Customer sales-owner column is unavailable.',
            ], 503);
        }

        $staff = DB::table('users')
            ->where('role', 'Sales')
            ->orderBy('name')
            ->get(['id', 'name']);

        $customers = DB::table('customers')
            ->whereNotNull('sales_owner_id')
            ->whereNotNull('customer_id')
            ->where('customer_id', 'not like', 'HFLTEST%')
            ->get(['customer_id', 'sales_owner_id']);

        $ownerByCustomer = $customers->pluck(
            'sales_owner_id', 'customer_id'
        );

        $customerIds = $ownerByCustomer->keys()->all();

        // Aggregate packages separately to avoid invoice join duplication.
        $packages = DB::table('packages')
            ->whereIn('customer_id', $customerIds)
            ->where('created_at', '>=', $fromDb)
            ->where('created_at', '<', $toDb);

        if (Schema::hasColumn('packages', 'is_test')) {
            $packages->where('is_test', false);
        }

        $packageTotals = $packages
            ->select('customer_id')
            ->selectRaw('COUNT(*) as package_count')
            ->selectRaw('COALESCE(SUM(total_cbm), 0) as cbm')
            ->groupBy('customer_id')
            ->get();

        // Aggregate invoices separately. Never add package grand_total.
        $invoiceTotals = DB::table('invoices')
            ->whereIn('customer_id', $customerIds)
            ->where('is_test', false)
            ->whereNotIn('status', ['Cancelled', 'Void', 'Draft'])
            ->where('created_at', '>=', $fromDb)
            ->where('created_at', '<', $toDb)
            ->select('customer_id')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('COALESCE(SUM(grand_total), 0) as revenue')
            ->groupBy('customer_id')
            ->get();

        $rows = [];

        foreach ($staff as $person) {
            $rows[$person->id] = [
                'staff_id' => (int) $person->id,
                'staff_name' => $person->name,
                'customer_count' => 0,
                'package_count' => 0,
                'invoice_count' => 0,
                'cbm' => 0.0,
                'revenue' => 0.0,
            ];
        }

        foreach ($customers as $customer) {
            $id = (int) $customer->sales_owner_id;
            if (isset($rows[$id])) {
                $rows[$id]['customer_count']++;
            }
        }

        foreach ($packageTotals as $item) {
            $id = (int) (
                $ownerByCustomer[$item->customer_id] ?? 0
            );
            if (isset($rows[$id])) {
                $rows[$id]['package_count'] +=
                    (int) $item->package_count;
                $rows[$id]['cbm'] += (float) $item->cbm;
            }
        }

        foreach ($invoiceTotals as $item) {
            $id = (int) (
                $ownerByCustomer[$item->customer_id] ?? 0
            );
            if (isset($rows[$id])) {
                $rows[$id]['invoice_count'] +=
                    (int) $item->invoice_count;
                $rows[$id]['revenue'] += (float) $item->revenue;
            }
        }

        $result = collect(array_values($rows))
            ->map(function ($row) {
                $row['cbm'] = round($row['cbm'], 4);
                $row['revenue'] = round($row['revenue'], 2);
                return $row;
            })
            ->sortByDesc('cbm')
            ->values();

        return $this->ok([
            'period' => $period,
            'timezone' => $timezone,
            'from' => $start->toDateString(),
            'to_exclusive' => $end->toDateString(),
            'date_basis' => 'created_at',
            'revenue_type' => 'billed_not_collected',
            'rows' => $result,
            'totals' => [
                'staff_count' => $result->count(),
                'customer_count' => $result->sum('customer_count'),
                'package_count' => $result->sum('package_count'),
                'invoice_count' => $result->sum('invoice_count'),
                'cbm' => round($result->sum('cbm'), 4),
                'revenue' => round($result->sum('revenue'), 2),
            ],
        ]);
    }
}
