<?php
namespace App\Support;

final class HflExchange
{
    public static function production(): bool
    {
        return app()->environment('production')
            && config('hfl_exchange.production') === true
            && config('app.debug') === false
            && str_starts_with((string)config('app.url'), 'https://')
            && config('database.default') === 'mysql'
            && in_array(config('cache.default'), ['redis','database'], true)
            && in_array(config('queue.default'), ['redis','database'], true)
            && config('hfl_exchange.partner_approved') === true
            && !config('hfl_erpnext_auto.china_sync_enabled',false);
    }

    public static function allowed(): bool
    {
        return app()->environment(['testing','staging']) || self::production();
    }

    public static function storage(): bool
    {
        return app()->environment('staging') || self::production();
    }
}
