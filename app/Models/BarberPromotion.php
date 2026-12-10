<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** Limited-time special price of one service, shown as the banner under the page cover. */
class BarberPromotion extends Model
{
    protected $fillable = [
        'store_id', 'barber_service_id', 'kicker', 'title', 'description', 'promo_price', 'image_path',
        'starts_at', 'ends_at', 'members_only', 'is_active',
    ];

    protected $attributes = ['members_only' => false, 'is_active' => true];

    protected $casts = [
        'promo_price'  => 'decimal:2',
        'starts_at'    => 'datetime',
        'ends_at'      => 'datetime',
        'members_only' => 'boolean',
        'is_active'    => 'boolean',
    ];

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function service()
    {
        return $this->belongsTo(BarberService::class, 'barber_service_id');
    }

    /** Running now: switched on, started, not ended. */
    public function scopeRunning(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('ends_at', '>', now())
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()));
    }

    public function isRunning(): bool
    {
        return $this->is_active && $this->ends_at->isFuture() && (!$this->starts_at || $this->starts_at->isPast());
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    public function discountPercent(): int
    {
        $price = (float) $this->service?->price;

        return $price > 0 ? (int) round((1 - (float) $this->promo_price / $price) * 100) : 0;
    }
}
