<?php

namespace App\Services\Barbershop;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/** The deploy never runs migrations: barbershop features stay off until 2026_12_10_120000 has run. */
class BarbershopSchema
{
    private const CACHE_KEY = 'barbershop.ready';

    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === true || Cache::get(self::CACHE_KEY) === true) {
            return $ready = true;
        }

        try {
            $ready = Schema::hasTable('appointments') && Schema::hasColumn('stores', 'business_type');
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        if ($ready) {
            Cache::put(self::CACHE_KEY, true, now()->addDay());
        }

        return $ready;
    }

    /** Barbers (2026_12_12_100000): until it runs every shop works as a single agenda. */
    public static function barbersReady(): bool
    {
        static $ready = null;
        if ($ready === true || Cache::get(self::CACHE_KEY . '.barbers') === true) {
            return $ready = true;
        }

        try {
            $ready = Schema::hasTable('barbers') && Schema::hasColumn('appointments', 'barber_id');
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        if ($ready) {
            Cache::put(self::CACHE_KEY . '.barbers', true, now()->addDay());
        }

        return $ready;
    }
}
