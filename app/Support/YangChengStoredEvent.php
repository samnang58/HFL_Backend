<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;

final class YangChengStoredEvent
{
    public static function read(object $row): array
    {
        if ($row->state !== 'pending_review') throw new RuntimeException('Event unavailable');
        $raw = Crypt::decryptString($row->encrypted_event);
        if (!hash_equals($row->body_sha256, hash('sha256', $raw))) throw new RuntimeException('Event hash mismatch');
        $metadata = YangChengEvent::parse($raw);
        if ($metadata['event_id'] !== $row->event_id
            || $metadata['event_type'] !== $row->event_type
            || $metadata['schema_version'] !== (int)$row->schema_version
            || $metadata['occurred_utc'] !== (string)$row->occurred_utc) throw new RuntimeException('Event metadata mismatch');
        return ['metadata'=>$metadata,'body'=>json_decode($raw,true,16,JSON_THROW_ON_ERROR),'bytes'=>strlen($raw)];
    }
}
