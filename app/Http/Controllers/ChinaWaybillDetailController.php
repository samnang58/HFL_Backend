<?php

namespace App\Http\Controllers;

use App\Services\ChinaWaybillDetailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class ChinaWaybillDetailController extends Controller
{
    public function __invoke(Request $request, ChinaWaybillDetailService $service): JsonResponse
    {
        $reply = static fn (array $body, int $status = 200) => response()
            ->json($body, $status)->header('Cache-Control', 'private, no-store');
        // GET only: HEAD must not trigger a provider request. The existing
        // global mutation-audit middleware is left unchanged.
        if (!$request->isMethod('GET')) {
            return $reply(['message' => 'Method not allowed.'], 405);
        }
        if (!$service->enabled()) {
            return $reply(['message' => 'Waybill detail pilot is disabled.'], 503);
        }
        $waybill = $request->query('waybillNumber');
        if (!is_string($waybill) || !preg_match('/\A[A-Za-z0-9-]{1,64}\z/D', $waybill)) {
            return $reply(['message' => 'Enter a valid waybill number.'], 422);
        }
        if (!$service->allowed($waybill)) {
            return $reply(['message' => 'Waybill is not approved for this pilot.'], 403);
        }
        try {
            return $reply(['data' => $service->query($waybill)]);
        } catch (RuntimeException $exception) {
            return $reply(['message' => 'China waybill detail query failed.'], 502);
        }
    }
}
