<?php

namespace App\Jobs;

use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunImporter;
use App\Services\ChinaWayBillRunService;
use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ChinaWayBillSyncJob implements ShouldQueue
{
    public int $tries = 1;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $runId
    ) {}

    public function handle(
        ChinaWayBillRunService $runs
    ): void {
        // Only the successful claimant may import or
        // finalize this run.
        if (!$runs->claim($this->runId)) {
            return;
        }

        if (
            !ChinaWayBillSubmissionService::integrationEnabled() ||
            !app()->bound(ChinaWayBillRunImporter::class)
        ) {
            $this->recordFailure(
                $runs,
                'integration_disabled'
            );

            return;
        }

        try {
            $run = ChinaWayBillRun::query()
                ->findOrFail($this->runId);

            // Do not trust permissions captured at submission.
            // API-originated runs must recheck the current staff account.
            if (
                $run->source === 'api' &&
                !ChinaWayBillSubmissionService::requesterAuthorized(
                    $run->requested_by
                )
            ) {
                throw new AuthorizationException(
                    'China synchronization is not authorized.'
                );
            }

            // Only trusted server-side CLI runs may have no requester.
            if (
                !in_array($run->source, ['api', 'cli'], true) ||
                ($run->source === 'cli' && $run->requested_by !== null)
            ) {
                throw new AuthorizationException(
                    'China synchronization origin is invalid.'
                );
            }

            $importer = app(ChinaWayBillRunImporter::class);

            if ($importer instanceof \App\Services\ChinaWayBillProgressImporter) {
                // This importer commits logistics data and
                // terminal run state in one transaction.
                $importer->importForRun($run->filters, $run->id);

                return;
            }

            // Preserve existing non-progress importer behavior.
            $summary = $importer->import($run->filters);
        } catch (AuthorizationException $exception) {
            $this->recordFailure(
                $runs,
                'requester_unauthorized'
            );

            return;
        } catch (Throwable $exception) {
            $this->recordFailure(
                $runs,
                'import_failed'
            );

            throw new RuntimeException(
                'China synchronization execution failed.'
            );
        }

        try {
            $finished = $runs->finish(
                $this->runId,
                $summary
            );
        } catch (InvalidArgumentException $exception) {
            $this->recordFailure(
                $runs,
                'invalid_result'
            );

            throw new RuntimeException(
                'China synchronization result is invalid.'
            );
        } catch (Throwable $exception) {
            // Completion could be uncertain. Do not release
            // the active slot automatically.
            throw new RuntimeException(
                'China synchronization finalization failed.'
            );
        }

        if (!$finished) {
            throw new RuntimeException(
                'China synchronization state changed unexpectedly.'
            );
        }
    }

    private function recordFailure(
        ChinaWayBillRunService $runs,
        string $code
    ): void {
        try {
            $recorded = $runs->failRunning(
                $this->runId,
                $code
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'China synchronization failure requires reconciliation.'
            );
        }

        if (!$recorded) {
            throw new RuntimeException(
                'China synchronization failure state changed unexpectedly.'
            );
        }
    }

    // Deliberately no automatic failed() callback that
    // releases an active run. A duplicate delivery or
    // interrupted worker must not release another execution's slot.
}
