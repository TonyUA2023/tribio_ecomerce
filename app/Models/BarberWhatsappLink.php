<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The barber's own WhatsApp, linked as a device through Evolution API, used only for two notices
 * of an appointment: the confirmation and the reminder 30 minutes before.
 */
class BarberWhatsappLink extends Model
{
    public const PENDING = 'pending';   // waiting for the QR to be scanned
    public const OPEN = 'open';         // linked: notices go out
    public const CLOSE = 'close';       // unlinked from the phone, or the session dropped

    protected $fillable = ['store_id', 'instance', 'status', 'phone', 'accepted_by', 'accepted_at', 'connected_at', 'checked_at', 'last_error'];

    protected $casts = ['accepted_at' => 'datetime', 'connected_at' => 'datetime', 'checked_at' => 'datetime'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
