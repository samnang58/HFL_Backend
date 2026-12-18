<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ChinaWayBillService
{
    /**
     * Mock API is disabled.
     * Real API requests require CHINA_API_MODE=real
     * and valid China API credentials.
     */
    public function isMock(): bool
    {
        return false;
    }

    public function query(int $page = 1, int $limit = 100, ?string $insideNo = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        if (strtolower(trim((string) config('china_waybill.mode'))) !== 'real') {
            throw new RuntimeException('China API is disabled until real mode is enabled.');
        }

        $base = trim((string) config('china_waybill.base_url'));
        $endpoint = config('china_waybill.endpoint');
        $token = config('china_waybill.token');

        if ($base === '' || !is_string($token) || trim($token) === '') {
            throw new RuntimeException('China API credentials are not configured.');
        }

        $token = trim($token);

        // Never send authentication credentials over plaintext HTTP.
        $parts = parse_url($base);

        if (
            filter_var($base, FILTER_VALIDATE_URL) === false ||
            !is_array($parts) ||
            strtolower($parts['scheme'] ?? '') !== 'https' ||
            empty($parts['host']) ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['query']) ||
            isset($parts['fragment']) ||
            str_contains($base, '\\') ||
            preg_match('/[\x00-\x20\x7f]/', $base)
        ) {
            throw new RuntimeException('China API base URL is invalid; HTTPS is required.');
        }

        // The endpoint must be a relative path on the configured host.
        if (
            !is_string($endpoint) ||
            !preg_match('#\A/[A-Za-z0-9_/-][A-Za-z0-9_./-]*\z#D', $endpoint) ||
            str_contains($endpoint, '//') ||
            preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $endpoint)
        ) {
            throw new RuntimeException('China API endpoint is invalid.');
        }

        $url = rtrim($base, '/') . $endpoint;

        $timeout = max(
            1,
            min(60, (int) config('china_waybill.timeout'))
        );

        if ($page < 1 || $limit < 1 || $limit > 200) {
            throw new RuntimeException('China API pagination arguments are invalid.');
        }

        $payload = [
            'page' => $page,
            'limit' => $limit,
            'Token' => $token,
            'IsComplete' => '', 'Status' => '', 'PortId' => '', 'SalerId' => '',
            'InsideNO' => $insideNo ?? '',
            'ChannelSupplierId' => '', 'PaymentStatus' => '', 'DestinationPortId' => '',
            'Keywords' => '模糊搜索',
            'ShippingMethodId' => '', 'IsGroup' => '', 'ShipmentId' => '', 'ShipmentPortId' => '',
            'ShippingChannelId' => '', 'Company' => '', 'OrderType' => '',
            'FormNO' => config('china_waybill.form_no'),
            'STOCKID' => config('china_waybill.stock_id'),
            'ShelfNo' => '', 'Marks' => '',
        ];

        if ($dateFrom || $dateTo) {
            $from = $dateFrom ?: $dateTo;
            $to = $dateTo ?: $dateFrom;
            $payload['BegEndDate'] = $this->formatDateRange($from, $to);
        } elseif (($range = trim((string) config('china_waybill.date_range'))) !== '') {
            $payload['BegEndDate'] = $range;
        }

        // Retry is disabled by default until the provider
        // confirms that the POST query is safe to repeat.
        $attempts = max(
            1,
            min(2, (int) config('china_waybill.max_attempts', 1))
        );

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::asForm()
                    ->acceptJson()
                    ->connectTimeout(min(10, $timeout))
                    ->timeout($timeout)
                    ->withOptions(['allow_redirects' => false])
                    ->post($url, $payload);
            } catch (ConnectionException $exception) {
                if ($attempt < $attempts) {
                    usleep(200000);
                    continue;
                }

                throw new RuntimeException('China API connection failed or timed out.');
            }

            if (
                $attempt < $attempts &&
                in_array($response->status(), [502, 503, 504], true)
            ) {
                usleep(200000);
                continue;
            }

            break;
        }

        if (!$response->successful()) {
            throw new RuntimeException('China API HTTP request failed. HTTP status: '.$response->status());
        }

        $json = $response->json();
        if (!is_array($json)) {
            throw new RuntimeException('China API returned invalid JSON.');
        }
        if (isset($json['code']) && !in_array($json['code'], [0, '0'], true)) {
            throw new RuntimeException('China API rejected the request.');
        }

        return $json;
    }

    public function queryAll(
        ?string $insideNo = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?ChinaWayBillImportBudget $budget = null
    ): array
    {
        $limit = min(200, max(20, (int) config('china_waybill.page_size')));
        if ($budget !== null) {
            $limit = min($limit, ChinaWayBillImportBudget::MAX_PAGE_SIZE);
        }
        $maxPages = min(500, max(1, (int) config('china_waybill.max_pages')));
        if ($budget !== null) {
            $maxPages = min($maxPages, ChinaWayBillImportBudget::MAX_PAGES);
        }
        $all = [];
        $reported = null;

        for ($page = 1; $page <= $maxPages; $page++) {
            $budget?->checkFetch();
            $json = $this->query($page, $limit, $insideNo, $dateFrom, $dateTo);
            $budget?->checkFetch();

            $rows = array_key_exists('data', $json)
                ? $json['data']
                : ($json['packages'] ?? null);

            if (
                !is_array($rows) ||
                !array_is_list($rows) ||
                count($rows) > $limit
            ) {
                throw new RuntimeException('China API returned invalid records.');
            }

            foreach ($rows as $row) {
                if (!is_array($row) || $row === []) {
                    throw new RuntimeException('China API returned invalid records.');
                }

                $all[] = $row;
            }

            if (array_key_exists('count', $json)) {
                $rawCount = $json['count'];

                if (
                    !is_int($rawCount) &&
                    !(is_string($rawCount) && preg_match('/\A\d+\z/', $rawCount))
                ) {
                    throw new RuntimeException('China API returned an invalid record count.');
                }

                $count = filter_var(
                    $rawCount,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0]]
                );

                if ($count === false) {
                    throw new RuntimeException('China API returned an invalid record count.');
                }

                if ($reported !== null && $reported !== $count) {
                    throw new RuntimeException('China API record count changed during pagination.');
                }

                $reported = $count;
            }

            $received = count($all);

            if ($reported !== null && $received > $reported) {
                throw new RuntimeException('China API record count does not match received data.');
            }

            $complete = $reported !== null && $received === $reported;

            if ($complete || count($rows) < $limit) {
                if ($reported !== null && $received !== $reported) {
                    throw new RuntimeException('China API returned incomplete records.');
                }

                return [
                    'rows' => $all,
                    'count' => $reported ?? $received,
                    'pages' => $page,
                ];
            }
        }

        // Never allow a truncated result to reach package import
        // as if the complete data set had been fetched.
        throw new RuntimeException('China API pagination limit reached before completion.');
    }

    /**
     * Collect product/goods image URLs from one China API row.
     *
     * The exact image field name depends on the China system, so every key that
     * looks like an image field (img / image / pic / photo / picture) is scanned.
     * Values can be a URL, a list separated by , ; | or new lines, or an array.
     * Relative paths are completed with CHINA_API_IMAGE_BASE (or CHINA_API_URL).
     */
    public function extractImages(array $row): array
    {
        $base = $this->isMock()
            ? rtrim((string) config('app.url', 'http://127.0.0.1:8000'), '/') . '/api/v1'
            : rtrim((string) (config('china_waybill.image_base') ?: config('china_waybill.base_url')), '/');
        $urls = [];

        $collect = function ($value) use (&$collect, &$urls) {
            if (is_array($value)) {
                foreach ($value as $v) {
                    $collect($v);
                }
                return;
            }
            if (!is_string($value)) {
                return;
            }
            foreach (preg_split('/[\s,;|]+/', trim($value)) as $part) {
                $part = trim($part, " \t\n\r\0\x0B\"'");
                if ($part !== '') {
                    $urls[] = $part;
                }
            }
        };

        foreach ($row as $key => $value) {
            $k = strtolower((string) $key);
            if (!preg_match('/(img|image|pic|photo)/', $k)) {
                continue;
            }
            if (preg_match('/^(is|has)|(count|number|qty|flag|status|size|width|height)/', $k)) {
                continue;
            }
            $collect($value);
        }

        $clean = [];
        foreach ($urls as $url) {
            if (preg_match('#^https?://#i', $url)) {
                // keep as is
            } elseif (str_starts_with($url, '//')) {
                $url = 'https:' . $url;
            } elseif ($base !== '' && preg_match('#^/?[\w\-./%]+\.(jpe?g|png|gif|webp|bmp|svg)(\?.*)?$#i', $url)) {
                $url = $base . '/' . ltrim($url, '/');
            } else {
                continue;
            }
            $clean[$url] = true;
        }

        return array_slice(array_keys($clean), 0, 12);
    }

    private function formatDateRange(string $from, string $to): string
    {
        return date('Y-n-j', strtotime($from)).' - '.date('Y-n-j', strtotime($to));
    }
}
