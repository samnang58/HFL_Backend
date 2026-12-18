<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

final class PackageDashboardMetrics
{
    public static function calculate(Builder $query): object
    {
        $groups = [
            'in_transit' => ['IN_TRANSIT'],
            'waiting_receive' => ['ARRIVED_CAMBODIA'],
            'arrived_cambodia' => ['RECEIVED_CAMBODIA'],
            'ready_billing' => ['Ready for Billing'],
            'ready_delivery' => ['Ready for Delivery'],
            'delivered' => ['Delivered'],
            'china_warehouse' => ['RECEIVED_CHINA','LOADING'],
        ];

        $q = (clone $query)->toBase()->reorder()->select([]);

        $q->selectRaw(
            'COUNT(*) AS packages, '.
            'COALESCE(SUM(total_cbm), 0) AS total_cbm, '.
            'COALESCE(SUM(total_weight), 0) AS total_weight'
        );

        foreach ($groups as $alias => $statuses) {
            $marks = implode(',',array_fill(0,count($statuses),'?'));

            $q->selectRaw(
                "COUNT(CASE WHEN status IN ($marks) ".
                "THEN 1 END) AS $alias",
                $statuses
            );
        }

        return $q->first();
    }
}
