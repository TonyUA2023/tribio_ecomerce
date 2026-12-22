<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\BarberPromotion;
use App\Models\BarberService;
use App\Models\PendingCheckout;
use App\Models\Store;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\BarberReviews;
use App\Services\Barbershop\Club;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\BookingException;
use App\Services\Barbershop\DepositPayments;
use App\Services\Payments\MercadoPagoPayments;
use App\Services\Storefront\StorefrontStoreResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Public booking API of a barbershop page: free days and hours for a service, and taking a slot.
 * Booking needs a Tribio Pass with terms accepted and a mobile number (asked once, never per booking).
 */
class BarberBookingController extends Controller
{
    public function __construct(private Availability $availability, private Booking $booking, private DepositPayments $deposits)
    {
    }

    /** GET …/reservas/dias?servicio=ID */
    public function days(Request $request, ?string $slug = null): JsonResponse
    {
        [$store, $service] = $this->resolve($request, $slug);

        return response()->json(['days' => $this->availability->days($store, $service, 14, $this->barberId($request))]);
    }

    /** GET …/reservas/horarios?servicio=ID&fecha=YYYY-MM-DD */
    public function slots(Request $request, ?string $slug = null): JsonResponse
    {
        [$store, $service] = $this->resolve($request, $slug);
        $request->validate(['fecha' => 'required|date_format:Y-m-d']);

        return response()->json([
            'date'  => $request->query('fecha'),
            'slots' => $this->availability->slots($store, $service, Availability::day($request->query('fecha')), true, null, $this->barberId($request)),
        ]);
    }

    /** POST …/reservas  {servicio, fecha, hora} */
    public function store(Request $request, ?string $slug = null): JsonResponse
    {
        [$store, $service] = $this->resolve($request, $slug);
        $data = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'hora'  => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'promo' => 'nullable|integer',
            'whatsapp' => 'nullable|boolean',
        ]);

        $user = $request->user();
        if (!$user || !$user->canUseCustomerPortal()) {
            return response()->json(['message' => 'Inicia sesión con tu Tribio Pass para reservar.', 'code' => 'login'], 401);
        }
        if (!$user->hasCompleteProfile()) {
            return response()->json(['message' => 'Completa tu Tribio Pass (celular y términos) para reservar.', 'code' => 'profile'], 409);
        }
        // A returning customer who never accepted WhatsApp notices can say yes here, ticking it themselves
        // (never pre-ticked): the confirmation and one reminder of their appointments. They can withdraw it
        // from their Tribio Pass whenever they want.
        if ($request->boolean('whatsapp') && \App\Models\User::consentReady() && !$user->whatsapp_opt_in_at) {
            $user->forceFill(['whatsapp_opt_in_at' => now()])->save();
        }

        try {
            $promotion = !empty($data['promo']) ? BarberPromotion::where('store_id', $store->id)->find($data['promo']) : null;
            if (!empty($data['promo']) && !$promotion) {
                throw new BookingException('Esa promoción ya no está vigente. Puedes reservar con el precio normal.');
            }
            $appointment = $this->booking->bookOnline($store, $service, $data['fecha'], $data['hora'], $user, $promotion, $this->barberId($request));
        } catch (BookingException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'slot'], 422);
        }
        // The barber hears about it at once, also while the deposit is pending.
        app(\App\Services\Barbershop\OwnerAlerts::class)->send($appointment);

        return response()->json(['appointment' => $this->present($appointment), 'payment' => $this->deposits->options($store)], 201);
    }

    /** GET …/reservas/{cita} — only the customer who booked it. */
    public function show(Request $request, string $slug, string $cita): JsonResponse
    {
        [$store, $appointment] = $this->own($request, $slug, $cita);

        return response()->json(['appointment' => $this->present($appointment), 'payment' => $this->deposits->options($store)]);
    }

    /** POST …/reservas/{cita}/pagar — sends the customer to Mercado Pago for the deposit. */
    public function pay(Request $request, string $slug, string $cita): JsonResponse
    {
        [$store, $appointment] = $this->own($request, $slug, $cita);

        try {
            $url = $this->deposits->startMercadoPago($appointment, route('store.booking.return', [$store->slug, 'REFERENCE', 'TOKEN']));
        } catch (BookingException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Mercado Pago: no se pudo iniciar el pago del anticipo.', ['store_id' => $store->id, 'appointment_id' => $appointment->id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'No pudimos abrir Mercado Pago. Intenta de nuevo o paga con otro medio.'], 503);
        }

        return response()->json(['redirect' => $url]);
    }

    /**
     * POST …/reservas/{cita}/pago-manual {metodo, operacion, captura?} — "ya pagué por Yape/Plin/transferencia".
     * The operation number is required; the screenshot of the payment is optional.
     */
    public function report(Request $request, string $slug, string $cita): JsonResponse
    {
        [$store, $appointment] = $this->own($request, $slug, $cita);
        $data = $request->validate([
            'metodo'    => 'required|string|max:20',
            'operacion' => ['required', 'string', 'min:4', 'max:40', 'regex:/^[A-Za-z0-9\- ]+$/'],
            'captura'   => 'nullable|file|image|mimes:jpg,jpeg,png,webp,heic,heif|max:8192',
        ], [], ['operacion' => 'número de operación', 'captura' => 'captura del pago']);

        try {
            $appointment = $this->deposits->reportManual($appointment, $data['metodo'], $data['operacion']);
        } catch (BookingException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($request->hasFile('captura') && \App\Services\Barbershop\BarbershopSchema::proofReady()) {
            $this->deposits->attachProof($appointment, $request->file('captura'));
        }
        // Waiting for the barber's "Sí llegó": tell them, the customer's confirmation depends on it.
        if ($appointment->status === \App\Models\Appointment::PENDING_PAYMENT && $appointment->deposit_reported_at) {
            app(\App\Services\Barbershop\OwnerAlerts::class)->send($appointment, \App\Mail\AppointmentBookedStore::PAYMENT_REPORTED);
        }

        return response()->json(['appointment' => $this->present($appointment)]);
    }

    /** POST …/reservas/{cita}/resena {estrellas, comentario} — after an attended appointment. */
    public function review(Request $request, string $slug, string $cita): JsonResponse
    {
        [, $appointment] = $this->own($request, $slug, $cita);
        $data = $request->validate(['estrellas' => 'required|integer|min:1|max:5', 'comentario' => 'nullable|string|max:1000']);

        try {
            app(BarberReviews::class)->submit($request->user(), $appointment, (int) $data['estrellas'], $data['comentario'] ?? null);
        } catch (BookingException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => '¡Gracias por tu reseña!'], 201);
    }

    /** POST …/club — the customer asks to join the loyalty club; the barber accepts it. */
    public function joinClub(Request $request, string $slug): JsonResponse
    {
        $store = $this->storeFor($request, $slug);
        $user = $request->user();
        if (!$user || !$user->canUseCustomerPortal()) {
            return response()->json(['message' => 'Inicia sesión con tu Tribio Pass para unirte.', 'code' => 'login'], 401);
        }
        if (!$user->hasCompleteProfile()) {
            return response()->json(['message' => 'Completa tu Tribio Pass (celular y términos) para unirte.', 'code' => 'profile'], 409);
        }
        $club = app(Club::class);
        abort_unless($club->enabled($store), 404);
        $club->request($store, $user);

        return response()->json(['club' => $club->publicCard($store, $user)]);
    }

    /**
     * Mercado Pago's back_url. The query string only says which payment to ask about: the deposit is
     * credited after Mercado Pago's API confirms it (or by the webhook), never from the URL alone.
     */
    public function paymentReturn(Request $request, string $slug, string $reference, string $token): RedirectResponse
    {
        $store = app(StorefrontStoreResolver::class)->resolve($slug);
        $pending = PendingCheckout::where('store_id', $store->id)->where('reference', $reference)->firstOrFail();
        abort_unless($pending->isAppointmentDeposit() && hash_equals((string) ($pending->gateway_meta['return_token'] ?? ''), $token), 404);

        $paymentId = $request->query('payment_id') ?? $request->query('collection_id');
        if (!$pending->isSettled() && $paymentId) {
            $payment = app(MercadoPagoPayments::class)->verifiedPayment($store, (string) $paymentId, $reference);
            if ($payment) {
                $this->deposits->settleMercadoPago($pending, $payment);
            }
        }

        $reported = $request->query('collection_status') ?? $request->query('status');
        $state = match (true) {
            $pending->fresh()->isSettled() => 'pagado',
            in_array($reported, ['rejected', 'cancelled'], true) => 'rechazado',
            in_array($reported, ['approved', 'pending', 'in_process'], true) => 'verificando',
            default => 'sin-pago',
        };

        return redirect()->to(route('store.show', $store->slug) . '?reserva=' . (int) $pending->payload['deposit_for_appointment_id'] . '&pago=' . $state);
    }

    /** What the customer sees about their own booking. */
    private function present(Appointment $a): array
    {
        $start = $a->starts_at->copy()->setTimezone(Availability::tz());

        return [
            'id'              => $a->id,
            'status'          => $a->status,
            'status_label'    => $a->statusLabel(),
            'service'         => $a->service_name,
            'service_id'      => $a->barber_service_id,
            'barber'          => $a->barber_id ? $a->barber?->name : null,
            'date'            => $start->format('Y-m-d'),
            'time'            => $start->format('H:i'),
            'price'           => (float) $a->price,
            'deposit'         => (float) $a->deposit_amount,
            'deposit_paid'    => $a->deposit_paid_at !== null,
            'deposit_reported'=> $a->depositReported(),
            'hold_expires_at' => $a->awaitingDeposit() && !$a->depositReported() ? $a->hold_expires_at?->toIso8601String() : null,
            // The hold ran out but a Yape/Plin already sent can still be reported (kept if the slot is free).
            'late_report'     => $this->deposits->lateReportable($a),
            // Whether the WhatsApp confirmation and reminder will reach them.
            'whatsapp'        => (bool) $a->notify_whatsapp,
        ];
    }

    /** @return array{0: Store, 1: Appointment} */
    private function own(Request $request, string $slug, string $cita): array
    {
        // On a custom domain $slug is the domain itself, which the resolver also accepts.
        $store = $this->storeFor($request, $slug);
        $user = $request->user();
        abort_unless($user, 401);
        $appointment = Appointment::where('store_id', $store->id)->where('user_id', $user->id)->findOrFail((int) $cita);

        return [$store, $appointment];
    }

    private function storeFor(Request $request, ?string $slug): Store
    {
        $store = app(StorefrontStoreResolver::class)->resolve($slug ?? (string) $request->route('custom_domain'));
        abort_unless($store->isBarbershop(), 404);

        return $store;
    }

    /** ?barbero=ID — the barber the customer picked; empty = "Cualquiera". */
    private function barberId(Request $request): ?int
    {
        $id = (int) $request->input('barbero', $request->query('barbero'));

        return $id > 0 ? $id : null;
    }

    /** @return array{0: Store, 1: BarberService} */
    private function resolve(Request $request, ?string $slug): array
    {
        $store = $this->storeFor($request, $slug);

        $service = BarberService::where('store_id', $store->id)->active()
            ->findOrFail((int) $request->input('servicio', $request->query('servicio')));
        $store->load('barberHours');

        return [$store, $service];
    }
}
