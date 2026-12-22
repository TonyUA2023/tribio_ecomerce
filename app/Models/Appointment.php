<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A booked slot at a barbershop. Keeps a copy of the service so catalog edits never change it. */
class Appointment extends Model
{
    public const PENDING_PAYMENT = 'pending_payment';
    public const CONFIRMED = 'confirmed';
    public const IN_SERVICE = 'in_service';
    public const COMPLETED = 'completed';
    public const NO_SHOW = 'no_show';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::PENDING_PAYMENT => 'Pendiente de anticipo',
        self::CONFIRMED       => 'Confirmada',
        self::IN_SERVICE      => 'En atención',
        self::COMPLETED       => 'Completada',
        self::NO_SHOW         => 'No asistió',
        self::CANCELLED       => 'Cancelada',
    ];

    public const SOURCE_WEB = 'web';
    public const SOURCE_LOCAL = 'local';
    public const SOURCE_PHONE = 'phone';

    protected $fillable = [
        'store_id', 'barber_id', 'barber_service_id', 'staff_user_id', 'user_id', 'contact_id',
        'customer_name', 'customer_phone', 'service_name', 'duration_minutes', 'starts_at', 'ends_at',
        'status', 'source', 'price', 'deposit_amount', 'deposit_paid_at', 'deposit_method', 'deposit_reference', 'deposit_proof_path', 'deposit_reported_at', 'balance_paid_at', 'balance_method',
        'hold_expires_at', 'promo_applied', 'barber_promotion_id', 'reward_redeemed', 'stamped_at', 'notes',
        'notify_whatsapp', 'confirmation_sent_at', 'reminder_sent_at', 'return_reminded_at', 'created_by', 'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'starts_at'       => 'datetime',
        'ends_at'         => 'datetime',
        'deposit_paid_at' => 'datetime',
        'deposit_reported_at' => 'datetime',
        'balance_paid_at' => 'datetime',
        'hold_expires_at' => 'datetime',
        'cancelled_at'    => 'datetime',
        'price'           => 'decimal:2',
        'deposit_amount'  => 'decimal:2',
        'promo_applied'   => 'boolean',
        'reward_redeemed' => 'boolean',
        'stamped_at'      => 'datetime',
        'notify_whatsapp' => 'boolean',
        'confirmation_sent_at' => 'datetime',
        'reminder_sent_at'     => 'datetime',
        'return_reminded_at'   => 'datetime',
    ];

    /**
     * Confirmed (online, deposit paid, booked at the shop) → WhatsApp confirmation, once the
     * transaction that confirmed it has committed and the customer is linked to "Clientes".
     */
    protected static function booted(): void
    {
        static::saved(function (Appointment $appointment) {
            // Booked online with the deposit pending: the customer gets their appointment right away.
            if ($appointment->wasRecentlyCreated && $appointment->status === self::PENDING_PAYMENT && $appointment->notify_whatsapp) {
                \Illuminate\Support\Facades\DB::afterCommit(function () use ($appointment) {
                    if ($fresh = $appointment->fresh(['store', 'contact'])) {
                        app(\App\Services\Barbershop\AppointmentNotifier::class)->booked($fresh);
                    }
                });
            }
            if ($appointment->status === self::CONFIRMED && $appointment->notify_whatsapp && !$appointment->confirmation_sent_at
                && ($appointment->wasRecentlyCreated || $appointment->wasChanged('status'))) {
                \Illuminate\Support\Facades\DB::afterCommit(function () use ($appointment) {
                    if ($fresh = $appointment->fresh(['store', 'contact'])) {
                        app(\App\Services\Barbershop\AppointmentNotifier::class)->confirmed($fresh);
                    }
                });
            }
        });
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function barber()
    {
        return $this->belongsTo(Barber::class);
    }

    public function service()
    {
        return $this->belongsTo(BarberService::class, 'barber_service_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    /** The promotion it was booked with (null when booked at the regular price, or the promo was deleted). */
    public function promotion(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(BarberPromotion::class, 'barber_promotion_id');
    }

    /**
     * Appointments that take up their time slot: confirmed or in progress, plus unpaid ones whose
     * hold has not run out yet. Completed ones count too, so a slot never reopens after the fact.
     */
    public function scopeOccupying(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereIn('status', [self::CONFIRMED, self::IN_SERVICE, self::COMPLETED])
                ->orWhere(fn (Builder $p) => $p->where('status', self::PENDING_PAYMENT)->where('hold_expires_at', '>', now()));
        });
    }

    /** Still waiting for its deposit (paid neither online nor confirmed by the barber). */
    public function awaitingDeposit(): bool
    {
        return $this->status === self::PENDING_PAYMENT && !$this->deposit_paid_at;
    }

    /** The customer said they paid by Yape/Plin/transfer and the barber has not checked it yet. */
    public function depositReported(): bool
    {
        return $this->awaitingDeposit() && $this->deposit_reported_at !== null;
    }

    public function review()
    {
        return $this->hasOne(ProductReview::class);
    }

    /** What is still to be paid at the shop (nothing for a club free cut). */
    public function balance(): float
    {
        if ($this->reward_redeemed) {
            return 0.0;
        }

        return max(0, (float) $this->price - ($this->deposit_paid_at ? (float) $this->deposit_amount : 0));
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
