<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
use App\Models\PendingCheckout;
use App\Models\Store;
use App\Services\Payments\ManualPayments;
use App\Services\Payments\MercadoPagoPayments;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * How a customer pays the deposit that holds their appointment, reusing the store's own payment
 * setup: Mercado Pago Checkout Pro (cards, Yape inside Mercado Pago…) confirmed by Mercado Pago's
 * API or webhook, or Yape/Plin/transfer reported by the customer and checked by the barber.
 */
class DepositPayments
{
    /** Minutes the slot stays held once the customer is sent to Mercado Pago. */
    private const CHECKOUT_MINUTES = 30;

    /** Why releaseExpired() cancelled a booking: only those can be revived by a late Yape/Plin report. */
    public const RELEASED_REASON = 'El anticipo no se pagó a tiempo.';

    public function __construct(
        private Availability $availability,
        private ManualPayments $manual,
        private MercadoPagoPayments $mercadoPago,
    ) {
    }

    public function mercadoPagoReady(Store $store): bool
    {
        return $store->payment_gateway === 'mercado_pago' && $this->mercadoPago->token($store) !== null;
    }

    /** Yape, Plin and transfer as set up in "Cobros en línea" (cash on delivery makes no sense here). */
    public function manualMethods(Store $store): array
    {
        return array_values(array_filter($this->manual->enabledFor($store), fn ($m) => $m['confirmable']));
    }

    /** Without any way to pay online the deposit is not asked: the booking is confirmed directly. */
    public function canCollect(Store $store): bool
    {
        return $this->mercadoPagoReady($store) || $this->manualMethods($store) !== [];
    }

    /** What the booking sheet offers. Holder names and numbers are the store's, already public. */
    public function options(Store $store): array
    {
        return [
            'mercadopago' => $this->mercadoPagoReady($store),
            'manual'      => array_map(fn ($m) => array_intersect_key($m, array_flip(['method', 'label', 'holder', 'phone', 'bank', 'account', 'cci', 'instructions', 'qr_url'])), $this->manualMethods($store)),
        ];
    }

    /** @return string the Mercado Pago URL to send the customer to */
    public function startMercadoPago(Appointment $appointment, string $returnUrlPattern): string
    {
        $store = $appointment->store;
        if (!$appointment->awaitingDeposit() || !$this->mercadoPagoReady($store)) {
            throw new BookingException('Esta cita no tiene un anticipo pendiente.');
        }
        if ($appointment->hold_expires_at && $appointment->hold_expires_at->isPast()) {
            throw new BookingException('El tiempo para pagar el anticipo terminó. Vuelve a elegir tu horario.');
        }

        // Paying takes a while: keep the slot while the customer is on Mercado Pago.
        $holdUntil = now()->addMinutes(self::CHECKOUT_MINUTES);
        if ($appointment->hold_expires_at->lt($holdUntil)) {
            $appointment->update(['hold_expires_at' => $holdUntil]);
        }

        for ($n = 1; PendingCheckout::where('reference', $reference = "CITA{$appointment->id}-{$n}")->exists(); $n++) {
        }
        $amount = round((float) $appointment->deposit_amount, 2);
        $pending = PendingCheckout::create([
            'store_id'     => $store->id,
            'reference'    => $reference,
            'gateway'      => 'mercadopago',
            'gateway_meta' => ['return_token' => Str::random(40)],
            'payload'      => [
                'deposit_for_appointment_id' => $appointment->id,
                'total' => $amount, 'amount_due_now' => $amount, 'currency' => 'PEN', 'items' => [],
            ],
        ]);

        $backUrl = str_replace(['REFERENCE', 'TOKEN'], [$reference, $pending->gateway_meta['return_token']], $returnUrlPattern);
        $start = $appointment->starts_at->copy()->setTimezone(Availability::tz());
        $body = [
            'items' => [[
                'title'       => Str::limit("Anticipo {$appointment->service_name} · {$start->format('d/m H:i')}", 120),
                'quantity'    => 1,
                'unit_price'  => $amount,
                'currency_id' => 'PEN',
            ]],
            'payer'              => ['name' => $appointment->customer_name, 'email' => $appointment->user?->email],
            'back_urls'          => ['success' => $backUrl, 'failure' => $backUrl, 'pending' => $backUrl],
            'external_reference' => $reference,
            'statement_descriptor' => Str::limit(preg_replace('/[^A-Za-z0-9 ]/', '', $store->name), 22),
            // Cash vouchers (PagoEfectivo, agentes) are paid hours later, long after the hold ends.
            'payment_methods'    => ['excluded_payment_types' => [['id' => 'ticket'], ['id' => 'atm']]],
            'expires'            => true,
            'expiration_date_to' => $holdUntil->toIso8601String(),
        ];
        if (!str_contains($backUrl, 'localhost') && !str_contains($backUrl, '127.0.0.1')) {
            $body['auto_return'] = 'approved';
            $body['notification_url'] = route('api.mercadopago.webhook', [$store->id]);
        }

        try {
            $client = app()->makeWith(Client::class, ['config' => ['timeout' => 15]]);
            $response = $client->post('https://api.mercadopago.com/checkout/preferences', [
                'headers' => ['Authorization' => 'Bearer ' . $this->mercadoPago->token($store), 'Content-Type' => 'application/json'],
                'json'    => $body,
            ]);
            $preference = json_decode($response->getBody()->getContents(), true);
        } catch (\Throwable $e) {
            $pending->delete();
            throw $e;
        }

        $sandbox = str_starts_with((string) $this->mercadoPago->token($store), 'TEST-');
        $url = $sandbox ? ($preference['sandbox_init_point'] ?? $preference['init_point'] ?? null) : ($preference['init_point'] ?? null);
        if (!$url) {
            $pending->delete();
            throw new \RuntimeException('Mercado Pago no devolvió una URL de pago.');
        }
        $pending->update(['gateway_ref' => $preference['id'] ?? null]);

        return $url;
    }

    /**
     * Applies what Mercado Pago's API reported (webhook, or a verified return) — never query
     * parameters. Idempotent: the first approved call marks the draft settled.
     */
    public function settleMercadoPago(PendingCheckout $pending, array $payment): ?Appointment
    {
        if (!$pending->isAppointmentDeposit()) {
            throw new \LogicException('settleMercadoPago() solo aplica a anticipos de citas.');
        }
        $status = (string) ($payment['status'] ?? '');
        if ($status !== 'approved') {
            $pending->update(['gateway_meta' => array_merge($pending->gateway_meta ?? [], ['last_status' => $status])]);

            return null;
        }

        $paymentId = (string) ($payment['id'] ?? '');
        $first = DB::transaction(function () use ($pending, $paymentId) {
            $locked = PendingCheckout::whereKey($pending->id)->lockForUpdate()->firstOrFail();
            if (!empty($locked->gateway_meta['settled'])) {
                return false;
            }
            $locked->update(['gateway_meta' => array_merge($locked->gateway_meta ?? [], [
                'settled' => true, 'payment_id' => $paymentId, 'last_status' => 'approved',
            ])]);

            return true;
        });
        $pending->refresh();
        if (!$first) {
            return null;
        }

        $appointment = Appointment::where('store_id', $pending->store_id)->find($pending->payload['deposit_for_appointment_id']);
        if (!$appointment) {
            Log::critical('Anticipo aprobado para una cita que ya no existe.', ['reference' => $pending->reference, 'payment_id' => $paymentId]);

            return null;
        }

        return $this->markPaid($appointment, 'mercadopago', $paymentId !== '' ? $paymentId : $pending->reference);
    }

    /**
     * Records a received deposit and confirms the appointment. A payment that arrives after the hold
     * ran out still confirms it when the slot is free; otherwise the money is recorded and the barber
     * is left a note to reschedule or refund — it is never lost silently.
     */
    public function markPaid(Appointment $appointment, string $method, ?string $reference = null): Appointment
    {
        return DB::transaction(function () use ($appointment, $method, $reference) {
            $store = Store::whereKey($appointment->store_id)->lockForUpdate()->firstOrFail();
            $appointment = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($appointment->deposit_paid_at) {
                return $appointment;
            }

            $paid = [
                'deposit_paid_at'   => now(),
                'deposit_method'    => $method,
                'deposit_reference' => $reference ?? $appointment->deposit_reference,
                'hold_expires_at'   => null,
            ];
            $revivable = in_array($appointment->status, [Appointment::PENDING_PAYMENT, Appointment::CANCELLED], true)
                && $appointment->starts_at->isFuture()
                && ($appointment->status === Appointment::PENDING_PAYMENT && $appointment->hold_expires_at?->isFuture()
                    || $this->availability->hasRoom($store, CarbonImmutable::instance($appointment->starts_at), (int) $appointment->duration_minutes, $appointment->id, $appointment->barber_id));

            if ($revivable) {
                $appointment->update($paid + ['status' => Appointment::CONFIRMED, 'cancelled_at' => null, 'cancel_reason' => null]);
            } else {
                $appointment->update($paid + [
                    'status' => Appointment::CANCELLED,
                    'cancelled_at' => $appointment->cancelled_at ?? now(),
                    'notes' => trim(($appointment->notes ? $appointment->notes . "\n" : '') . 'Anticipo recibido después de que se liberó el turno: reprograma la cita o devuelve el anticipo.'),
                ]);
            }

            return $appointment->fresh();
        });
    }

    /**
     * The customer says they paid by Yape/Plin/transfer. The slot stays held until the barber checks
     * the payment (or rejects it); the operation number helps find it in their app.
     *
     * Paying by Yape means leaving the page for the bank's app, which can take longer than the hold.
     * A report that comes after the hold ran out is still taken while the slot is free (it is held
     * again for the barber to check). If someone else took it meanwhile, the operation number is
     * kept on the booking for the barber to refund or reschedule, and the customer is told so.
     */
    public function reportManual(Appointment $appointment, string $method, string $reference): Appointment
    {
        $store = $appointment->store;
        if (!$appointment->awaitingDeposit() && !$this->lateReportable($appointment)) {
            throw new BookingException('Esta cita no tiene un anticipo pendiente.');
        }
        $label = collect($this->manualMethods($store))->firstWhere('method', $method)['label'] ?? null;
        if (!$label) {
            throw new BookingException('Ese medio de pago no está disponible.');
        }
        $reference = Str::limit(trim($reference), 80, '');
        $reported = [
            'deposit_method'      => $method,
            'deposit_reference'   => $reference,
            'deposit_reported_at' => now(),
            'hold_expires_at'     => $appointment->ends_at,
        ];

        $held = DB::transaction(function () use ($appointment, $reported, $label, $reference) {
            $store = Store::whereKey($appointment->store_id)->lockForUpdate()->firstOrFail();
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($locked->awaitingDeposit() && (!$locked->hold_expires_at || $locked->hold_expires_at->isFuture())) {
                $locked->update($reported);

                return true;
            }
            if (!$this->lateReportable($locked)) {
                throw new BookingException('Esta cita no tiene un anticipo pendiente.');
            }
            $free = $this->availability->hasRoom($store, CarbonImmutable::instance($locked->starts_at), (int) $locked->duration_minutes, $locked->id, $locked->barber_id);
            if ($free) {
                $locked->update($reported + ['status' => Appointment::PENDING_PAYMENT, 'cancelled_at' => null, 'cancel_reason' => null]);

                return true;
            }
            // Taken meanwhile: the money must not get lost. The barber sees it on the booking.
            $locked->update([
                'status'            => Appointment::CANCELLED,
                'deposit_method'    => $reported['deposit_method'],
                'deposit_reference' => $reference,
                'notes'             => trim(($locked->notes ? $locked->notes . "\n" : '') . "El cliente avisó un pago por {$label} (operación {$reference}) después de que se liberó el turno, y el horario ya estaba tomado: devuélvele el anticipo o reprograma la cita."),
            ]);

            return false;
        });

        if (!$held) {
            throw new BookingException('Recibimos tu número de operación, pero ese horario ya lo tomó otra persona. La barbería ya lo tiene anotado y te escribirá para reprogramar tu cita o devolverte el anticipo.');
        }

        return $appointment->fresh();
    }

    /**
     * Its hold ran out (or was released) before the deposit was reported, the appointment has not
     * started and it was not cancelled for any other reason: a Yape/Plin report can still save it.
     */
    public function lateReportable(Appointment $appointment): bool
    {
        if ($appointment->deposit_paid_at || !$appointment->starts_at?->isFuture() || (float) $appointment->deposit_amount <= 0) {
            return false;
        }
        if ($appointment->status === Appointment::PENDING_PAYMENT) {
            return !$appointment->deposit_reported_at && $appointment->hold_expires_at?->isPast();
        }

        return $appointment->status === Appointment::CANCELLED && $appointment->cancel_reason === self::RELEASED_REASON;
    }

    /** The barber did not find the reported payment: the slot is released. */
    public function rejectReported(Appointment $appointment): Appointment
    {
        $appointment->update([
            'status' => Appointment::CANCELLED, 'cancelled_at' => now(),
            'cancel_reason' => 'No se encontró el pago del anticipo.', 'hold_expires_at' => null,
        ]);

        return $appointment;
    }

    /** Cancels online bookings whose deposit was not paid in time; their slots are already free. */
    public function releaseExpired(): int
    {
        return Appointment::where('status', Appointment::PENDING_PAYMENT)
            ->whereNull('deposit_paid_at')->whereNull('deposit_reported_at')
            ->where('hold_expires_at', '<=', now())
            ->update([
                'status' => Appointment::CANCELLED, 'cancelled_at' => now(),
                'cancel_reason' => self::RELEASED_REASON, 'updated_at' => now(),
            ]);
    }

    /**
     * Keeps the customer's screenshot of the payment next to the operation number, on the private
     * disk (it shows their name and phone): the barbershop opens it through proofUrl().
     */
    public function attachProof(Appointment $appointment, \Illuminate\Http\UploadedFile $file): void
    {
        $path = \App\Services\Media\ImageOptimizer::store($file, "barberia/comprobantes/{$appointment->store_id}", 'local', 1600);
        $previous = $appointment->deposit_proof_path;
        $appointment->forceFill(['deposit_proof_path' => $path])->save();
        if ($previous && $previous !== $path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($previous);
        }
    }

    /** Short-lived link to the payment screenshot, for the barbershop (panel and app). */
    public static function proofUrl(Appointment $appointment): ?string
    {
        if (!BarbershopSchema::proofReady() || !$appointment->deposit_proof_path) {
            return null;
        }

        return \Illuminate\Support\Facades\URL::temporarySignedRoute('barbershop.deposit-proof', now()->addMinutes(30), ['cita' => $appointment->id]);
    }
}
