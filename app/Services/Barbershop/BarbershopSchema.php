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

    /** Work feed (2026_12_15_100000): until it runs photos and reels show without service, likes or comments. */
    public static function feedReady(): bool
    {
        static $ready = null;
        if ($ready === true || Cache::get(self::CACHE_KEY . '.feed') === true) {
            return $ready = true;
        }

        try {
            $ready = Schema::hasTable('gallery_comments') && Schema::hasColumn('gallery_items', 'barber_service_id');
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        if ($ready) {
            Cache::put(self::CACHE_KEY . '.feed', true, now()->addDay());
        }

        return $ready;
    }

    /** Payment screenshot (2026_12_16_120000): until it runs the customer only sends the operation number. */
    public static function proofReady(): bool
    {
        static $ready = null;
        if ($ready === true || Cache::get(self::CACHE_KEY . '.proof') === true) {
            return $ready = true;
        }

        try {
            $ready = Schema::hasColumn('appointments', 'deposit_proof_path');
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        if ($ready) {
            Cache::put(self::CACHE_KEY . '.proof', true, now()->addDay());
        }

        return $ready;
    }
}
