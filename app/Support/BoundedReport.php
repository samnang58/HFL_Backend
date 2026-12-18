<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

final class BoundedReport
{
    public static function rows(
        Builder $query,
        array $columns = ['*'],
        int $max = 5000
    ): Collection {
        if ($max < 1 || $max > 5000) {
            throw new \InvalidArgumentException('Invalid report limit.');
        }

        $rows = (clone $query)->limit($max + 1)->get($columns);

        if ($rows->count() > $max) {
            throw ValidationException::withMessages([
                'report' => [
                    'Report exceeds the safe row limit. Narrow the report filters.'
                ],
            ]);
        }

        return $rows;
    }
}
