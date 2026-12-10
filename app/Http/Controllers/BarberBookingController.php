<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\Store;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\BookingException;
use App\Services\Storefront\StorefrontStoreResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public booking API of a barbershop page: free days and hours for a service, and taking a slot.
 * Booking needs a Tribio Pass with terms accepted and a mobile number (asked once, never per booking).
 */
class BarberBookingController extends Controller
{
    public function __construct(private Availability $availability, private Booking $booking)
    {
    }

    /** GET …/reservas/dias?servicio=ID */
    public function days(Request $request, ?string $slug = null): JsonResponse
    {
        [$store, $service] = $this->resolve($request, $slug);

        return response()->json(['days' => $this->availability->days($store, $service, 14)]);
    }

    /** GET …/reservas/horarios?servicio=ID&fecha=YYYY-MM-DD */
    public function slots(Request $request, ?string $slug = null): JsonResponse
    {
        [$store, $service] = $this->resolve($request, $slug);
        $request->validate(['fecha' => 'required|date_format:Y-m-d']);

        return response()->json([
            'date'  => $request->query('fecha'),
            'slots' => $this->availability->slots($store, $service, Availability::day($request->query('fecha'))),
        ]);
    }

    /** POST …/reservas  {servicio, fecha, hora} */
    public function store(Request $request, ?string $slug = null): JsonResponse
    {
        [$store, $service] = $this->resolve($request, $slug);
        $data = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'hora'  => ['required', 'regex:/^\d{2}:\d{2}$/'],
        ]);

        $user = $request->user();
        if (!$user || !$user->canUseCustomerPortal()) {
            return response()->json(['message' => 'Inicia sesión con tu Tribio Pass para reservar.', 'code' => 'login'], 401);
        }
        if (!$user->hasCompleteProfile()) {
            return response()->json(['message' => 'Completa tu Tribio Pass (celular y términos) para reservar.', 'code' => 'profile'], 409);
        }

        try {
            $appointment = $this->booking->bookOnline($store, $service, $data['fecha'], $data['hora'], $user);
        } catch (BookingException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'slot'], 422);
        }

        return response()->json(['appointment' => $this->present($appointment)], 201);
    }

    /** What the customer sees right after booking. */
    private function present(Appointment $a): array
    {
        $start = $a->starts_at->copy()->setTimezone(Availability::tz());

        return [
            'id'              => $a->id,
            'status'          => $a->status,
            'status_label'    => $a->statusLabel(),
            'service'         => $a->service_name,
            'date'            => $start->format('Y-m-d'),
            'time'            => $start->format('H:i'),
            'price'           => (float) $a->price,
            'deposit'         => (float) $a->deposit_amount,
            'hold_expires_at' => $a->hold_expires_at?->toIso8601String(),
        ];
    }

    /** @return array{0: Store, 1: BarberService} */
    private function resolve(Request $request, ?string $slug): array
    {
        $store = app(StorefrontStoreResolver::class)->resolve($slug ?? (string) $request->route('custom_domain'));
        abort_unless($store->isBarbershop(), 404);

        $service = BarberService::where('store_id', $store->id)->active()
            ->findOrFail((int) $request->input('servicio', $request->query('servicio')));
        $store->load('barberHours');

        return [$store, $service];
    }
}
