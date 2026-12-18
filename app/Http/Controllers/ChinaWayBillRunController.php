<?php

namespace App\Http\Controllers;

use App\Models\ChinaWayBillRun;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ChinaWayBillRunController extends ApiController
{
    private const RESULT_FIELDS = [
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

    private const FAILURE_CODES = [
        'dispatch_failed',
        'integration_disabled',
        'requester_unauthorized',
        'import_failed',
        'invalid_result',
        'worker_failed',
        'timeout',
        'all_rows_failed',
    ];

    public function show(
        Request $request,
        string $id
    ): JsonResponse {
        $user = $request->user();

        if (
            !$user instanceof User ||
            !$user->is_active ||
            !$user->hasPermission('packages.manage')
        ) {
            return $this->fail(
                'China synchronization is not authorized.',
                [],
                403
            )->header('Cache-Control', 'no-store, private');
        }

        $query = ChinaWayBillRun::query()->whereKey($id);

        $superAdmin = strtolower(
            trim((string) $user->role)
        ) === 'super admin';

        // Ordinary staff may only see their own API runs.
        // Do not reveal whether another staff member's run exists.
        if (!$superAdmin) {
            $query->where('source', 'api')
                ->where('requested_by', $user->getKey());
        }

        $run = $query->first();

        if ($run === null) {
            return $this->fail(
                'Synchronization run not found.',
                [],
                404
            )->header('Cache-Control', 'no-store, private');
        }

        return $this->ok(
            self::publicSummary($run),
            'China synchronization run status'
        )->header('Cache-Control', 'no-store, private');
    }

    public static function publicSummary(
        ChinaWayBillRun $run
    ): array {
        $summary = null;

        if (is_array($run->result)) {
            $summary = [];

            foreach (self::RESULT_FIELDS as $field) {
                $value = $run->result[$field] ?? null;

                if (is_int($value) && $value >= 0) {
                    $summary[$field] = $value;
                }
            }
        }

        return [
            'id' => $run->id,
            'status' => $run->status,
            'result' => $summary,
            'progress' => \App\Services\ChinaWayBillRunProgress::publicProgress($run),
            'failure_code' => in_array(
                $run->failure_code,
                self::FAILURE_CODES,
                true
            ) ? $run->failure_code : null,
            'created_at' => $run->created_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ];
    }
}
