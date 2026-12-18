<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChinaWayBillRunTest extends TestCase
{
    use RefreshDatabase;

    private function createRun(array $attributes = []): ChinaWayBillRun
    {
        return ChinaWayBillRun::forceCreate(array_replace([
            'id' => (string) Str::uuid(),
            'source' => 'api',
            'requested_by' => 123,
            'filters' => [
                'inside_no' => 'SYNTHETIC-CONTAINER',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-08',
            ],
        ], $attributes));
    }

    public function test_run_schema_and_initial_state(): void
    {
        $this->assertTrue(
            Schema::hasColumns('china_waybill_runs', [
                'id',
                'status',
                'active_slot',
                'source',
                'requested_by',
                'filters',
                'result',
                'failure_code',
                'started_at',
                'finished_at',
                'created_at',
                'updated_at',
            ])
        );

        $run = $this->createRun()->fresh();

        $this->assertTrue(Str::isUuid($run->id));
        $this->assertSame(ChinaWayBillRun::QUEUED, $run->status);
        $this->assertSame(ChinaWayBillRun::ACTIVE_SLOT, $run->active_slot);
        $this->assertSame('api', $run->source);
        $this->assertSame(123, $run->requested_by);
        $this->assertNull($run->started_at);
        $this->assertNull($run->finished_at);
        $this->assertNull($run->result);
        $this->assertNull($run->failure_code);
        $this->assertFalse($run->isTerminal());
    }

    public function test_filters_and_result_are_persisted_as_arrays(): void
    {
        $run = $this->createRun();

        $run->forceFill([
            'status' => ChinaWayBillRun::COMPLETED,
            'active_slot' => null,
            'result' => [
                'received' => 21,
                'created' => 20,
                'updated' => 1,
                'failed' => 0,
            ],
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ])->save();

        $stored = $run->fresh();

        $this->assertSame(
            'SYNTHETIC-CONTAINER',
            $stored->filters['inside_no']
        );

        $this->assertSame(21, $stored->result['received']);
        $this->assertSame(20, $stored->result['created']);
        $this->assertNotNull($stored->started_at);
        $this->assertNotNull($stored->finished_at);
        $this->assertTrue($stored->isTerminal());
        $this->assertNull($stored->active_slot);
    }

    public function test_database_rejects_duplicate_active_slots(): void
    {
        $first = $this->createRun();

        try {
            DB::transaction(function () {
                $this->createRun();
            });

            $this->fail('A second active slot must be rejected.');
        } catch (QueryException $exception) {
            $this->assertContains(
                (string) $exception->getCode(),
                ['23000', '23505']
            );
        }

        $this->assertDatabaseCount('china_waybill_runs', 1);

        $this->assertDatabaseHas('china_waybill_runs', [
            'id' => $first->id,
            'status' => ChinaWayBillRun::QUEUED,
            'active_slot' => ChinaWayBillRun::ACTIVE_SLOT,
        ]);
    }

    public function test_terminal_runs_can_coexist_with_new_active_run(): void
    {
        foreach (ChinaWayBillRun::TERMINAL_STATUSES as $status) {
            $historical = $this->createRun([
                'status' => $status,
                'active_slot' => null,
                'finished_at' => now(),
            ]);

            $this->assertTrue($historical->isTerminal());
        }

        $active = $this->createRun();

        $this->assertFalse($active->isTerminal());

        $this->assertDatabaseCount('china_waybill_runs', 4);

        $this->assertSame(
            1,
            ChinaWayBillRun::query()
                ->where('active_slot', ChinaWayBillRun::ACTIVE_SLOT)
                ->count()
        );
    }

    public function test_internal_run_fields_are_hidden_and_guarded(): void
    {
        $run = $this->createRun()->fresh();

        $serialized = $run->toArray();

        foreach (['active_slot', 'filters', 'requested_by'] as $field) {
            $this->assertArrayNotHasKey($field, $serialized);
        }

        foreach (['status', 'active_slot', 'result', 'requested_by'] as $field) {
            $this->assertFalse($run->isFillable($field));
        }

        $this->assertSame(
            ChinaWayBillRun::QUEUED,
            $serialized['status']
        );
    }
}
