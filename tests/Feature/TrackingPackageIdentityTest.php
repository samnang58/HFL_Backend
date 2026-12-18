<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\TrackingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TrackingPackageIdentityTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): Package
    {
        if (
            !app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException('Isolated SQLite fixture required.');
        }

        DB::table('packages')->insert([
            'id' => 1234,
            'package_id' => 'SYNTHETIC-PACKAGE',
            'tracking_number' => 'SYNTHETIC-TRACKING',
            'pricing_type' => 'GC',
        ]);

        foreach ([
            '1234', '0001234', '1234x', '1234 ',
            '1235', null,
        ] as $identifier) {
            DB::table('tracking_events')->insert([
                'package_id' => $identifier,
                'tracking_number' => 'SYNTHETIC-TRACKING',
                'status' => 'Original',
                'event_at' => '2026-12-09 12:00:00',
            ]);
        }

        return Package::findOrFail(1234);
    }

    public function test_scope_matches_only_canonical_package_identifier(): void
    {
        $package = $this->fixture();

        $query = TrackingEvent::forPackage($package);

        $this->assertSame(
            ['1234', '1234'],
            $query->getQuery()->getBindings()
        );

        $this->assertSame(
            ['1234'],
            $query->pluck('package_id')->all()
        );
    }

    public function test_scope_updates_only_canonical_package_events(): void
    {
        $package = $this->fixture();

        $this->assertSame(
            1,
            TrackingEvent::forPackage($package)
                ->update(['status' => 'Updated'])
        );

        $this->assertDatabaseCount('tracking_events', 6);

        $this->assertSame(
            5,
            DB::table('tracking_events')
                ->where('status', 'Original')->count()
        );
    }

    public function test_scope_deletes_only_canonical_package_events(): void
    {
        $package = $this->fixture();

        $this->assertSame(
            1,
            TrackingEvent::forPackage($package)->delete()
        );

        $this->assertDatabaseCount('tracking_events', 5);

        $this->assertDatabaseHas('tracking_events', [
            'package_id' => '0001234',
        ]);

        $this->assertDatabaseHas('tracking_events', [
            'package_id' => '1234x',
        ]);
    }

    public function test_unsaved_package_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TrackingEvent::forPackage(new Package());
    }


    public function test_multiple_package_ids_use_exact_string_bindings(): void
    {
        $this->fixture();

        $query = TrackingEvent::forPackageIds(
            collect([1234, '1235', 1234])
        );

        $this->assertSame(
            ['1234', '1235', '1234', '1235'],
            $query->getQuery()->getBindings()
        );

        $this->assertSame(
            ['1234', '1235'],
            $query->orderBy('id')->pluck('package_id')->all()
        );
    }

    public function test_multiple_package_ids_protect_update_and_delete(): void
    {
        $this->fixture();

        $this->assertSame(
            2,
            TrackingEvent::forPackageIds([1234, 1235])
                ->update(['status' => 'Updated'])
        );

        $this->assertSame(
            4,
            DB::table('tracking_events')
                ->where('status', 'Original')->count()
        );

        $this->assertSame(
            2,
            TrackingEvent::forPackageIds([1234, 1235])
                ->toBase()->delete()
        );

        $this->assertDatabaseCount('tracking_events', 4);

        foreach (['0001234', '1234x', '1234 ', null] as $alias) {
            $this->assertDatabaseHas('tracking_events', [
                'package_id' => $alias,
                'status' => 'Original',
            ]);
        }
    }

    public function test_empty_package_id_list_cannot_modify_records(): void
    {
        $this->fixture();

        $this->assertSame(
            0,
            TrackingEvent::forPackageIds([])->count()
        );

        $this->assertSame(
            0,
            TrackingEvent::forPackageIds([])
                ->update(['status' => 'Unexpected'])
        );

        $this->assertSame(
            0,
            TrackingEvent::forPackageIds([])->toBase()->delete()
        );

        $this->assertDatabaseCount('tracking_events', 6);
    }

    public function test_malformed_package_id_list_is_rejected(): void
    {
        $this->fixture();

        $this->expectException(\InvalidArgumentException::class);

        TrackingEvent::forPackageIds([1234, '0001234'])
            ->toBase()->delete();
    }
}
