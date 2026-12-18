<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ErpnextContainerReferenceSync
{
    public static function plan(string $schema): array
    {
        return self::run($schema, false);
    }

    public static function apply(string $schema): array
    {
        return DB::transaction(
            static fn () => self::run($schema, true),
            1
        );
    }

    private static function run(string $schema, bool $apply): array
    {
        if (!preg_match(
            '/\A[A-Za-z_][A-Za-z0-9_]*\z/D',
            $schema
        )) {
            throw new RuntimeException('Invalid staging schema');
        }

        if (
            DB::connection()->getDatabaseName()
            !== 'hfl_logistics_clean'
        ) {
            throw new RuntimeException('Unexpected destination database');
        }

        $containers = [];

        foreach (
            DB::table('containers')
                ->select('id', 'container_number')
                ->get() as $row
        ) {
            $key = strtoupper(trim((string) $row->container_number));

            if ($key === '' || isset($containers[$key])) {
                throw new RuntimeException(
                    'Ambiguous existing container reference'
                );
            }

            $containers[$key] = (int) $row->id;
        }

        $packages = [];
        $duplicates = [];

        foreach (
            DB::table('packages')
                ->select('id', 'package_id')
                ->get() as $row
        ) {
            $name = trim((string) $row->package_id);

            if ($name === '') {
                continue;
            }

            if (isset($packages[$name])) {
                $duplicates[$name] = true;
            } else {
                $packages[$name] = (int) $row->id;
            }
        }

        $existingLinks = [];

        foreach (
            DB::table('container_packages')
                ->select('container_id', 'package_id')
                ->get() as $row
        ) {
            $existingLinks[(int) $row->package_id][
                (int) $row->container_id
            ] = true;
        }

        $wanted = [];
        $rawVariants = [];

        $stats = [
            'scanned' => 0,
            'strict_rows' => 0,
            'ignored_non_strict' => 0,
            'unmatched_packages' => 0,
            'ambiguous_references' => 0,
            'blocked_existing_links' => 0,
            'new_container_candidates' => 0,
            'new_link_candidates' => 0,
            'created_containers' => 0,
            'created_links' => 0,
        ];

        DB::table($schema . '.erpnext_live_shipping_docs')
            ->where('doctype', 'HFL Package')
            ->select('erpnext_name', 'payload_json')
            ->chunkById(
                250,
                function ($rows) use (
                    &$stats,
                    &$wanted,
                    &$rawVariants,
                    $packages,
                    $duplicates
                ) {
                    foreach ($rows as $row) {
                        $stats['scanned']++;

                        $payload = json_decode(
                            (string) $row->payload_json,
                            true
                        );

                        if (!is_array($payload)) {
                            throw new RuntimeException(
                                'Invalid staged package payload'
                            );
                        }

                        $raw = trim(
                            (string) ($payload['container_id'] ?? '')
                        );

                        if (!preg_match(
                            '/\A([A-Za-z0-9][A-Za-z0-9._\/-]{1,79})[柜櫃]\z/uD',
                            $raw,
                            $matches
                        )) {
                            $stats['ignored_non_strict']++;
                            continue;
                        }

                        $stats['strict_rows']++;

                        $name = trim(
                            (string) $row->erpnext_name
                        );

                        if (
                            !isset($packages[$name]) ||
                            isset($duplicates[$name])
                        ) {
                            $stats['unmatched_packages']++;
                            continue;
                        }

                        $core = strtoupper($matches[1]);
                        $packageId = $packages[$name];

                        $wanted[$core][$packageId] = true;
                        $rawVariants[$core][$raw] = true;
                    }
                },
                'erpnext_name'
            );

        foreach ($wanted as $core => $packageSet) {
            if (count($rawVariants[$core]) !== 1) {
                $stats['ambiguous_references']++;
                continue;
            }

            $containerId = $containers[$core] ?? null;
            $eligible = [];

            foreach (array_keys($packageSet) as $packageId) {
                $links = $existingLinks[$packageId] ?? [];

                if ($containerId !== null &&
                    isset($links[$containerId])) {
                    continue;
                }

                if ($links !== []) {
                    $stats['blocked_existing_links']++;
                    continue;
                }

                $eligible[] = $packageId;
            }

            if ($eligible === []) {
                continue;
            }

            if ($containerId === null) {
                $stats['new_container_candidates']++;
            }

            $stats['new_link_candidates'] += count($eligible);

            if (!$apply) {
                continue;
            }

            if ($containerId === null) {
                $containerId = (int) DB::table('containers')
                    ->insertGetId([
                        'container_number' => $core,
                        'status' => 'Pending',
                        'shipping_mode' => null,
                        'shipment_id' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                $containers[$core] = $containerId;
                $stats['created_containers']++;
            }

            foreach ($eligible as $packageId) {
                DB::table('container_packages')->insert([
                    'container_id' => $containerId,
                    'package_id' => $packageId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $stats['created_links']++;
                $existingLinks[$packageId][$containerId] = true;
            }
        }

        return $stats;
    }
}
