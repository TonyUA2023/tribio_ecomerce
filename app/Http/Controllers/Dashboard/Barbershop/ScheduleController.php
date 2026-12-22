<?php

namespace App\Http\Controllers\Dashboard\Barbershop;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BarberHour;
use App\Models\BarberTimeBlock;
use App\Models\Store;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\BarbershopSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The barber's own schedule: weekly hours (up to two windows a day), time off / extra hours
 * (one-off or every week) and the online booking rules.
 */
class ScheduleController extends Controller
{
    private function store(): Store
    {
        return Auth::user()->currentStore();
    }

    public function edit()
    {
        $store = $this->store();
        $team = $store->bookingTeam();
        $hours = $this->shopHours($store->barberHours())->get()->groupBy('weekday');
        $blocks = $store->barberTimeBlocks()->whereNull('staff_user_id')
            ->when(BarbershopSchema::barbersReady(), fn ($q) => $q->with('barber'))
            ->where(fn ($q) => $q->where('ends_at', '>=', now())->orWhere(fn ($w) => $w->where('weekly', true)
                ->where(fn ($u) => $u->whereNull('repeat_until')->orWhere('repeat_until', '>=', now()->toDateString()))))
            ->orderBy('starts_at')->get();

        return view('dashboard.barberia.horario.edit', [
            'store'    => $store,
            'hours'    => $hours,
            'blocks'   => $blocks,
            'team'     => $team,
            'settings' => collect(Store::BOOKING_DEFAULTS)->mapWithKeys(fn ($v, $k) => [$k => $store->bookingSetting($k)]),
            'today'    => Availability::now()->format('Y-m-d'),
            'notices'  => $this->notices($store),
        ]);
    }

    /** The three WhatsApp notices and whether each one can go out (number connected, template approved by Meta). */
    private function notices(Store $store): array
    {
        $schema = app(\App\Services\Whatsapp\WhatsappSchema::class);
        $connection = $schema->ready() ? $store->whatsappConnection()->first() : null;
        $templates = $connection && $schema->templatesReady()
            ? \App\Models\WhatsappTemplate::where('connection_id', $connection->id)->whereNotNull('source_key')->latest('id')->get()->unique('source_key')->keyBy('source_key')
            : collect();
        $linked = app(\App\Services\Barbershop\LinkedWhatsapp::class);
        $link = $linked->linkFor($store);
        $viaLink = (bool) $link?->isOpen();
        $reminder = \App\Services\Barbershop\AppointmentNotifier::reminderMinutes($store);
        $when = [
            \App\Services\Barbershop\AppointmentNotifier::BOOKED    => 'Apenas el cliente reserva, aunque falte el anticipo: le llega su cita (fecha, hora y servicio).',
            \App\Services\Barbershop\AppointmentNotifier::CONFIRMED => 'Apenas la cita queda confirmada (si hubo anticipo, cuando lo confirmas).',
            \App\Services\Barbershop\AppointmentNotifier::REMINDER  => $reminder > 0
                ? 'Uno solo: ' . mb_strtolower(\App\Services\Barbershop\AppointmentNotifier::REMINDER_OPTIONS[$reminder]) . ' de la cita.'
                : 'Apagado: no se envía recordatorio.',
            \App\Services\Barbershop\AppointmentNotifier::COME_BACK => 'Cuando pasan los días de "volver en" del servicio, si no reservó de nuevo. Solo a quien aceptó promociones.',
        ];
        $byLink = [\App\Services\Barbershop\AppointmentNotifier::BOOKED, \App\Services\Barbershop\AppointmentNotifier::CONFIRMED, \App\Services\Barbershop\AppointmentNotifier::REMINDER];

        return [
            'connected' => (bool) $connection?->isConnected(),
            'templates_ready' => $schema->templatesReady(),
            'items' => collect($when)->map(fn ($text, $key) => [
                'name'   => \App\Services\Crm\MessageTemplates::BARBERSHOP[$key]['name'],
                'when'   => $text,
                'status' => $key === \App\Services\Barbershop\AppointmentNotifier::REMINDER && $reminder === 0 ? 'OFF'
                    : ($viaLink && in_array($key, $byLink, true) ? 'LINKED' : ($templates[$key]->status ?? null)),
            ])->all(),
            'reminder' => $reminder,
            'reminder_options' => \App\Services\Barbershop\AppointmentNotifier::REMINDER_OPTIONS,
            'linked' => [
                'available' => $linked->available(),
                'owner'     => app(\App\Services\Team\TeamAccess::class)->roleIn(Auth::user(), $store) === 'owner',
                'status'    => $link?->status,
                'phone'     => $link?->phone,
                'error'     => $link?->last_error,
            ],
        ];
    }

    /** days[weekday] = {open: bool, windows: [{opens, closes}, …]} */
    public function updateHours(Request $request)
    {
        $store = $this->store();
        $rows = self::hoursFrom($request, $store);

        DB::transaction(function () use ($store, $rows) {
            // Only the shop's hours: a barber's own schedule is kept.
            $this->shopHours(BarberHour::where('store_id', $store->id))->delete();
            if ($rows) {
                BarberHour::insert($rows);
            }
        });

        return back()->with('success', 'Horario guardado. Tu página ya muestra los nuevos turnos.');
    }

    /**
     * Rows of a weekly schedule sent as days[weekday] = {open, windows: [{opens, closes}, …]}
     * (the shop's, or a barber's own when $barberId).
     */
    public static function hoursFrom(Request $request, Store $store, ?int $barberId = null): array
    {
        $request->validate([
            'days'                     => 'required|array',
            'days.*.windows'           => 'nullable|array|max:2',
            'days.*.windows.*.opens'   => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'days.*.windows.*.closes'  => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
        ]);

        $rows = [];
        foreach (array_keys(BarberHour::DAYS) as $weekday) {
            $day = $request->input("days.$weekday", []);
            if (empty($day['open'])) {
                continue;
            }
            $previousClose = null;
            foreach ((array) ($day['windows'] ?? []) as $window) {
                if (empty($window['opens']) && empty($window['closes'])) {
                    continue;
                }
                if (empty($window['opens']) || empty($window['closes']) || $window['closes'] <= $window['opens']) {
                    throw ValidationException::withMessages(["days.$weekday" => BarberHour::DAYS[$weekday] . ': la hora de cierre debe ser después de la de apertura.']);
                }
                if ($previousClose && $window['opens'] < $previousClose) {
                    throw ValidationException::withMessages(["days.$weekday" => BarberHour::DAYS[$weekday] . ': el segundo turno debe empezar después del primero.']);
                }
                $previousClose = $window['closes'];
                $rows[] = ['store_id' => $store->id, 'weekday' => $weekday, 'opens_at' => $window['opens'], 'closes_at' => $window['closes'], 'created_at' => now(), 'updated_at' => now()]
                    + ($barberId ? ['barber_id' => $barberId] : []);
            }
        }

        return $rows;
    }

    /** The shop's own weekly hours (not a barber's own schedule). */
    private function shopHours($query)
    {
        return $query->whereNull('staff_user_id')->when(BarbershopSchema::barbersReady(), fn ($q) => $q->whereNull('barber_id'));
    }

    /** Time off (closed) or extra hours (open), one-off or every week. */
    public function storeBlock(Request $request)
    {
        $store = $this->store();
        $data = $request->validate([
            'kind'         => 'required|in:closed,open',
            'date'         => 'required|date_format:Y-m-d',
            'end_date'     => 'nullable|date_format:Y-m-d|after_or_equal:date',
            'all_day'      => 'nullable|boolean',
            'start_time'   => ['required_unless:all_day,1', 'nullable', 'regex:/^\d{2}:\d{2}$/'],
            'end_time'     => ['required_unless:all_day,1', 'nullable', 'regex:/^\d{2}:\d{2}$/'],
            'weekly'       => 'nullable|boolean',
            'repeat_until' => 'nullable|date_format:Y-m-d|after_or_equal:date',
            'reason'       => 'nullable|string|max:120',
            'barber_id'    => ['nullable', 'integer', Rule::in($store->bookingTeam()->pluck('id')->all())],
        ], [], ['barber_id' => 'barbero', 'date' => 'fecha', 'end_date' => 'fecha final', 'start_time' => 'hora de inicio', 'end_time' => 'hora de fin', 'repeat_until' => 'repetir hasta']);

        $allDay = $request->boolean('all_day');
        $weekly = $request->boolean('weekly');
        $endDate = $weekly ? $data['date'] : ($data['end_date'] ?? $data['date']);
        $start = $allDay ? Availability::day($data['date']) : Availability::at($data['date'], $data['start_time']);
        $end = $allDay ? Availability::day($endDate)->addDay() : Availability::at($endDate, $data['end_time']);
        if ($end <= $start) {
            throw ValidationException::withMessages(['end_time' => 'La hora de fin debe ser después de la de inicio.']);
        }

        $appTz = config('app.timezone');
        $block = $store->barberTimeBlocks()->create([
            'kind'         => $data['kind'],
            'starts_at'    => $start->setTimezone($appTz),
            'ends_at'      => $end->setTimezone($appTz),
            'weekly'       => $weekly,
            'repeat_until' => $weekly ? ($data['repeat_until'] ?? null) : null,
            'reason'       => $data['reason'] ?? null,
            'created_by'   => Auth::id(),
        ] + (!empty($data['barber_id']) ? ['barber_id' => (int) $data['barber_id']] : []));

        $who = $block->barber_id ? $store->bookingTeam()->firstWhere('id', $block->barber_id)?->name : null;
        $message = $data['kind'] === 'closed'
            ? ($who ? "Horas bloqueadas para {$who}: nadie podrá reservar con él/ella en ese horario." : 'Horas bloqueadas: nadie podrá reservar en ese horario.')
            : ($who ? "Horas extra abiertas para {$who}." : 'Horas extra abiertas para reservar.');
        if ($data['kind'] === 'closed' && ($clashes = $this->clashes($store, $block))) {
            return back()->with('success', $message)->with('info', "Ojo: ya tienes {$clashes} cita(s) en ese horario. Revísalas en la agenda para reprogramarlas o cancelarlas avisando al cliente.");
        }

        return back()->with('success', $message);
    }

    public function destroyBlock(BarberTimeBlock $block)
    {
        abort_if((int) $block->store_id !== (int) $this->store()->id, 403);
        $block->delete();

        return back()->with('success', 'Listo, ese horario vuelve a ser normal.');
    }

    public function updateSettings(Request $request)
    {
        $store = $this->store();
        $data = $request->validate([
            'capacity'           => 'required|integer|min:1|max:20',
            'slot_minutes'       => 'required|integer|in:10,15,20,30,45,60',
            'min_notice_minutes' => 'required|integer|min:0|max:2880',
            'max_days_ahead'     => 'required|integer|min:1|max:120',
            'hold_minutes'       => 'required|integer|min:5|max:120',
        ], [], ['capacity' => 'clientes a la vez', 'slot_minutes' => 'intervalo', 'min_notice_minutes' => 'anticipación mínima', 'max_days_ahead' => 'días hacia adelante', 'hold_minutes' => 'tiempo para pagar']);

        $store->update(['booking_settings' => array_map('intval', $data) + (array) ($store->booking_settings ?? [])]);

        return back()->with('success', 'Reglas de reserva guardadas.');
    }

    /** When the one WhatsApp reminder goes out (or none): Horario → Avisos por WhatsApp. */
    public function updateReminder(Request $request)
    {
        $store = $this->store();
        $data = $request->validate([
            'reminder_minutes' => ['required', 'integer', \Illuminate\Validation\Rule::in(array_keys(\App\Services\Barbershop\AppointmentNotifier::REMINDER_OPTIONS))],
        ], [], ['reminder_minutes' => 'recordatorio']);

        $minutes = (int) $data['reminder_minutes'];
        $store->update(['booking_settings' => ['reminder_minutes' => $minutes] + (array) ($store->booking_settings ?? [])]);

        return back()->with('success', $minutes > 0
            ? 'Listo: tus clientes recibirán un solo recordatorio, ' . mb_strtolower(\App\Services\Barbershop\AppointmentNotifier::REMINDER_OPTIONS[$minutes]) . ' de su cita.'
            : 'Listo: ya no se enviarán recordatorios. La confirmación de la cita sigue llegando.');
    }

    /** Appointments already taking up the time a new "closed" block covers (next 90 days for weekly ones). */
    private function clashes(Store $store, BarberTimeBlock $block): int
    {
        $appointments = Appointment::where('store_id', $store->id)->occupying()->where('ends_at', '>', now())
            ->when($block->barber_id, fn ($q) => $q->where('barber_id', $block->barber_id))
            ->where('starts_at', '<', $block->weekly ? now()->addDays(90) : $block->ends_at)->get();

        return $appointments->filter(function (Appointment $a) use ($block) {
            $start = CarbonImmutable::instance($a->starts_at)->setTimezone(Availability::tz());
            $range = $block->occurrenceOn($start->startOfDay());

            return $range && $range[0] < $start->addMinutes($a->duration_minutes) && $range[1] > $start;
        })->count();
    }
}
