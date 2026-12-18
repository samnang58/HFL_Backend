<?php

namespace App\Services;

use App\Models\ChinaWayBillRun;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ChinaWayBillRunService
{
    /**
     * Create one active run.
     *
     * A null result means another active run already exists.
     * Other database failures must propagate.
     */
    public function createQueued(
        array $filters,
        string $source,
        ?int $requestedBy = null
    ): ?ChinaWayBillRun {
        if (
            !in_array($source, ['api', 'cli'], true) ||
            ($source === 'api' && ($requestedBy === null || $requestedBy < 1)) ||
            ($source === 'cli' && $requestedBy !== null)
        ) {
            throw new InvalidArgumentException(
                'Invalid synchronization run origin.'
            );
        }

        $validated = Validator::make(
            ['filters' => $filters],
            [
                'filters' => [
                    'present',
                    'array:inside_no,date_from,date_to',
                ],
                'filters.inside_no' => [
                    'nullable', 'string', 'max:255',
                ],
                'filters.date_from' => [
                    'nullable', 'date_format:Y-m-d',
                ],
                'filters.date_to' => [
                    'nullable', 'date_format:Y-m-d',
                ],
            ]
        )->validate();

        $filters = $validated['filters'] ?? [];

        if (
            isset($filters['date_from'], $filters['date_to']) &&
            $filters['date_to'] < $filters['date_from']
        ) {
            throw ValidationException::withMessages([
                'date_to' => [
                    'The end date must not precede the start date.',
                ],
            ]);
        }

        try {
            return DB::transaction(
                static fn () => ChinaWayBillRun::forceCreate([
                    'id' => (string) Str::uuid(),
                    'status' => ChinaWayBillRun::QUEUED,
                    'active_slot' => ChinaWayBillRun::ACTIVE_SLOT,
                    'source' => $source,
                    'requested_by' => $requestedBy,
                    'filters' => $filters,
                ])
            );
        } catch (UniqueConstraintViolationException $exception) {
            if (
                ChinaWayBillRun::query()
                    ->where('active_slot', ChinaWayBillRun::ACTIVE_SLOT)
                    ->exists()
            ) {
                return null;
            }

            throw $exception;
        }
    }

    public function claim(string $id): bool
    {
        $now = now();

        return $this->transition(
            $id,
            ChinaWayBillRun::QUEUED,
            [
                'status' => ChinaWayBillRun::RUNNING,
                'started_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    public function finish(string $id, array $result): bool
    {
        $result = $this->validateResult($result);

        $status = ChinaWayBillRun::COMPLETED;
        $failureCode = null;

        if ($result['failed'] > 0) {
            if ($result['failed'] === $result['received']) {
                $status = ChinaWayBillRun::FAILED;
                $failureCode = 'all_rows_failed';
            } else {
                $status = ChinaWayBillRun::PARTIAL;
            }
        }

        $now = now();

        return $this->transition(
            $id,
            ChinaWayBillRun::RUNNING,
            [
                'status' => $status,
                'active_slot' => null,
                'result' => json_encode(
                    $result,
                    JSON_THROW_ON_ERROR
                ),
                'failure_code' => $failureCode,
                'finished_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    public function failQueued(string $id): bool
    {
        return $this->fail(
            $id,
            ChinaWayBillRun::QUEUED,
            'dispatch_failed'
        );
    }

    /**
     * Execution must have stopped before calling this.
     * Never use as automatic stale-lock expiry.
     */
    public function failRunning(
        string $id,
        string $code
    ): bool {
        if (!in_array($code, [
            'integration_disabled',
            'requester_unauthorized',
            'import_failed',
            'invalid_result',
            'worker_failed',
            'timeout',
        ], true)) {
            throw new InvalidArgumentException(
                'Invalid synchronization failure code.'
            );
        }

        return $this->fail(
            $id,
            ChinaWayBillRun::RUNNING,
            $code
        );
    }

    private function fail(
        string $id,
        string $expectedStatus,
        string $code
    ): bool {
        $now = now();

        return $this->transition(
            $id,
            $expectedStatus,
            [
                'status' => ChinaWayBillRun::FAILED,
                'active_slot' => null,
                'failure_code' => $code,
                'finished_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    private function transition(
        string $id,
        string $expectedStatus,
        array $changes
    ): bool {
        return DB::table('china_waybill_runs')
            ->where('id', $id)
            ->where('status', $expectedStatus)
            ->where(
                'active_slot',
                ChinaWayBillRun::ACTIVE_SLOT
            )
            ->update($changes) === 1;
    }

    private function validateResult(array $result): array
    {
        $required = [
            'received',
            'created',
            'updated',
            'failed',
        ];

        $optional = [
            'duplicates',
            'containers_created',
            'packages_attached',
            'pages',
            'reported_count',
        ];

        $allowed = array_merge($required, $optional);

        foreach ($required as $key) {
            if (!array_key_exists($key, $result)) {
                throw new InvalidArgumentException(
                    'Synchronization result is incomplete.'
                );
            }
        }

        foreach ($result as $key => $value) {
            if (
                !in_array($key, $allowed, true) ||
                !is_int($value) ||
                $value < 0
            ) {
                throw new InvalidArgumentException(
                    'Synchronization result contains invalid fields.'
                );
            }
        }

        if (
            $result['created'] +
            $result['updated'] +
            $result['failed'] !== $result['received']
        ) {
            throw new InvalidArgumentException(
                'Synchronization result counters do not balance.'
            );
        }

        if (
            isset($result['duplicates']) &&
            $result['duplicates'] > $result['updated']
        ) {
            throw new InvalidArgumentException(
                'Synchronization duplicate count is invalid.'
            );
        }

        return $result;
    }
}
