<?php

namespace App\Services\Telegram;

use App\Models\Customer;
use App\Models\Package;
use App\Models\TelegramCustomerLink;
use App\Models\TelegramNotificationLog;
use App\Models\TrackingEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TelegramPackageNotificationService
{
    public function __construct(
        private TelegramBotService $telegram
    ) {}

    public function notifyStatusChanged(
        Package $package,
        ?string $oldStatus,
        string $eventKey
    ): void {
        $revision=$package->notification_revision;
        $owner=$package->customer_id;
        $status=$package->status;
        $package = $package->fresh();

        if (!$package || !$package->customer_id || $revision!==$package->notification_revision
            || $owner!==$package->customer_id || $status!==$package->status) {
            return;
        }

        try {
            $log = TelegramNotificationLog::firstOrCreate(
                ['event_key' => $eventKey],
                [
                    'package_id' => $package->id,
                    'customer_id' => $package->customer_id,
                    'old_status' => $oldStatus,
                    'new_status' => (string) $package->status,
                    'status' => 'pending',
                ]
            );

            if (!$log->wasRecentlyCreated && $log->status === 'sent') {
                return;
            }

            $log->increment('attempts');
            $log->update([
                'status' => 'pending',
                'error' => null,
            ]);

            $customer = Customer::query()
                ->where('customer_id', $package->customer_id)
                ->whereRaw('LOWER(status) = ?', ['active'])
                ->first();

            $link = $customer ? TelegramCustomerLink::query()
                ->where('customer_id', $package->customer_id)
                ->where('verified_customer_id', $customer->getKey())
                ->first() : null;

            if (!$customer || !$link) {
                $log->update([
                    'status' => 'failed',
                    'error' => !$customer
                        ? 'Customer is missing or inactive.'
                        : 'Customer has no Telegram link.',
                ]);

                return;
            }

            $event = TrackingEvent::forPackage($package)
                ->orderByDesc('event_at')
                ->orderByDesc('id')
                ->first();

            $container = $package->china_container_number;
            $containerRecord = null;

            if (!$container) {
                $containerRecord = $package->containers()->first();
                $container = $containerRecord?->container_number;
            } else {
                $containerRecord = $package->containers()
                    ->where('container_number', $container)
                    ->first();
            }

            $eta = $package->eta
                ?: $containerRecord?->estimated_arrival
                ?: null;

            $fields = [
                '👤 Customer ID: ' . $package->customer_id,
                '📦 Package Code: ' . (
                    $package->code
                    ?: $package->tracking_number
                    ?: $package->package_id
                ),
                '🛍 Product: ' . (
                    $package->product_name ?: 'មិនមានព័ត៌មាន'
                ),
                '📍 Location: ' . (
                    $event?->location
                    ?: $package->warehouse_location
                    ?: 'មិនមានព័ត៌មាន'
                ),
                '🔄 Status: ' . (
                    $package->status ?: 'មិនមានព័ត៌មាន'
                ),
                '🚢 Container: ' . (
                    $container ?: 'មិនទាន់កំណត់'
                ),
                '🗓 ETA: ' . (
                    $eta ?: 'មិនទាន់កំណត់'
                ),
            ];

            if ($event?->note) {
                $fields[] = '📝 Note: ' . $event->note;
            }

            $message = "🔔 HFL Package Update\n\n"
                . implode("\n", $fields);

            $photoUrl = $this->findPhotoUrl($event?->photo);

            if (!$photoUrl) {
                $photoUrl = $this->findPhotoUrl([
                    $package->product_images,
                    $package->custom_images,
                ]);
            }

            $latest=Package::find($package->id);
            if (!$latest || $latest->notification_revision!==$revision || $latest->customer_id!==$owner
                || $latest->status!==$status || !TelegramCustomerLink::where('customer_id',$owner)
                    ->where('chat_id',$link->chat_id)->where('verified_customer_id', $customer->getKey())->exists()
                || !Customer::whereKey($customer->getKey())->where('customer_id', $owner)
                    ->whereRaw('LOWER(TRIM(status)) = ?', ['active'])->exists()) {
                $log->update(['status'=>'failed','error'=>'Superseded or recipient changed']);
                return;
            }
            $photoSent = false;

            if ($photoUrl) {
                try {
                    $this->telegram->sendPhoto(
                        $link->chat_id,
                        $photoUrl,
                        Str::limit($message, 900, '…')
                    );

                    $photoSent = true;
                } catch (Throwable $photoError) {
                    Log::warning(
                        'Telegram package notification photo failed',
                        [
                            'package_id' => $package->id,
                            'exception' => get_class($photoError),
                        ]
                    );
                }
            }

            if (!$photoSent) {
                $this->telegram->sendMessage(
                    $link->chat_id,
                    $message
                );
            }

            $log->update([
                'status' => 'sent',
                'sent_at' => now(),
                'error' => null,
                'meta' => [
                    'telegram_chat_id' => (string) $link->chat_id,
                    'photo_sent' => $photoSent,
                ],
            ]);
        } catch (Throwable $error) {
            if (isset($log) && $log->exists) {
                $log->update([
                    'status' => 'failed',
                    'error' => 'Telegram notification failed.',
                ]);
            }

            Log::error(
                'Telegram package notification failed',
                [
                    'package_id' => $package->id,
                    'exception' => get_class($error),
                ]
            );

            throw new \RuntimeException('Telegram notification failed.');
        }
    }

    private function findPhotoUrl(mixed $value): ?string
    {
        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_URL)
                && in_array(
                    strtolower(
                        (string) parse_url(
                            $value,
                            PHP_URL_SCHEME
                        )
                    ),
                    ['http', 'https'],
                    true
                )
                    ? $value
                    : null;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $url = $this->findPhotoUrl($item);

                if ($url) {
                    return $url;
                }
            }
        }

        return null;
    }
}
