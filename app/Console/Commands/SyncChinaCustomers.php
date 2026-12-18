<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\ChinaCustomerSyncService;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class SyncChinaCustomers extends Command
{
    protected $signature = 'china:customers:sync';

    protected $description =
        'Preview eligible HFL customers for YangCheng sync';

    public function handle(
        ChinaCustomerSyncService $service
    ): int {
        $total = 0;
        $eligible = 0;
        $invalid = 0;

        $this->info('DRY RUN ONLY - No external data transfer');

        Customer::query()
            ->where('status', 'Active')
            ->chunkById(100, function ($customers) use (
                $service, &$total, &$eligible, &$invalid
            ) {
                foreach ($customers as $customer) {
                    $total++;

                    try {
                        $service->buildPayload($customer);
                        $eligible++;
                    } catch (InvalidArgumentException $e) {
                        $invalid++;
                    }
                }
            });

        $this->table(
            ['Item', 'Result'],
            [
                ['Active customers', $total],
                ['Eligible customers', $eligible],
                ['Invalid customers', $invalid],
                ['Sync enabled', $service->enabled() ? 'YES' : 'NO'],
                ['Data transferred', 0],
            ]
        );

        return $invalid === 0
            ? self::SUCCESS
            : self::FAILURE;
    }
}
