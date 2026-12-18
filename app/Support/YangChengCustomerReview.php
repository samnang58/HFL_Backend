<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Read-only candidate review. A matching marks value is not proof of ownership.
 * No caller is permitted to use this result to authorize or import logistics records.
 */
final class YangChengCustomerReview
{
    public static function enabled(): bool
    {
        return app()->environment(['local','testing']) && config('hfl_yangcheng.customer_review') === true;
    }

    public function preview(string $eventId): array
    {
        if (!self::enabled()) throw new RuntimeException('Review disabled');
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/D', $eventId)) {
            throw new RuntimeException('Invalid event ID');
        }
        $row = DB::table('hfl_yangcheng_inbox')->where('event_id', $eventId)->first();
        if (!$row || $row->event_id !== $eventId || $row->state !== 'pending_review') {
            throw new RuntimeException('Event unavailable for review');
        }
        $stored = YangChengStoredEvent::read($row);
        $event = $stored['metadata'];
        $base = ['eventId'=>$eventId, 'eventType'=>$event['event_type'], 'approved'=>false];
        if ($event['event_type'] !== 'PackageMeasured') {
            return $base + ['result'=>in_array($event['event_type'], ['WarehouseReceived','PackagePhotoChanged'],true)
                ? 'awaiting_measurement' : 'waybill_review_required'];
        }
        $marks = $stored['body']['payload']['marks'];
        // Do not trim, uppercase, remove separators, use LIKE, or resolve by username/phone.
        // HFL's actual customer creation rules require a registered prefix.
        if (preg_match('/\A[A-Z0-9]{3,20}\z/D', $marks) !== 1) {
            return $base + ['result'=>'invalid_hfl_id_format'];
        }
        $prefixes = 0;
        foreach (DB::table('customer_id_prefixes')->pluck('prefix') as $prefix) {
            if (is_string($prefix) && preg_match('/\A[A-Z0-9]{2,8}\z/D', $prefix)
                && str_starts_with($marks, $prefix)
                && preg_match('/\A[A-Z0-9]{1,12}\z/D', substr($marks,strlen($prefix)))) {
                $prefixes++;
            }
        }
        if ($prefixes !== 1) {
            return $base + ['result'=>$prefixes===0 ? 'unregistered_prefix' : 'ambiguous_prefix'];
        }
        // OR queries protect against cross-column collision; SQL collations are
        // not sufficient for exact matches. A distinct username is never an ID.
        $rows = DB::table('customers')->where(function ($q) use ($marks) {
            $q->where('customer_id',$marks)->orWhere('customer_code',$marks)->orWhere('username',$marks);
        })->limit(2)->get(['id','customer_id','customer_code','status']);
        if ($rows->isEmpty()) return $base + ['result'=>'unmatched'];
        if ($rows->count() !== 1) return $base + ['result'=>'ambiguous_customer'];
        $customer = $rows->first();
        if ($customer->customer_id !== $marks || $customer->customer_code !== $marks) {
            return $base + ['result'=>'identity_mismatch'];
        }
        if ($customer->status !== 'Active') return $base + ['result'=>'inactive_customer'];
        return $base + ['result'=>'candidate_exact','customerPk'=>(int)$customer->id,'customerId'=>$marks];
    }
}
