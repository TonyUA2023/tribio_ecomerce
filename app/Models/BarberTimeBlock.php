<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Time the barber does NOT take bookings (closed: lunch, a free afternoon, holidays) or extra time
 * outside the usual schedule (open). It can repeat every week on the same weekday and hours.
 */
class BarberTimeBlock extends Model
{
    public const KIND_CLOSED = 'closed';
    public const KIND_OPEN = 'open';

    protected $fillable = ['store_id', 'barber_id', 'staff_user_id', 'kind', 'starts_at', 'ends_at', 'weekly', 'repeat_until', 'reason', 'created_by'];

    protected $casts = [
        'starts_at'    => 'datetime',
        'ends_at'      => 'datetime',
        'repeat_until' => 'date',
        'weekly'       => 'boolean',
    ];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /** null = the whole shop (every barber). */
    public function barber()
    {
        return $this->belongsTo(Barber::class);
    }

    /**
     * Where this block falls on a given day, as [start, end] in that day's time — or null.
     * A weekly block repeats on the weekday of its first date, from that date until repeat_until.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function occurrenceOn(CarbonImmutable $day): ?array
    {
        // Stored in the app's timezone; repeated "every Monday 3 pm" is a wall-clock rule of the shop's own zone.
        $start = CarbonImmutable::instance($this->starts_at)->setTimezone($day->getTimezone());
        $end = CarbonImmutable::instance($this->ends_at)->setTimezone($day->getTimezone());
        $dayStart = $day->startOfDay();
        $dayEnd = $dayStart->addDay();

        if (!$this->weekly) {
            return ($start < $dayEnd && $end > $dayStart) ? [max($start, $dayStart), min($end, $dayEnd)] : null;
        }

        if ($dayStart < $start->startOfDay() || $day->dayOfWeek !== $start->dayOfWeek
            || ($this->repeat_until && $dayStart > CarbonImmutable::instance($this->repeat_until)->endOfDay())) {
            return null;
        }
        $offset = (int) $start->startOfDay()->diffInDays($dayStart);
        $from = $start->addDays($offset);

        return [$from, $from->addSeconds((int) $start->diffInSeconds($end))];
    }

    public function describe(): string
    {
        $days = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $tz = \App\Services\Barbershop\Availability::tz();
        $from = $this->starts_at->copy()->setTimezone($tz);
        $to = $this->ends_at->copy()->setTimezone($tz);
        $hours = $from->format('g:i a') . ' – ' . $to->format('g:i a');
        if ($this->weekly) {
            return 'Todos los ' . $days[$from->dayOfWeek] . ' · ' . $hours
                . ($this->repeat_until ? ' (hasta el ' . $this->repeat_until->format('d/m/Y') . ')' : '');
        }
        if ($from->isSameDay($to)) {
            return $from->locale('es')->translatedFormat('D d M') . ' · ' . $hours;
        }

        return $from->locale('es')->translatedFormat('d M, g:i a') . ' → ' . $to->locale('es')->translatedFormat('d M, g:i a');
    }
}
