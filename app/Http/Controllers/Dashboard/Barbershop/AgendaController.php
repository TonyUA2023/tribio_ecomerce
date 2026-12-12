<?php

namespace App\Http\Controllers\Dashboard\Barbershop;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\Contact;
use App\Models\Store;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\BookingException;
use App\Services\Barbershop\Club;
use App\Services\Barbershop\DepositPayments;
use App\Services\Crm\ContactResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * The barber's day: who comes when, deposits to check, and the buttons to move each appointment
 * along (llegó → terminado y cobrado, no vino, cancelar). Appointments for walk-ins and people who
 * book in person or by phone are created here too.
 */
class AgendaController extends Controller
{
    /** How the barber can be paid at the shop. */
    public const METHODS = ['efectivo' => 'Efectivo', 'yape' => 'Yape', 'plin' => 'Plin', 'tarjeta' => 'Tarjeta', 'transferencia' => 'Transferencia'];

    public function __construct(private Booking $booking, private DepositPayments $deposits, private Availability $availability)
    {
    }

    private function shop(): Store
    {
        return Auth::user()->currentStore();
    }

    public function index(Request $request)
    {
        return view('dashboard.barberia.agenda.index', $this->dayData($request));
    }

    /** Everything about one day of the agenda (the web screen and the mobile app read the same data). */
    public function dayData(Request $request): array
    {
        $store = $this->shop();
        $day = $this->day($request->query('fecha'));
        $tz = Availability::tz();
        $appTz = config('app.timezone');
        $from = $day->setTimezone($appTz);
        $to = $day->addDay()->setTimezone($appTz);

        $team = $store->bookingTeam();
        // "Su agenda": one barber's day (appointments from before the team count as the first barber's).
        $barber = $team->firstWhere('id', $request->integer('barbero'));
        $whose = fn (Appointment $a) => (int) ($a->barber_id ?? $team->first()?->id);

        $appointments = $store->appointments()->with($team->isNotEmpty() ? ['contact', 'barber'] : ['contact'])
            ->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->orderBy('starts_at')->get()
            // Unpaid online holds that already ran out are noise: the slot is free again.
            ->reject(fn (Appointment $a) => $a->status === Appointment::PENDING_PAYMENT && !$a->deposit_reported_at
                && $a->hold_expires_at && $a->hold_expires_at->isPast());
        $dayAll = $appointments;
        if ($barber) {
            $appointments = $appointments->filter(fn (Appointment $a) => $whose($a) === $barber->id)->values();
        }

        $toVerify = $store->appointments()->where('status', Appointment::PENDING_PAYMENT)
            ->whereNull('deposit_paid_at')->whereNotNull('deposit_reported_at')
            ->orderBy('starts_at')->get();

        $todayFrom = Availability::now()->startOfDay()->setTimezone($appTz);
        $todayTo = Availability::now()->startOfDay()->addDay()->setTimezone($appTz);
        $mine = fn () => $store->appointments()->when($barber, fn ($q) => $q->where('barber_id', $barber->id));
        $collected = (float) $mine()->whereBetween('deposit_paid_at', [$todayFrom, $todayTo])->sum('deposit_amount')
            + (float) $mine()->whereBetween('balance_paid_at', [$todayFrom, $todayTo])
                ->selectRaw('COALESCE(SUM(price - CASE WHEN deposit_paid_at IS NULL THEN 0 ELSE deposit_amount END), 0) as total')->value('total');

        $active = $appointments->whereNotIn('status', [Appointment::CANCELLED, Appointment::NO_SHOW]);
        $club = app(Club::class);
        $members = $club->enabled($store)
            ? $store->barberMemberships()->where('status', \App\Models\BarberMembership::ACTIVE)
                ->whereIn('contact_id', $appointments->pluck('contact_id')->filter())->get()->keyBy('contact_id')
            : collect();

        $store->load('barberHours');
        if ($team->isEmpty()) {
            $windows = $this->availability->windows($store, $day);
            $workWindows = $windows;
        } else {
            // Each barber's hours: the day is as long as the team works, and every chair-hour counts.
            $perBarber = ($barber ? collect([$barber]) : $team)->mapWithKeys(fn ($b) => [$b->id => $this->availability->windows($store, $day, null, $b)]);
            $workWindows = $perBarber->flatten(1)->all();
            $windows = $this->availability->merge($workWindows);
        }

        return [
            'store'        => $store,
            'day'          => $day,
            'isToday'      => $day->isSameDay(Availability::now()),
            'appointments' => $appointments,
            'toVerify'     => $toVerify,
            'services'     => $store->barberServices()->get(),
            'methods'      => self::METHODS,
            'tz'           => $tz,
            'stats'        => [
                'count'     => $active->count(),
                'done'      => $appointments->where('status', Appointment::COMPLETED)->count(),
                'pending'   => $active->whereIn('status', [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT, Appointment::IN_SERVICE])->count(),
                'collected' => round($collected, 2),
                'expected'  => round((float) $active->sum('price'), 2),
            ],
            'occupancy'    => $this->occupancy($active, $workWindows),
            'next'         => $this->nextUp($active),
            'byService'    => $active->groupBy('service_name')
                ->map(fn ($group, $name) => ['name' => $name, 'count' => $group->count(), 'total' => (float) $group->sum('price')])
                ->sortByDesc('count')->values(),
            'bySource'     => $active->countBy('source'),
            'windows'      => $windows,
            'members'      => $members,
            'clubTarget'   => $club->settings($store)['stamps'],
            'setup'        => $this->setup($store),
            'team'         => $team,
            'barber'       => $barber,
            'byBarber'     => $team->count() > 1 ? $team->map(function ($b) use ($dayAll, $whose) {
                $theirs = $dayAll->filter(fn (Appointment $a) => $whose($a) === $b->id && !in_array($a->status, [Appointment::CANCELLED, Appointment::NO_SHOW], true));

                return ['barber' => $b, 'count' => $theirs->count(), 'done' => $theirs->where('status', Appointment::COMPLETED)->count(), 'total' => (float) $theirs->sum('price')];
            })->values() : collect(),
        ];
    }

    /** New appointment made by the barber: walk-in, in person for another day, or by phone. */
    public function store(Request $request): RedirectResponse
    {
        $store = $this->shop();
        $data = $request->validate([
            'service_id'     => ['required', Rule::exists('barber_services', 'id')->where('store_id', $store->id)],
            'date'           => 'required|date_format:Y-m-d',
            'time'           => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'contact_id'     => ['nullable', Rule::exists('contacts', 'id')->where('store_id', $store->id)],
            'name'           => 'required_without:contact_id|nullable|string|max:80',
            'phone'          => ['nullable', 'regex:/^9\d{8}$/'],
            'source'         => 'required|in:local,phone',
            'deposit'        => 'required|in:waived,paid',
            'deposit_method' => ['nullable', Rule::in(array_keys(self::METHODS))],
            'overbook'       => 'nullable|boolean',
            'notes'          => 'nullable|string|max:300',
            'barber_id'      => ['nullable', 'integer', Rule::in($store->bookingTeam()->pluck('id')->all())],
        ], ['phone.regex' => 'El celular debe tener 9 dígitos y empezar con 9.'], [
            'service_id' => 'servicio', 'date' => 'fecha', 'time' => 'hora', 'name' => 'nombre', 'phone' => 'celular',
        ]);

        $contact = !empty($data['contact_id']) ? Contact::where('store_id', $store->id)->find($data['contact_id']) : null;
        $phone = $data['phone'] ?? null;
        $customer = [
            'name'       => $contact?->name ?? $data['name'],
            'phone'      => $phone ? '+51' . $phone : ($contact?->phone ? '+' . ltrim($contact->phone, '+') : null),
            'contact_id' => $contact?->id,
            'notify'     => $request->boolean('notify'),
        ];

        try {
            $appointment = $this->booking->bookAtShop(
                $store, BarberService::findOrFail($data['service_id']), Availability::at($data['date'], $data['time']), $customer, Auth::user(),
                $data['source'], $data['deposit'], $data['deposit_method'] ?? null, $request->boolean('overbook'), $data['notes'] ?? null,
                !empty($data['barber_id']) ? (int) $data['barber_id'] : null,
            );
        } catch (BookingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $with = $appointment->barber_id ? ' con ' . $appointment->barber?->name : '';

        return redirect()->route('dashboard.barberia.agenda.index', ['fecha' => $data['date']])
            ->with('success', "Cita agendada: {$appointment->customer_name} · {$appointment->service_name} a las {$data['time']}{$with}.");
    }

    /** Moves an appointment along. */
    public function update(Request $request, Appointment $cita): RedirectResponse
    {
        $store = $this->shop();
        abort_if((int) $cita->store_id !== (int) $store->id, 403);
        $data = $request->validate([
            'action' => 'required|in:arrived,complete,no_show,cancel,confirm_deposit,reject_deposit,deposit_paid,reassign',
            'barber_id' => ['required_if:action,reassign', 'nullable', 'integer', Rule::in($store->bookingTeam()->pluck('id')->all())],
            'method' => ['nullable', Rule::in(array_keys(self::METHODS))],
            'reason' => 'nullable|string|max:150',
            'reward' => 'nullable|boolean',
        ]);

        $message = match ($data['action']) {
            'arrived' => $this->transition($cita, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT], ['status' => Appointment::IN_SERVICE, 'hold_expires_at' => null], 'En atención.'),
            'complete' => $this->complete($cita, $data['method'] ?? 'efectivo', $request->boolean('reward')),
            'no_show' => $this->transition($cita, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT], ['status' => Appointment::NO_SHOW, 'hold_expires_at' => null], 'Marcada como "no asistió".'),
            'cancel' => $this->transition($cita, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT, Appointment::IN_SERVICE], [
                'status' => Appointment::CANCELLED, 'cancelled_at' => now(), 'hold_expires_at' => null,
                'cancel_reason' => ($data['reason'] ?? null) ?: 'Cancelada por la barbería.',
            ], 'Cita cancelada. El horario quedó libre.'),
            'confirm_deposit', 'deposit_paid' => $this->confirmDeposit($cita, $data['action'] === 'deposit_paid' ? ($data['method'] ?? 'efectivo') : null),
            'reassign' => $this->reassign($store, $cita, (int) $data['barber_id'], $request->boolean('overbook')),
            'reject_deposit' => $cita->depositReported()
                ? tap('Pago rechazado. La reserva se canceló y el horario quedó libre.', fn () => $this->deposits->rejectReported($cita))
                : null,
        };

        return $message ? back()->with('success', $message) : back()->with('error', 'Esa acción ya no aplica a esta cita.');
    }

    /** Free start times for the "Nueva cita" form (no online notice; the barber knows best). */
    public function slots(Request $request): JsonResponse
    {
        $store = $this->shop()->load('barberHours');
        $request->validate(['servicio' => 'required|integer', 'fecha' => 'required|date_format:Y-m-d']);
        $service = BarberService::where('store_id', $store->id)->findOrFail($request->integer('servicio'));
        $day = Availability::day($request->query('fecha'));
        $barberId = $store->bookingTeam()->contains('id', $request->integer('barbero')) ? $request->integer('barbero') : null;
        $slots = $this->availability->slots($store, $service, $day, false, null, $barberId);
        // Today, times already gone are no use (the "Atender ahora" button covers a walk-in).
        if ($day->isSameDay(Availability::now())) {
            $cutoff = Availability::now()->subMinutes(10)->format('H:i');
            $slots = array_values(array_filter($slots, fn ($t) => $t >= $cutoff));
        }

        return response()->json(['slots' => $slots]);
    }

    /** Customer search for the "Nueva cita" form. */
    public function customers(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q'));
        if (mb_strlen($term) < 2) {
            return response()->json(['customers' => []]);
        }

        $contacts = $this->shop()->contacts()->search($term)->withCount(['appointments as visits' => fn ($q) => $q->where('status', Appointment::COMPLETED)])
            ->orderByDesc('updated_at')->limit(8)->get();

        return response()->json(['customers' => $contacts->map(fn (Contact $c) => [
            'id'     => $c->id,
            'name'   => $c->name,
            'phone'  => $c->phone_display,
            'local'  => preg_replace('/^51(?=9\d{8}$)/', '', (string) $c->phone),
            'visits' => $c->visits,
        ])]);
    }

    /** Hands an appointment to another barber, if they are free then (or as a sobreturno). */
    private function reassign(Store $store, Appointment $cita, int $barberId, bool $overbook): ?string
    {
        if (!in_array($cita->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT, Appointment::IN_SERVICE], true)) {
            return null;
        }
        $to = $store->bookingTeam()->firstWhere('id', $barberId);
        $free = $this->availability->barberWithRoom($store, CarbonImmutable::instance($cita->starts_at), (int) $cita->duration_minutes, $cita->id, $barberId);
        if (!$free && !$overbook) {
            throw \Illuminate\Validation\ValidationException::withMessages(['barber_id' => "{$to->name} ya tiene una cita a esa hora."]);
        }
        $cita->update(['barber_id' => $to->id]);

        return "Listo: {$cita->customer_name} ahora se atiende con {$to->name}.";
    }

    /**
     * How full the day is: minutes booked against the minutes the shop is open, so the barber
     * sees at a glance whether there is room for walk-ins.
     *
     * @param  \Illuminate\Support\Collection<int, Appointment>  $active
     * @param  array<int, array{0: \Carbon\CarbonInterface, 1: \Carbon\CarbonInterface}>  $windows
     * @return array{booked: int, open: int, percent: int}
     */
    private function occupancy($active, array $windows): array
    {
        $open = (int) collect($windows)->sum(fn ($w) => max(0, $w[0]->diffInMinutes($w[1])));
        $booked = (int) $active->sum(fn (Appointment $a) => max(0, $a->starts_at->diffInMinutes($a->ends_at)));

        return ['booked' => $booked, 'open' => $open, 'percent' => $open > 0 ? (int) min(100, round($booked / $open * 100)) : 0];
    }

    /** Who is in the chair now and who comes next (null when the day is over). */
    private function nextUp($active): array
    {
        $now = now();
        $waiting = [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT];

        return [
            'chair' => $active->firstWhere('status', Appointment::IN_SERVICE),
            'next'  => $active->first(fn (Appointment $a) => in_array($a->status, $waiting, true) && $a->ends_at->gt($now)),
        ];
    }

    /** First steps of a new barbershop; the card disappears once every step is done. */
    private function setup(\App\Models\Store $store): array
    {
        $wa = app(\App\Services\Whatsapp\WhatsappSchema::class);
        $steps = [
            ['done' => $store->barberServices()->where('is_active', true)->exists(), 'text' => 'Agrega tus servicios con precio y duración', 'url' => route('dashboard.barberia.servicios.index')],
            ['done' => $store->barberHours()->exists(), 'text' => 'Define tu horario de atención', 'url' => route('dashboard.barberia.horario.edit')],
            ['done' => $this->deposits->canCollect($store), 'text' => 'Elige cómo cobrar el anticipo (Yape, Plin o Mercado Pago)', 'url' => route('dashboard.gateway.edit')],
            ['done' => $wa->ready() && (bool) $store->whatsappConnection()->first()?->isConnected(), 'text' => 'Conecta tu WhatsApp para avisar a tus clientes (opcional)', 'url' => \Illuminate\Support\Facades\Route::has('dashboard.whatsapp.connection.edit') ? route('dashboard.whatsapp.connection.edit') : null],
        ];

        return collect($steps)->every('done') ? [] : $steps;
    }

    /** Finished: charges what is left (or uses a club free cut) and adds the club stamp. */
    private function complete(Appointment $cita, string $method, bool $useReward): ?string
    {
        if (!in_array($cita->status, [Appointment::CONFIRMED, Appointment::IN_SERVICE, Appointment::PENDING_PAYMENT], true)) {
            return null;
        }
        $club = app(Club::class);
        $free = $useReward && $club->redeem($cita);
        $balance = $cita->fresh()->balance();
        $cita->update([
            'status' => Appointment::COMPLETED, 'hold_expires_at' => null,
            'balance_paid_at' => $balance > 0 ? now() : null,
            'balance_method' => $balance > 0 ? $method : null,
        ]);
        $membership = $club->recordVisit($cita->fresh());

        $message = $free ? 'Servicio terminado: corte gratis del club canjeado.'
            : ($balance > 0 ? 'Servicio terminado y cobrado: S/ ' . number_format($balance, 2) . '.' : 'Servicio terminado.');
        if ($membership?->isActive() && !$free) {
            $target = $club->settings($cita->store)['stamps'];
            $message .= $membership->source === 'auto' && $membership->joined_at?->isToday() && $membership->stamps <= 1 && $membership->rewards === 0
                ? ' ¡Entró al club por frecuencia!'
                : " Club: {$membership->stamps}/{$target} sellos" . ($membership->rewards ? " · {$membership->rewards} corte(s) gratis disponible(s)." : '.');
        }

        return $message;
    }

    private function transition(Appointment $cita, array $from, array $changes, string $message): ?string
    {
        if (!in_array($cita->status, $from, true)) {
            return null;
        }
        $cita->update($changes);

        return $message;
    }

    private function confirmDeposit(Appointment $cita, ?string $method): ?string
    {
        if (!$cita->awaitingDeposit() && $cita->status !== Appointment::CANCELLED) {
            return null;
        }
        if ($method === null && !$cita->depositReported()) {
            return null;
        }
        $done = $this->deposits->markPaid($cita, $method ?? $cita->deposit_method ?? 'yape');

        return $done->status === Appointment::CONFIRMED
            ? 'Anticipo confirmado. La cita quedó confirmada.'
            : 'Anticipo registrado, pero el horario ya estaba ocupado: reprograma la cita o devuelve el anticipo.';
    }

    private function day(?string $date): CarbonImmutable
    {
        if ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            try {
                return Availability::day($date);
            } catch (\Throwable) {
            }
        }

        return Availability::now()->startOfDay();
    }
}
