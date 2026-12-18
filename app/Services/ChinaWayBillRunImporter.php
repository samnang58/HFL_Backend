<?php

namespace App\Services;

interface ChinaWayBillRunImporter
{
    /**
     * Execute one approved synchronization.
     *
     * Return only lifecycle-compatible numeric counters.
     * Do not return raw provider responses or credentials.
     */
    public function import(array $filters): array;
}
