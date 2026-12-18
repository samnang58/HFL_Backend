<?php

namespace App\Http\Controllers\Api;

use App\Support\{YangChengEvent,YangChengReferences,YangChengPhotoJobs};
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB};
use InvalidArgumentException;
use JsonException;
use Throwable;

/** Draft-only receiving interface. Acknowledges durable encrypted staging, not business import. */
final class YangChengInbox
{
    public function __invoke(Request $request)
    {
        $reply = static fn(int $status, array $body) => response()->json($body, $status)
            ->header('Cache-Control', 'no-store');
        $error = static fn(int $status, string $code) => $reply($status, ['success'=>false, 'error'=>['code'=>$code]]);
        $secret = config('hfl_yangcheng.inbound_token');
        // This phase is local/testing only, even if enabled in a production environment.
        if (!app()->environment(['local','testing']) || config('hfl_yangcheng.receive') !== true
            || !is_string($secret) || preg_match('/\A[0-9a-f]{64}\z/D', $secret) !== 1
            || in_array($secret, [config('hfl_exchange.secret'), config('china_customer_sync.token'),
                config('china_waybill_detail.token')], true)) {
            return $error(404, 'disabled');
        }
        $headers = $request->headers->all('authorization');
        if (count($headers) !== 1 || !preg_match('/\ABearer ([0-9a-f]{64})\z/D', $headers[0], $m)
            || !hash_equals($secret, $m[1])) {
            return $error(401, 'unauthorized');
        }
        if (!$request->isJson() || $request->getQueryString() !== null) {
            return $error(400, 'json_required');
        }
        $raw = $request->getContent();
        if (strlen($raw) > YangChengEvent::MAX_BYTES) return $error(413, 'too_large');
        try {
            $event = YangChengEvent::parse($raw);
        } catch (InvalidArgumentException|JsonException|\DateMalformedStringException) {
            return $error(400, 'invalid_event');
        }

        $hash = hash('sha256', $raw);
        $id = $event['event_id'];
        $ack = static fn() => $reply(200, ['success'=>true, 'eventId'=>$id]);
        $prior = static fn() => DB::table('hfl_yangcheng_inbox')->where('event_id', $id)->value('body_sha256');
        try {
            if (($existing = $prior()) !== null) {
                return hash_equals($existing, $hash) ? $ack() : $error(409, 'event_conflict');
            }
            try {
                DB::transaction(static function () use ($event, $raw, $hash) {
                    $inboxId=DB::table('hfl_yangcheng_inbox')->insertGetId($event + [
                        'body_sha256'=>$hash, 'encrypted_event'=>Crypt::encryptString($raw),
                        'state'=>'pending_review', 'refs_key_tag'=>YangChengReferences::tag(),
                        'created_at'=>now(), 'updated_at'=>now(),
                    ]);
                    YangChengReferences::insertFor($inboxId,json_decode($raw,true,16,JSON_THROW_ON_ERROR));
                    if ($event['event_type']==='PackagePhotoChanged') YangChengPhotoJobs::stage($inboxId);
                });
            } catch (UniqueConstraintViolationException) {
                // Concurrent retry: the committed row must match the original body.
                $existing = $prior();
                if ($existing === null) return $error(503, 'storage_unavailable');
                return hash_equals($existing, $hash) ? $ack() : $error(409, 'event_conflict');
            }
            return $ack();
        } catch (Throwable) {
            // Never expose raw events, credentials or database exception details.
            return $error(503, 'storage_unavailable');
        }
    }
}
