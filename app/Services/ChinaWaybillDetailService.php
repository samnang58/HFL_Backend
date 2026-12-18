<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Single customer-scoped detail query. Never imports or persists packages. */
final class ChinaWaybillDetailService
{
    private const URL = 'https://ycserver.zq-zn.com/api/hfl/v1/waybills/detail';
    private const MAX_BYTES = 65536;

    public function enabled(): bool
    {
        return app()->environment('local', 'testing')
            && config('china_waybill_detail.enabled') === true
            && is_string(config('china_waybill_detail.token'))
            && trim(config('china_waybill_detail.token')) !== '';
    }

    public function allowed(string $waybill): bool
    {
        $configured = config('china_waybill_detail.allowed_waybills');
        if (!is_string($configured) || strlen($configured) > 4096) {
            return false;
        }
        return in_array($waybill, array_map('trim', explode(',', $configured)), true);
    }

    public function query(string $waybill): array
    {
        if (!$this->enabled() || !$this->allowed($waybill)
            || !preg_match('/\A[A-Za-z0-9-]{1,64}\z/D', $waybill)) {
            throw new RuntimeException('Waybill detail query unavailable.');
        }

        try {
            $response = Http::asJson()->acceptJson()
                ->connectTimeout(5)->timeout(12)
                ->withOptions([
                    'allow_redirects' => false,
                    'verify' => true,
                    'proxy' => '',
                    'debug' => false,
                    'stream' => true,
                    'read_timeout' => 5,
                ])->post(self::URL, [
                    'Token' => trim(config('china_waybill_detail.token')),
                    'WaybillNumber' => $waybill,
                ]);
            $stream = $response->toPsrResponse()->getBody();
            try {
                if ($response->status() !== 200) {
                    throw new RuntimeException('Upstream HTTP failure.');
                }
                $body = '';
                while (!$stream->eof()) {
                    $chunk = $stream->read(min(8192, self::MAX_BYTES + 1 - strlen($body)));
                    if ($chunk === '' && !$stream->eof()) {
                        throw new RuntimeException('Incomplete response.');
                    }
                    $body .= $chunk;
                    if (strlen($body) > self::MAX_BYTES) {
                        throw new RuntimeException('Response too large.');
                    }
                }
                $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            } finally {
                $stream->close();
            }
            $data = $json['data'] ?? null;
            if (!is_array($json) || !is_array($data)
                || (array_key_exists('success', $json) && $json['success'] !== true)
                || (array_key_exists('code', $json) && !in_array($json['code'], [0, '0'], true))
                || ($data['waybillNumber'] ?? null) !== $waybill
                || !is_int($data['parcelCount'] ?? null)
                || !is_int($data['receivedCount'] ?? null)
                || $data['parcelCount'] < 0 || $data['receivedCount'] < 0
                || $data['receivedCount'] > $data['parcelCount']
                || $data['parcelCount'] > 9007199254740991) {
                throw new RuntimeException('Invalid response.');
            }
            return [
                'waybillNumber' => $waybill,
                'parcelCount' => $data['parcelCount'],
                'receivedCount' => $data['receivedCount'],
                'remainingCount' => $data['parcelCount'] - $data['receivedCount'],
            ];
        } catch (\Exception $exception) {
            // Never report upstream body, URL arguments, token or exception chain.
            throw new RuntimeException('China waybill detail query failed.');
        }
    }
}
