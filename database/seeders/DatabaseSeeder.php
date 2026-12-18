<?php

namespace Database\Seeders;

use App\Models\ShippingMode;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Never initialize development accounts or test data in production.
        if ((
            !app()->environment(['local', 'testing'])
        ) || !app()->environment('testing')
            || \Illuminate\Support\Facades\DB::connection()->getDriverName() !== 'sqlite'
            || \Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException(
                'Development seeders are allowed only in local or testing environments.'
            );
        }

        foreach ([
            ['code' => 'SEA', 'name' => 'Sea Freight', 'unit' => 'CBM'],
            ['code' => 'LAND', 'name' => 'Land Freight', 'unit' => 'CBM'],
            ['code' => 'AIR', 'name' => 'Air Freight', 'unit' => 'KG'],
        ] as $mode) {
            ShippingMode::firstOrCreate(['code' => $mode['code']], array_merge($mode, [
                'status' => 'Active',
            ]));
        }

    }
}
