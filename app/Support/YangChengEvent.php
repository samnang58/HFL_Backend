<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use stdClass;

/** Validation of the provider's draft event envelope. Never resolves or creates business records. */
final class YangChengEvent
{
    public const MAX_BYTES = 262144;
    private const MAX_PARCELS = 500;
    private const WAYBILL_EVENTS = ['WaybillParcelsLinked', 'WaybillContainerLinked', 'LogisticsStatusChanged'];

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new InvalidArgumentException('Invalid draft YangCheng event.');
        }
    }

    private static function object(mixed $value, array $required, array $optional = []): array
    {
        self::check($value instanceof stdClass);
        $fields = get_object_vars($value);
        self::check(!array_diff($required, array_keys($fields))
            && !array_diff(array_keys($fields), array_merge($required, $optional)));
        return $fields;
    }

    private static function text(mixed $value, int $max = 128): void
    {
        self::check(is_string($value) && trim($value) !== '' && mb_strlen($value, 'UTF-8') <= $max
            && !preg_match('/[\p{Cc}\p{Cf}]/u', $value));
    }

    private static function number(mixed $value): void
    {
        self::check((is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0);
    }

    public static function utc(mixed $value): string
    {
        self::check(is_string($value) && preg_match(
            '/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,6})?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/D',
            $value, $m
        ) === 1);
        self::check(checkdate((int)$m[2], (int)$m[3], (int)$m[1])
            && (int)$m[4] < 24 && (int)$m[5] < 60 && (int)$m[6] < 60);
        $date = new DateTimeImmutable($value);
        $out = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        self::check(preg_match('/\A[1-9][0-9]{3}-/', $out) === 1);
        return $out;
    }

    /** json_decode accepts repeated object members; reject them, including escaped aliases. */
    private static function uniqueMembers(string $raw): void
    {
        // The document has already passed json_decode syntax and depth checks.
        // Tokenize only strings and structural punctuation; numbers/literals need no inspection.
        $pattern = <<<'REGEX'
~"(?:[^"\\]++|\\.)*"|[{}\[\]:,]~s
REGEX;
        self::check(preg_match_all($pattern, $raw, $matches) !== false);
        $stack = [];
        $tokens = $matches[0];
        foreach ($tokens as $i=>$token) {
            if ($token === '{') {
                $stack[] = [];
            } elseif ($token === '[') {
                $stack[] = null;
            } elseif ($token === '}' || $token === ']') {
                array_pop($stack);
            } elseif (str_starts_with($token, '"') && ($tokens[$i+1] ?? null) === ':') {
                $last = count($stack)-1;
                self::check($last >= 0 && is_array($stack[$last]));
                $key = 'key:'.json_decode($token, true, 2, JSON_THROW_ON_ERROR);
                self::check(!isset($stack[$last][$key]));
                $stack[$last][$key] = true;
            }
        }
        self::check($stack === []);
    }

    public static function strictJson(string $raw,int $limit): mixed
    {
        self::check(strlen($raw) <= $limit);
        $decoded = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        self::uniqueMembers($raw);
        return $decoded;
    }

    public static function parse(string $raw): array
    {
        $decoded = self::strictJson($raw,self::MAX_BYTES);
        $event = self::object($decoded, ['schemaVersion','eventId','eventType','occurredAt','payload'], ['waybillNumber']);
        self::check($event['schemaVersion'] === 1 && is_string($event['eventId'])
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/D', $event['eventId']) === 1
            && $event['eventId'] !== '00000000-0000-0000-0000-000000000000'
            && is_string($event['eventType']));
        $occurred = self::utc($event['occurredAt']);
        $waybill = in_array($event['eventType'], self::WAYBILL_EVENTS, true);
        self::check($waybill === array_key_exists('waybillNumber', $event));
        if ($waybill) self::text($event['waybillNumber']);

        switch ($event['eventType']) {
            case 'WarehouseReceived':
                $p = self::object($event['payload'], ['expressId','expressNo','statusCode','receivedAt']);
                self::text($p['expressId']);
                self::text($p['expressNo']);
                self::check($p['statusCode'] === 'WAREHOUSE_RECEIVED');
                self::utc($p['receivedAt']);
                break;
            case 'WaybillParcelsLinked':
                $p = self::object($event['payload'], ['parcels']);
                self::check(is_array($p['parcels']) && count($p['parcels']) > 0 && count($p['parcels']) <= self::MAX_PARCELS);
                $seen = [];
                foreach ($p['parcels'] as $parcel) {
                    $row = self::object($parcel, ['expressId','expressNo']);
                    self::text($row['expressId']);
                    self::text($row['expressNo']);
                    // Prefix prevents PHP numeric string key coercion.
                    $key = 'id:' . $row['expressId'];
                    self::check(!isset($seen[$key]));
                    $seen[$key] = true;
                }
                break;
            case 'PackageMeasured':
                $p = self::object($event['payload'], ['expressId','marks','goodsType','goodsName',
                    'lengthCm','widthCm','heightCm','weightKg','volumeM3']);
                self::text($p['expressId']);
                foreach (['marks','goodsType','goodsName'] as $field) self::text($p[$field], 512);
                foreach (['lengthCm','widthCm','heightCm','weightKg','volumeM3'] as $field) self::number($p[$field]);
                break;
            case 'PackagePhotoChanged':
                $p = self::object($event['payload'], ['expressId']);
                self::text($p['expressId']);
                break;
            case 'WaybillContainerLinked':
                $p = self::object($event['payload'], ['containerId','insideNo']);
                self::text($p['containerId']);
                self::text($p['insideNo']);
                break;
            case 'LogisticsStatusChanged':
                $p = self::object($event['payload'], ['trackingEventId','statusCode','statusName'], ['location','remarks']);
                self::text($p['trackingEventId']);
                self::text($p['statusCode']);
                self::text($p['statusName'], 512);
                foreach (['location','remarks'] as $field) {
                    if (isset($p[$field])) self::text($p[$field], 2048);
                }
                break;
            default:
                self::check(false);
        }
        return ['event_id'=>$event['eventId'], 'schema_version'=>1,
            'event_type'=>$event['eventType'], 'occurred_utc'=>$occurred];
    }
}
