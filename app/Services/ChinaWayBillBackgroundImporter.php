<?php

namespace App\Services;

use RuntimeException;

final class ChinaWayBillBackgroundImporter
    implements ChinaWayBillProgressImporter
{
    private const SUMMARY_FIELDS = [
        'received',
        'created',
        'updated',
        'failed',
        'duplicates',
        'containers_created',
        'packages_attached',
        'pages',
        'reported_count',
    ];

    public function __construct(
        private readonly ChinaWayBillPackageImportService $packages
    ) {}

    public function import(array $filters): array
    {
        $this->ensureEnabled();

        return $this->safeSummary(
            $this->packages->synchronize($filters)
        );
    }

    public function importForRun(
        array $filters,
        string $runId
    ): array {
        $this->ensureEnabled();

        $progress = app(ChinaWayBillRunProgress::class);

        $progress->begin($runId);

        $summary = $this->packages->synchronize(
            $filters,
            static function (
                int $rows,
                int $pages
            ) use ($progress, $runId): void {
                $progress->fetched($runId, $rows, $pages);
            },
            function (array $result) use ($runId): void {
                // Fail closed if this callback cannot finalize
                // the running record in the import transaction.
                $finished = app(ChinaWayBillRunService::class)
                    ->finish($runId, $this->safeSummary($result));

                if (!$finished) {
                    throw new RuntimeException(
                        'China synchronization finalization rejected.'
                    );
                }
            }
        );

        return $this->safeSummary($summary);
    }

    private function ensureEnabled(): void
    {
        if (!ChinaWayBillSubmissionService::integrationEnabled()) {
            throw new RuntimeException(
                'Background China synchronization is disabled.'
            );
        }
    }

    private function safeSummary(array $summary): array
    {
        return array_intersect_key(
            $summary,
            array_flip(self::SUMMARY_FIELDS)
        );
    }
}
