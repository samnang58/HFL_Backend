<?php

namespace App\Services;

interface ChinaWayBillProgressImporter
    extends ChinaWayBillRunImporter
{
    /**
     * Execute a claimed run and persist its terminal state
     * in the same transaction as its successful data writes.
     *
     * Throw on failure; do not return before finalization.
     */
    public function importForRun(
        array $filters,
        string $runId
    ): array;
}
