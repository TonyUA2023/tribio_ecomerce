<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * A barber of a shop with a team. A shop without barbers works as one agenda (with its chairs);
 * once it has barbers, each one takes one customer at a time, with the shop's hours or their own.
 */
class Barber extends Model
{
    protected $fillable = ['store_id', 'name', 'specialty', 'photo_path', 'own_hours', 'is_active', 'sort_order'];

    protected $casts = ['own_hours' => 'boolean', 'is_active' => 'boolean', 'sort_order' => 'integer'];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function hours()
    {
        return $this->hasMany(BarberHour::class)->orderBy('weekday')->orderBy('opens_at');
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }

    public function initials(): string
    {
        $words = preg_split('/\s+/', trim($this->name)) ?: [];

        return mb_strtoupper(collect($words)->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('')) ?: '?';
    }

    /** What the booking page shows about this barber. */
    public function publicCard(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'specialty' => $this->specialty, 'photo' => $this->photo_url, 'initials' => $this->initials()];
    }
}
