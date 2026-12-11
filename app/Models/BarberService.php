<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A service a barbershop sells by appointment (corte, barba…). */
class BarberService extends Model
{
    public const ICONS = ['scissors' => 'Tijeras', 'clipper' => 'Máquina', 'beard' => 'Barba', 'razor' => 'Navaja', 'crown' => 'Corona'];

    protected $fillable = [
        'store_id', 'name', 'description', 'image_path', 'icon', 'duration_minutes', 'price',
        'deposit_type', 'deposit_value', 'return_after_days', 'is_popular', 'is_active', 'sort_order',
    ];

    /** Same defaults as the table, so a freshly created model behaves like one read back. */
    protected $attributes = [
        'icon' => 'scissors', 'deposit_type' => 'fixed', 'deposit_value' => 0,
        'is_popular' => false, 'is_active' => true, 'sort_order' => 0,
    ];

    protected $casts = [
        'price'             => 'decimal:2',
        'deposit_value'     => 'decimal:2',
        'duration_minutes'  => 'integer',
        'return_after_days' => 'integer',
        'is_popular'        => 'boolean',
        'is_active'         => 'boolean',
    ];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Amount the customer pays online to hold the slot (never more than the price). */
    public function depositAmount(?float $price = null): float
    {
        $price ??= (float) $this->price;
        $deposit = $this->deposit_type === 'percent'
            ? round($price * (float) $this->deposit_value / 100, 2)
            : (float) $this->deposit_value;

        return max(0, min($deposit, $price));
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? asset('storage/' . $this->image_path) : null;
    }

    /** Shape the storefront's booking sheet reads. */
    public function toPublicArray(): array
    {
        return [
            'id'      => $this->id,
            'name'    => $this->name,
            'desc'    => $this->description,
            'min'     => $this->duration_minutes,
            'price'   => (float) $this->price,
            'deposit' => $this->depositAmount(),
            'icon'    => $this->icon,
            'popular' => $this->is_popular,
            'image'   => $this->image_url,
        ];
    }
}
