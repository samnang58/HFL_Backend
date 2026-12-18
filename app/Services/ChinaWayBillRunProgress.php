<?php

namespace App\Services;

use App\Models\ChinaWayBillRun;
use RuntimeException;

final class ChinaWayBillRunProgress
{
    public function begin(string $runId): void
    {
        $updated = ChinaWayBillRun::query()
            ->whereKey($runId)
            ->where('status', ChinaWayBillRun::RUNNING)
            ->where('active_slot', ChinaWayBillRun::ACTIVE_SLOT)
            ->whereNull('progress_stage')
            ->update([
                'progress_stage' => 'fetching',
            ]);

        if ($updated !== 1) {
            throw new RuntimeException(
                'China synchronization progress transition rejected.'
            );
        }
    }

    public function fetched(
        string $runId,
        int $rows,
        int $pages
    ): void {
        if (
            $rows < 0 ||
            $rows > ChinaWayBillImportBudget::MAX_ROWS ||
            $pages < 1 ||
            $pages > ChinaWayBillImportBudget::MAX_PAGES ||
            $rows > $pages * ChinaWayBillImportBudget::MAX_PAGE_SIZE
        ) {
            throw new RuntimeException(
                'China synchronization progress is invalid.'
            );
        }

        $updated = ChinaWayBillRun::query()
            ->whereKey($runId)
            ->where('status', ChinaWayBillRun::RUNNING)
            ->where('active_slot', ChinaWayBillRun::ACTIVE_SLOT)
            ->where('progress_stage', 'fetching')
            ->update([
                'progress_stage' => 'importing',
                'fetched_rows' => $rows,
                'fetched_pages' => $pages,
            ]);

        if ($updated !== 1) {
            throw new RuntimeException(
                'China synchronization progress transition rejected.'
            );
        }
    }

    public static function publicProgress(
        ChinaWayBillRun $run
    ): array {
        $stage = $run->status;

        if ($run->status === ChinaWayBillRun::RUNNING) {
            $stage = in_array(
                $run->progress_stage,
                ['fetching', 'importing'],
                true
            ) ? $run->progress_stage : 'starting';
        }

        return [
            'stage' => $stage,
            'fetched_rows' => $run->fetched_rows === null
                ? null
                : (int) $run->fetched_rows,
            'fetched_pages' => $run->fetched_pages === null
                ? null
                : (int) $run->fetched_pages,
        ];
    }
}
