<?php

namespace App\Console\Commands;

use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class SyncChinaPackages extends Command
{
    protected $signature =
        'china:sync {--container= : Optional InsideNO/container filter}';

    protected $description =
        'Queue China waybill synchronization into HFL packages and containers';

    public function handle(
        ChinaWayBillSubmissionService $submission
    ): int {
        if (
            config('china_waybill.background_submission_enabled') !== true ||
            !ChinaWayBillSubmissionService::integrationEnabled()
        ) {
            $this->error(
                'China synchronization is currently disabled.'
            );

            return self::FAILURE;
        }

        $filters = [];
        $container = $this->option('container');

        if ($container !== null) {
            $container = trim((string) $container);

            if (mb_strlen($container) > 255) {
                $this->error('Invalid container filter.');

                return self::INVALID;
            }

            if ($container !== '') {
                $filters['inside_no'] = $container;
            }
        }

        try {
            $run = $submission->submit(
                $filters,
                'cli'
            );
        } catch (
            ValidationException |
            InvalidArgumentException $e
        ) {
            $this->error('Invalid synchronization filters.');

            return self::INVALID;
        } catch (Throwable $e) {
            $this->error(
                'China synchronization could not be queued.'
            );

            return self::FAILURE;
        }

        if ($run === null) {
            // A scheduled invocation must not create another
            // job while the shared active slot is occupied.
            $this->info(
                'China synchronization skipped: another run is active.'
            );

            return self::SUCCESS;
        }

        $this->info('China synchronization queued.');
        $this->line('Run ID: ' . $run->id);

        return self::SUCCESS;
    }
}
