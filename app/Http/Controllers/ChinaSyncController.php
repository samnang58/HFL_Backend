<?php

namespace App\Http\Controllers;

use App\Models\PackageSyncLog;
use App\Services\ChinaWayBillService;
use Illuminate\Http\Request;

class ChinaSyncController extends ApiController
{
    private function configured(): bool
    {
        return strtolower(trim((string) config('china_waybill.mode'))) === 'real'
            && trim((string) config('china_waybill.base_url')) !== ''
            && trim((string) config('china_waybill.token')) !== '';
    }

    public function status()
    {
        $mode = strtolower(trim((string) config('china_waybill.mode')));

        return $this->ok([
            'mode' => $mode === 'real' ? 'real' : 'disabled',
            'mock_enabled' => false,
            'configured' => $this->configured(),
            'endpoint' => config('china_waybill.endpoint'),
            'last_sync' => PackageSyncLog::latest('synced_at')->first(),
        ], 'China API status');
    }

    public function preview(
        Request $request,
        ChinaWayBillService $china
    ) {
        if (!$this->configured()) {
            return response()->json([
                'success' => false,
                'mode' => 'disabled',
                'configured' => false,
                'message' => 'Real China API is not configured.',
            ], 503);
        }

        $filters = $request->validate([
            'limit' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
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
            $result = $china->query(
                1,
                (int) ($filters['limit'] ?? 20),
                $filters['inside_no'] ?? null,
                $filters['date_from'] ?? null,
                $filters['date_to'] ?? null
            );
        } catch (\RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'China API preview failed.',
            ], 502);
        }

        return $this->ok($result, 'China API preview');
    }

    public function logs(Request $request)
    {
        $perPage = max(
            1,
            min(100, (int) $request->input('per_page', 20))
        );

        return $this->ok(
            PackageSyncLog::latest('synced_at')->paginate($perPage),
            'China sync logs'
        );
    }
}
