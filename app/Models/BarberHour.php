<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One opening window of the weekly schedule; several on the same day make a split shift. */
class BarberHour extends Model
{
    public const DAYS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 0 => 'Domingo'];

    protected $fillable = ['store_id', 'barber_id', 'staff_user_id', 'weekday', 'opens_at', 'closes_at'];

    protected $casts = ['weekday' => 'integer'];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /** "09:00:00" (MySQL) or "09:00" → "09:00". */
    public function opens(): string
    {
        return substr((string) $this->opens_at, 0, 5);
    }

    public function closes(): string
    {
        return substr((string) $this->closes_at, 0, 5);
    }
}
