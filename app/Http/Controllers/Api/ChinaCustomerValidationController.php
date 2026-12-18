<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Customer;
use App\Services\ChinaCustomerSyncService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Laravel\Sanctum\PersonalAccessToken;
use InvalidArgumentException;

final class ChinaCustomerValidationController extends Controller
{
    public function __invoke(
        Request $request,
        ChinaCustomerSyncService $service
    ): JsonResponse {
        $user = $request->user('sanctum');

        $token = $user instanceof User
            ? $user->currentAccessToken()
            : null;

        if (
            !($user instanceof User) ||
            !($token instanceof PersonalAccessToken) ||
            $token->abilities !== ['china:customers:validate'] ||
            $user->role !== 'china_customer_api' ||
            !$user->is_active
        ) {
            return $this->reply(['message' => 'Forbidden'], 403);
        }

        $id = $request->input('customer_id');
        $mark = $request->input('shipping_mark');

        foreach ([$id, $mark] as $value) {
            if (
                !is_string($value) ||
                preg_match('/^[A-Z0-9]{3,20}$/D', $value) !== 1
            ) {
                return $this->reply([
                    'message' => 'Invalid request format',
                ], 422);
            }
        }

        if ($id !== $mark) {
            return $this->reply(['valid' => false]);
        }

        $customers = Customer::query()
            ->where('customer_id', $id)
            ->limit(2)
            ->get([
                'customer_id',
                'customer_code',
                'full_name',
                'status',
            ]);

        if ($customers->count() !== 1) {
            return $this->reply(['valid' => false]);
        }

        $customer = $customers->first();

        if (
            $customer->customer_id !== $id ||
            $customer->customer_code !== $mark
        ) {
            return $this->reply(['valid' => false]);
        }

        try {
            $payload = $service->buildPayload($customer);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['valid' => false]);
        }

        return $this->reply([
            'valid' => $payload['status'] === 'active',
        ]);
    }

    private function reply(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()->json($data, $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
