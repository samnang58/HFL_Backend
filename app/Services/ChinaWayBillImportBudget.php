<?php

namespace App\Services;

use Closure;
use RuntimeException;

final class ChinaWayBillImportBudget
{
    public const MAX_PAGE_SIZE = 100;

    public const MAX_PAGES = 20;

    public const MAX_ROWS = 2000;

    public const FETCH_SECONDS = 480;

    public const TOTAL_SECONDS = 720;

    private readonly Closure $clock;

    private readonly int $startedAt;

    public function __construct(?Closure $clock = null)
    {
        // Monotonic time is not affected by wall-clock changes.
        $this->clock = $clock ?? static fn (): int => hrtime(true);

        $this->startedAt = ($this->clock)();
    }

    private function elapsedSeconds(): float
    {
        return (($this->clock)() - $this->startedAt)
            / 1_000_000_000;
    }

    public function checkFetch(): void
    {
        if ($this->elapsedSeconds() >= self::FETCH_SECONDS) {
            throw new RuntimeException(
                'China import fetch deadline exceeded.'
            );
        }
    }

    public function checkImport(): void
    {
        if ($this->elapsedSeconds() >= self::TOTAL_SECONDS) {
            throw new RuntimeException(
                'China import execution deadline exceeded.'
            );
        }
    }

    public function checkRows(int $count): void
    {
        if ($count < 0 || $count > self::MAX_ROWS) {
            throw new RuntimeException(
                'China import row limit exceeded.'
            );
        }
    }
}
