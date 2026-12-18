<?php

namespace App\Models;

class TrackingEvent extends BaseModel
{

    /**
     * Scope tracking events to a persisted package's canonical database ID.
     * Keep indexed string equality and reject collation-equivalent aliases.
     */
    public function scopeForPackage(
        \Illuminate\Database\Eloquent\Builder $query,
        Package $package
    ): \Illuminate\Database\Eloquent\Builder {
        $key = $package->getKey();

        if (
            !$package->exists
            || (!is_int($key) && !is_string($key))
            || preg_match('/^[1-9][0-9]*$/D', (string) $key) !== 1
        ) {
            throw new \InvalidArgumentException(
                'Persisted package with canonical ID required.'
            );
        }

        $id = (string) $key;
        $driver = $query->getModel()->getConnection()->getDriverName();

        $cast = match ($driver) {
            'mysql' => 'BINARY',
            'sqlite' => 'BLOB',
            default => throw new \RuntimeException(
                'Unsupported tracking identifier comparison driver.'
            ),
        };

        return $query
            ->where('tracking_events.package_id', '=', $id)
            ->whereRaw(
                "CAST(tracking_events.package_id AS {$cast}) = CAST(? AS {$cast})",
                [$id]
            );
    }

    /**
     * Match a trusted list of canonical package database identifiers.
     * Empty lists match nothing; malformed identifiers fail closed.
     */
    public function scopeForPackageIds(
        \Illuminate\Database\Eloquent\Builder $query,
        iterable $packageIds
    ): \Illuminate\Database\Eloquent\Builder {
        $ids = [];

        foreach ($packageIds as $key) {
            if (
                (!is_int($key) && !is_string($key))
                || preg_match('/^[1-9][0-9]*$/D', (string) $key) !== 1
            ) {
                throw new \InvalidArgumentException(
                    'Canonical package IDs required.'
                );
            }

            $ids[] = (string) $key;
        }

        $ids = array_values(array_unique($ids, SORT_STRING));

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        $driver = $query->getModel()->getConnection()->getDriverName();

        $cast = match ($driver) {
            'mysql' => 'BINARY',
            'sqlite' => 'BLOB',
            default => throw new \RuntimeException(
                'Unsupported tracking identifier comparison driver.'
            ),
        };

        $placeholders = implode(', ', array_fill(
            0, count($ids), "CAST(? AS {$cast})"
        ));

        return $query
            ->whereIn('tracking_events.package_id', $ids)
            ->whereRaw(
                "CAST(tracking_events.package_id AS {$cast}) IN ({$placeholders})",
                $ids
            );
    }

    /**
     * Tracking event timestamps come from MySQL as strings. Cast them to
     * Carbon so TrackingController can safely compare/order event times.
     */
    protected $casts = [
        'event_at' => 'datetime',
    ];
}
