<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\ChinaCustomerSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;

final class ChinaCustomerSyncJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [30, 60, 120];

    public function __construct(
        public int $customerDbId
    ) {
        $this->onQueue('china-customers');
        $this->afterCommit();
    }

    public function handle(
        ChinaCustomerSyncService $service
    ): void {
        if (!$service->enabled()) {
            return;
        }

        $customer = Customer::find($this->customerDbId);

        if (!$customer) {
            return;
        }

        $service->buildPayload($customer);

        // Fail closed until the YangCheng API contract
        // and secure transport are implemented.
        throw new LogicException(
            'YangCheng customer API is not configured.'
        );
    }
}
