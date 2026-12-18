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

final class PackagePricingService
{
    public function findActivePricingForPackage(
        string $shippingMode,
        string $pricingType,
        string $origin,
        string $destination
    ): ?Pricing {
        $today = now()->toDateString();

        $normalize = static function (?string $value): string {
            $value = trim(strtolower((string) $value));
            $value = str_replace([',', '-', '_', '/'], ' ', $value);
            $value = preg_replace('/\s+/', ' ', $value);
            $value = preg_replace('/\s+warehouse$/', '', $value);
            $value = preg_replace('/\s+china$/', '', $value);
            return trim($value);
        };

        // HFL has many China origins, but one final Cambodia warehouse.
        // Pricing therefore matches by Origin + Shipping Mode + Pricing Type,
        // while destination labels are normalized to the same Cambodia warehouse.
        $normalizeDestination = static function (?string $value) use ($normalize): string {
            $v = $normalize($value);
            if ($v === '') return '';
            if (in_array($v, [
                'cambodia',
                'cambodia warehouse',
                'phnom penh',
                'phnom penh warehouse',
                'phnom penh cambodia',
                'phnom penh cambodia warehouse',
            ], true)) {
                return 'cambodia warehouse';
            }
            return $v;
        };

        $normalizedOrigin = $normalize($origin);
        $normalizedDestination = $normalizeDestination($destination);

        $base = Pricing::query()
            ->where('shipping_mode', strtoupper(trim($shippingMode)))
            ->where('pricing_type', strtoupper(trim($pricingType)))
            ->where('status', 'Active')
            ->where(function ($query) use ($today) {
                $query->whereNull('effective_date')
                    ->orWhereDate('effective_date', '<=', $today);
            })
            ->where(function ($query) use ($today) {
                $query->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>=', $today);
            })
            ->orderByDesc('effective_date')
            ->orderByDesc('id');

        $candidates = $base->get();

        // 1) Exact Origin + normalized Cambodia destination.
        $exact = $candidates->first(function ($pricing) use ($normalize, $normalizeDestination, $normalizedOrigin, $normalizedDestination) {
            return $normalize($pricing->origin) === $normalizedOrigin
                && $normalizeDestination($pricing->destination) === $normalizedDestination;
        });
        if ($exact) return $exact;

        // 2) Generic China rule is allowed only when explicitly configured.
        $genericOrigins = ['china', 'all china', 'china warehouses'];
        return $candidates->first(function ($pricing) use ($normalize, $normalizeDestination, $normalizedDestination, $genericOrigins) {
            return in_array($normalize($pricing->origin), $genericOrigins, true)
                && $normalizeDestination($pricing->destination) === $normalizedDestination;
        });
    }

    public function calculateAndApplyPricing(array $data): array
    {
        // Eloquent toArray() may include loaded relationships such as `customer`
        // and `containers`. Those are not database columns on the packages table
        // and must never be passed to Package::update().
        unset($data['customer'], $data['containers']);

        $boxes = $data['boxes'] ?? [];

        $cbm = 0;
        $weight = 0;
        $boxCount = 0;

        foreach ($boxes as $box) {

            $length =
                (float) ($box['length'] ?? 0);

            $width =
                (float) ($box['width'] ?? 0);

            $height =
                (float) ($box['height'] ?? 0);

            $quantity =
                max(
                    0,
                    (int) ($box['quantity'] ?? 1)
                );

            $unit =
                strtolower(
                    (string) ($box['unit'] ?? 'cm')
                );

            if ($unit === 'm') {
                $factor = 1;
            } elseif ($unit === 'mm') {
                $factor = 1000000000;
            } else {
                $factor = 1000000;
            }

            $cbm +=
                (
                    $length *
                    $width *
                    $height *
                    $quantity
                ) / $factor;

            $weight +=
                (float) ($box['weight'] ?? 0);

            $boxCount += $quantity;
        }

        $hasDimensions = count($boxes) > 0 && $cbm > 0;
        if ($hasDimensions) {
            $data['total_cbm'] = round($cbm, 6);
            $data['box_count'] = $boxCount;
        } else {
            $data['total_cbm'] = round((float)($data['total_cbm'] ?? 0), 6);
            $data['box_count'] = (int)($data['box_count'] ?? 0);
        }

        $data['total_weight'] = round($weight > 0 ? $weight : (float)($data['total_weight'] ?? 0), 3);

        /*
         * Find active pricing from database.
         *
         * IMPORTANT:
         * Pricing is NEVER hard-coded here.
         */
        $shippingMode =
            strtoupper(
                (string) ($data['shipping_mode'] ?? '')
            );

        $pricingType =
            strtoupper(
                (string) ($data['pricing_type'] ?? '')
            );

        $origin =
            trim(
                (string) ($data['from_warehouse'] ?? '')
            );

        $destination =
            trim(
                (string) ($data['to_warehouse'] ?? '')
            );

        $pricing = null;

        if (
            in_array($shippingMode, ['SEA', 'LAND', 'AIR'], true)
            && in_array($pricingType, ['GC', 'SC'], true)
            && $destination !== ''
        ) {
            $pricing = $this->findActivePricingForPackage(
                $shippingMode,
                $pricingType,
                $origin,
                $destination
            );
        }

        /*
         * If pricing is found, snapshot the pricing
         * information onto the package.
         */
        if ($pricing) {

            $data['pricing_id'] =
                $pricing->pricing_id;

            $data['pricing_rate_type'] =
                $pricing->rate_type;

            $data['shipping_rate'] =
                (float) $pricing->rate;

            $minimumCbm =
                (float) (
                    $pricing->minimum_cbm ?? 0
                );

            $rateType =
                strtoupper(
                    (string) $pricing->rate_type
                );

            if ($rateType === 'KG') {

                $chargeable =
                    $weight;

            } else {

                $chargeable =
                    max(
                        $cbm,
                        $minimumCbm
                    );
            }

            $data['shipping_cost'] =
                round(
                    $chargeable *
                    (float) $pricing->rate,
                    2
                );

        } else {

            /*
             * Never retain stale pricing when cargo type
             * is not confirmed as GC or SC.
             */
            if (!in_array($pricingType, ['GC', 'SC'], true)) {
                $data['pricing_id'] = null;
                $data['pricing_rate_type'] = null;
                $data['shipping_rate'] = 0;
            } else {
                /*
                 * Preserve existing behavior for
                 * explicitly classified cargo.
                 */
                $data['pricing_id'] =
                    $data['pricing_id'] ?? null;

                $data['pricing_rate_type'] =
                    $data['pricing_rate_type'] ?? 'CBM';

                $data['shipping_rate'] =
                    $data['shipping_rate'] ?? 0;
            }

            $data['shipping_cost'] = 0;
        }

        $fees =
            (float) ($data['delivery_fee'] ?? 0)
            + (float) ($data['handling_fee'] ?? 0)
            + (float) ($data['warehouse_fee'] ?? 0)
            + (float) ($data['other_fee'] ?? 0);

        $discount =
            (float) ($data['discount'] ?? 0);

        $data['grand_total'] =
            max(
                0,
                (float) ($data['shipping_cost'] ?? 0)
                + $fees
                - $discount
            );

        /*
         * Keep normalized values.
         */
        $data['shipping_mode'] =
            $shippingMode ?: ($data['shipping_mode'] ?? 'LAND');

        $data['pricing_type'] =
            in_array($pricingType, ['GC', 'SC'], true) ? $pricingType : null;

        return $data;
    }
}
