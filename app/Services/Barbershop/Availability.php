<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\BarberTimeBlock;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which start times a barbershop can take for a service on a given day.
 *
 * Open windows = weekly hours of that weekday + "open" extra blocks − "closed" blocks.
 * A start time fits when the whole service fits inside one window and, during it, fewer
 * appointments than the shop's capacity are taking up the chairs (see Appointment::occupying).
 * Everything is computed in the shop's wall-clock time (America/Lima) and stored in the app's timezone.
 */
class Availability
{
    public static function tz(): string
    {
        return (string) config('app.booking_timezone', 'America/Lima');
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::tz());
    }

    /** "2026-12-14" → that day at 00:00 in the shop's zone. */
    public static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::tz());
    }

    /** "2026-12-14" + "16:30" → that moment in the shop's zone. */
    public static function at(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i', "$date $time", self::tz());
    }

    /**
     * Opening windows of a day, merged and sorted.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function windows(Store $store, CarbonImmutable $day, ?Collection $blocks = null): array
    {
        $day = $day->setTimezone(self::tz())->startOfDay();
        $windows = [];
        foreach ($store->barberHours->where('weekday', $day->dayOfWeek)->whereNull('staff_user_id') as $hour) {
            $open = $day->setTimeFromTimeString($hour->opens());
            $close = $day->setTimeFromTimeString($hour->closes());
            if ($close > $open) {
                $windows[] = [$open, $close];
            }
        }

        // Blocks may cover more days (days() loads them once for the whole range): occurrenceOn() picks this day's.
        $blocks ??= $this->blocksAround($store, $day);
        foreach ($blocks->where('kind', BarberTimeBlock::KIND_OPEN) as $block) {
            if ($range = $block->occurrenceOn($day)) {
                $windows[] = $range;
            }
        }
        $windows = $this->merge($windows);

        foreach ($blocks->where('kind', BarberTimeBlock::KIND_CLOSED) as $block) {
            if ($range = $block->occurrenceOn($day)) {
                $windows = $this->subtract($windows, $range);
            }
        }

        return $windows;
    }

    /**
     * Free start times ("H:i") for a service on a day.
     *
     * @param  bool  $online  true applies the online rules (minimum notice, how far ahead); the barber at the shop skips them.
     * @return list<string>
     */
    public function slots(Store $store, BarberService $service, CarbonImmutable $day, bool $online = true, ?int $ignoreAppointmentId = null): array
    {
        $day = $day->setTimezone(self::tz())->startOfDay();

        return $this->daySlots($store, $service, $day, $online, fn () => $this->occupying($store, $day, $ignoreAppointmentId), fn () => $this->blocksAround($store, $day));
    }

    /**
     * @param  \Closure(): Collection  $booked  the day's appointments, only loaded when the day is bookable at all
     * @param  \Closure(): Collection  $blocks  time blocks covering the day
     * @return list<string>
     */
    private function daySlots(Store $store, BarberService $service, CarbonImmutable $day, bool $online, \Closure $booked, \Closure $blocks): array
    {
        $now = self::now();
        if ($online && ($day > $now->startOfDay()->addDays($store->bookingSetting('max_days_ahead')) || $day < $now->startOfDay())) {
            return [];
        }

        $step = max(5, $store->bookingSetting('slot_minutes'));
        $duration = max(5, (int) $service->duration_minutes);
        $earliest = $online ? $now->addMinutes($store->bookingSetting('min_notice_minutes')) : $now->subYears(10);
        $windows = $this->windows($store, $day, $blocks());
        if (!$windows) {
            return [];
        }
        $booked = $booked();
        $capacity = max(1, $store->bookingSetting('capacity'));

        $slots = [];
        foreach ($windows as [$open, $close]) {
            for ($start = $open; $start->addMinutes($duration) <= $close; $start = $start->addMinutes($step)) {
                $end = $start->addMinutes($duration);
                if ($start < $earliest || $this->busiest($booked, $start, $end) >= $capacity) {
                    continue;
                }
                $slots[$start->format('H:i')] = true;
            }
        }

        return array_keys($slots);
    }

    /** Can one more appointment of $minutes start at $start (ignoring opening hours: the barber may squeeze one in)? */
    public function hasRoom(Store $store, CarbonImmutable $start, int $minutes, ?int $ignoreAppointmentId = null): bool
    {
        $start = $start->setTimezone(self::tz());
        $booked = $this->occupying($store, $start->startOfDay(), $ignoreAppointmentId);

        return $this->busiest($booked, $start, $start->addMinutes($minutes)) < max(1, $store->bookingSetting('capacity'));
    }

    /**
     * The next $count days with their free start times, for the day picker: one answer for the whole
     * picker, so changing day needs no other request. Appointments and time blocks are read once for
     * the whole range (two queries instead of two per day).
     *
     * @return list<array{date: string, slots: int, times: list<string>}>
     */
    public function days(Store $store, BarberService $service, int $count = 14): array
    {
        $today = self::now()->startOfDay();
        $count = max(0, min($count, $store->bookingSetting('max_days_ahead') + 1));
        if ($count === 0) {
            return [];
        }
        $store->loadMissing('barberHours');
        $last = $today->addDays($count - 1);
        $booked = $this->occupyingBetween($store, $today, $last, null);
        $blocks = $this->blocksBetween($store, $today, $last);

        $days = [];
        for ($i = 0; $i < $count; $i++) {
            $day = $today->addDays($i);
            $from = $day->subHours(12);
            $to = $day->addDay()->addHours(12);
            $times = $this->daySlots($store, $service, $day, true,
                fn () => $booked->filter(fn (array $a) => $a[0] < $to && $a[1] > $from)->values(), fn () => $blocks);
            $days[] = ['date' => $day->format('Y-m-d'), 'slots' => count($times), 'times' => $times];
        }

        return $days;
    }

    /** Appointments taking up time that day (a little wider, for services crossing midnight). */
    private function occupying(Store $store, CarbonImmutable $day, ?int $ignoreId): Collection
    {
        return $this->occupyingBetween($store, $day, $day, $ignoreId);
    }

    /** Appointments taking up time from the first day to the last (inclusive), with the same margin. */
    private function occupyingBetween(Store $store, CarbonImmutable $first, CarbonImmutable $last, ?int $ignoreId): Collection
    {
        return Appointment::where('store_id', $store->id)
            ->occupying()
            ->where('starts_at', '<', $last->addDay()->addHours(12)->setTimezone(config('app.timezone')))
            ->where('ends_at', '>', $first->subHours(12)->setTimezone(config('app.timezone')))
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get(['id', 'starts_at', 'ends_at'])
            ->map(fn (Appointment $a) => [
                CarbonImmutable::instance($a->starts_at)->setTimezone(self::tz()),
                CarbonImmutable::instance($a->ends_at)->setTimezone(self::tz()),
            ]);
    }

    /** Most appointments running at the same time inside [start, end). */
    private function busiest(Collection $booked, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $overlapping = $booked->filter(fn (array $a) => $a[0] < $end && $a[1] > $start);
        if ($overlapping->count() <= 1) {
            return $overlapping->count();
        }
        $max = 0;
        foreach ($overlapping as [$s]) {
            $point = max($s, $start);
            $max = max($max, $overlapping->filter(fn (array $a) => $a[0] <= $point && $a[1] > $point)->count());
        }

        return $max;
    }

    private function blocksAround(Store $store, CarbonImmutable $day): Collection
    {
        return $this->blocksBetween($store, $day, $day);
    }

    /** Time blocks that can touch any day from $first to $last (inclusive). */
    private function blocksBetween(Store $store, CarbonImmutable $first, CarbonImmutable $last): Collection
    {
        $from = $first->setTimezone(config('app.timezone'));
        $to = $last->addDay()->setTimezone(config('app.timezone'));

        return BarberTimeBlock::where('store_id', $store->id)
            ->whereNull('staff_user_id')
            ->where(function ($q) use ($from, $to) {
                $q->where(fn ($one) => $one->where('weekly', false)->where('starts_at', '<', $to)->where('ends_at', '>', $from))
                    ->orWhere(fn ($weekly) => $weekly->where('weekly', true)->where('starts_at', '<', $to)
                        ->where(fn ($u) => $u->whereNull('repeat_until')->orWhere('repeat_until', '>=', $from->toDateString())));
            })
            ->get();
    }

    /** @param list<array{0: CarbonImmutable, 1: CarbonImmutable}> $ranges */
    private function merge(array $ranges): array
    {
        usort($ranges, fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($ranges as $range) {
            $last = count($merged) - 1;
            if ($last >= 0 && $range[0] <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $range[1]);
            } else {
                $merged[] = $range;
            }
        }

        return $merged;
    }

    /** @param list<array{0: CarbonImmutable, 1: CarbonImmutable}> $windows */
    private function subtract(array $windows, array $cut): array
    {
        $out = [];
        foreach ($windows as [$s, $e]) {
            if ($cut[1] <= $s || $cut[0] >= $e) {
                $out[] = [$s, $e];
                continue;
            }
            if ($cut[0] > $s) {
                $out[] = [$s, $cut[0]];
            }
            if ($cut[1] < $e) {
                $out[] = [$cut[1], $e];
            }
        }

        return $out;
    }
}
