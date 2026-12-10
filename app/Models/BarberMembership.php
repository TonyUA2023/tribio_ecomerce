<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A customer's card in the barbershop's club: stamps per visit and free cuts earned. */
class BarberMembership extends Model
{
    public const REQUESTED = 'requested';
    public const ACTIVE = 'active';
    public const DECLINED = 'declined';
    public const CANCELLED = 'cancelled';

    public const SOURCES = ['request' => 'Lo solicitó', 'auto' => 'Por frecuencia', 'manual' => 'Agregado por ti'];

    protected $fillable = [
        'store_id', 'contact_id', 'user_id', 'status', 'source', 'stamps', 'rewards', 'rewards_used', 'requested_at', 'joined_at',
    ];

    protected $attributes = ['stamps' => 0, 'rewards' => 0, 'rewards_used' => 0];

    protected $casts = [
        'stamps'       => 'integer',
        'rewards'      => 'integer',
        'rewards_used' => 'integer',
        'requested_at' => 'datetime',
        'joined_at'    => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
