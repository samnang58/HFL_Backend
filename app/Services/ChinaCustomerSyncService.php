<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ChinaCustomerSyncService
{
    public function enabled(): bool
    {
        return config('china_customer_sync.enabled') === true;
    }

    public function buildPayload(Customer $customer): array
    {
        $id = $customer->customer_id;
        $code = $customer->customer_code;

        if (
            !is_string($id) ||
            $id !== $code ||
            preg_match('/^[A-Z0-9]{3,20}$/D', $id) !== 1 ||
            str_starts_with($id, 'HFLTEST')
        ) {
            throw new InvalidArgumentException(
                'Customer is not eligible for China sync.'
            );
        }

        $registered = false;

        foreach (
            DB::table('customer_id_prefixes')->pluck('prefix')
            as $prefix
        ) {
            if (
                is_string($prefix) &&
                preg_match('/^[A-Z0-9]{2,8}$/D', $prefix) === 1 &&
                str_starts_with($id, $prefix) &&
                preg_match(
                    '/^[A-Z0-9]{1,12}$/D',
                    substr($id, strlen($prefix))
                ) === 1
            ) {
                $registered = true;
                break;
            }
        }

        if (!$registered) {
            throw new InvalidArgumentException(
                'Customer prefix is not registered.'
            );
        }

        $name = trim((string) $customer->full_name);
        $status = strtolower(trim((string) $customer->status));

        if (
            $name === '' ||
            !in_array($status, ['active', 'inactive'], true)
        ) {
            throw new InvalidArgumentException(
                'Invalid customer name or status.'
            );
        }

        return [
            'customer_id' => $id,
            'customer_name' => $name,
            'customer_code' => $code,
            'status' => $status,
        ];
    }
}
