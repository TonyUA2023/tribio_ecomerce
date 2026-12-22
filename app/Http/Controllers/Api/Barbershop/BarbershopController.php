<?php

namespace App\Http\Controllers\Api\Barbershop;

use App\Http\Controllers\Api\Concerns\ResolvesCurrentStore;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Dashboard\Barbershop\AgendaController;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\BarberHour;
use App\Models\BarberMembership;
use App\Models\BarberPromotion;
use App\Models\BarberService;
use App\Models\BarberTimeBlock;
use App\Models\Contact;
use App\Models\Store;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\BarbershopSchema;
use App\Services\Barbershop\Club;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the mobile app reads for a barbershop: the day's agenda, services, team, schedule, club and promotions.
 * Every change goes through the web dashboard's own actions (same rules, same messages), see routes/api.php.
 */
class BarbershopController extends Controller
{
    use ResolvesCurrentStore;

    /** One day of the agenda: appointments, deposits to check, the day's numbers and the team. */
    public function agenda(Request $request, AgendaController $agenda): JsonResponse
    {
        $data = $agenda->dayData($request);
        $members = $data['members'];
        $target = (int) $data['clubTarget'];
        $row = fn (Appointment $a) => self::appointment($a, $members->get($a->contact_id), $target);

        return response()->json([
            'date'       => $data['day']->format('Y-m-d'),
            'label'      => $data['day']->locale('es')->translatedFormat('l j \d\e F'),
            'is_today'   => $data['isToday'],
            'stats'      => $data['stats'],
            'occupancy'  => $data['occupancy'],
            'chair'      => $data['next']['chair'] ? $row($data['next']['chair']) : null,
            'next'       => $data['next']['next'] ? $row($data['next']['next']) : null,
            'appointments' => $data['appointments']->map($row)->values(),
            'to_verify'  => $data['toVerify']->map($row)->values(),
            'by_service' => $data['byService'],
            'team'       => $data['team']->map(fn (Barber $b) => self::barberCard($b))->values(),
            'barber_id'  => $data['barber']?->id,
            'by_barber'  => $data['byBarber']->map(fn ($r) => ['barber' => self::barberCard($r['barber'])] + collect($r)->except('barber')->all())->values(),
            'services'   => $data['services']->where('is_active', true)->map(fn (BarberService $s) => [
                'id' => $s->id, 'name' => $s->name, 'price' => (float) $s->price, 'duration_minutes' => $s->duration_minutes,
            ])->values(),
            'methods'    => self::options(AgendaController::METHODS),
            'club'       => ['enabled' => app(Club::class)->enabled($data['store']), 'stamps' => $target],
            'setup'      => collect($data['setup'])->map(fn ($s) => ['done' => $s['done'], 'text' => $s['text']])->values(),
        ]);
    }

    public function services(): JsonResponse
    {
        $store = $this->currentStore();

        return response()->json([
            'data'  => $store->barberServices()->withCount('appointments')->get()->map(fn (BarberService $s) => self::service($s))->values(),
            'icons' => self::options(BarberService::ICONS),
            'defaults' => ['duration_minutes' => 30, 'deposit_type' => 'fixed', 'deposit_value' => 10, 'icon' => 'scissors', 'is_active' => true, 'return_after_days' => 21],
        ]);
    }

    public function barbers(): JsonResponse
    {
        abort_unless(BarbershopSchema::barbersReady(), 404);
        $store = $this->currentStore();
        $today = Availability::now()->startOfDay();
        $appTz = config('app.timezone');
        $barbers = $store->barbers()
            ->withCount(['appointments as upcoming' => fn ($q) => $q->occupying()->where('ends_at', '>', now())])
            ->withCount(['appointments as today' => fn ($q) => $q->occupying()
                ->where('starts_at', '>=', $today->setTimezone($appTz))->where('starts_at', '<', $today->addDay()->setTimezone($appTz))])
            ->get();

        return response()->json([
            'data' => $barbers->map(fn (Barber $b) => self::barberCard($b) + [
                'is_active' => (bool) $b->is_active, 'own_hours' => (bool) $b->own_hours,
                'upcoming' => (int) $b->upcoming, 'today' => (int) $b->today,
            ])->values(),
            'team_mode' => $store->bookingTeam()->count() > 1,
        ]);
    }

    public function barber(Barber $barbero): JsonResponse
    {
        abort_unless(BarbershopSchema::barbersReady(), 404);
        $store = $this->currentStore();
        abort_if((int) $barbero->store_id !== (int) $store->id, 403);
        $shop = $store->barberHours()->whereNull('staff_user_id')->whereNull('barber_id')->get();

        return response()->json([
            'data' => self::barberCard($barbero) + [
                'is_active' => (bool) $barbero->is_active,
                'own_hours' => (bool) $barbero->own_hours,
                'hours'     => self::week($barbero->own_hours ? $barbero->hours()->get() : $shop),
            ],
            'shop_hours' => self::week($shop),
        ]);
    }

    public function schedule(): JsonResponse
    {
        $store = $this->currentStore();
        $hours = $store->barberHours()->whereNull('staff_user_id')
            ->when(BarbershopSchema::barbersReady(), fn ($q) => $q->whereNull('barber_id'))->get();
        $blocks = $store->barberTimeBlocks()->whereNull('staff_user_id')
            ->when(BarbershopSchema::barbersReady(), fn ($q) => $q->with('barber'))
            ->where(fn ($q) => $q->where('ends_at', '>=', now())->orWhere(fn ($w) => $w->where('weekly', true)
                ->where(fn ($u) => $u->whereNull('repeat_until')->orWhere('repeat_until', '>=', now()->toDateString()))))
            ->orderBy('starts_at')->get();

        return response()->json([
            'hours'    => self::week($hours),
            'blocks'   => $blocks->map(fn (BarberTimeBlock $b) => [
                'id' => $b->id, 'kind' => $b->kind, 'text' => $b->describe(), 'reason' => $b->reason,
                'weekly' => (bool) $b->weekly, 'barber' => $b->barber_id ? ['id' => $b->barber_id, 'name' => $b->barber?->name] : null,
            ])->values(),
            'settings' => collect(Store::BOOKING_DEFAULTS)->mapWithKeys(fn ($v, $k) => [$k => $store->bookingSetting($k)]),
            'team'     => $store->bookingTeam()->map(fn (Barber $b) => self::barberCard($b))->values(),
            'today'    => Availability::now()->format('Y-m-d'),
        ]);
    }

    public function club(): JsonResponse
    {
        $store = $this->currentStore();
        $memberships = $store->barberMemberships()->with('contact')->whereIn('status', [BarberMembership::ACTIVE, BarberMembership::REQUESTED])
            ->orderByDesc('rewards')->orderByDesc('stamps')->get();
        $candidates = $store->contacts()
            ->whereNotIn('id', $store->barberMemberships()->select('contact_id'))
            ->whereHas('appointments', fn ($q) => $q->where('status', Appointment::COMPLETED), '>=', 3)
            ->withCount(['appointments as visits' => fn ($q) => $q->where('status', Appointment::COMPLETED)])
            ->orderByDesc('visits')->limit(10)->get();
        $card = fn (BarberMembership $m) => [
            'id' => $m->id, 'contact_id' => $m->contact_id, 'name' => $m->contact?->name, 'phone' => $m->contact?->phone_display,
            'stamps' => $m->stamps, 'rewards' => $m->rewards, 'rewards_used' => $m->rewards_used,
            'source' => BarberMembership::SOURCES[$m->source] ?? $m->source,
            'since' => ($m->joined_at ?? $m->requested_at)?->toIso8601String(),
        ];

        return response()->json([
            'settings'   => app(Club::class)->settings($store),
            'requests'   => $memberships->where('status', BarberMembership::REQUESTED)->map($card)->values(),
            'members'    => $memberships->where('status', BarberMembership::ACTIVE)->map($card)->values(),
            'candidates' => $candidates->map(fn (Contact $c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone_display, 'visits' => (int) $c->visits])->values(),
        ]);
    }

    public function promotions(): JsonResponse
    {
        $store = $this->currentStore();
        $tz = Availability::tz();
        $local = fn (?CarbonInterface $at) => $at?->copy()->setTimezone($tz)->format('Y-m-d\TH:i');

        return response()->json([
            'data' => $store->barberPromotions()->with('service')->withCount('appointments')->latest()->get()->map(fn (BarberPromotion $p) => [
                'id' => $p->id, 'barber_service_id' => $p->barber_service_id, 'service' => $p->service?->name,
                'price' => $p->service ? (float) $p->service->price : null, 'promo_price' => (float) $p->promo_price,
                'discount' => $p->service ? $p->discountPercent() : 0,
                'kicker' => $p->kicker, 'title' => $p->title, 'description' => $p->description,
                'starts_at' => $local($p->starts_at), 'ends_at' => $local($p->ends_at),
                'members_only' => (bool) $p->members_only, 'is_active' => (bool) $p->is_active, 'running' => $p->isRunning(),
                'image_url' => $p->image_url, 'appointments_count' => (int) $p->appointments_count,
            ])->values(),
            'services' => $store->barberServices()->get()->map(fn (BarberService $s) => ['id' => $s->id, 'name' => $s->name, 'price' => (float) $s->price])->values(),
            'club_on'  => app(Club::class)->enabled($store),
            'default_ends_at' => Availability::now()->addDays(14)->setTime(23, 59)->format('Y-m-d\TH:i'),
        ]);
    }

    /** An appointment as the app shows it (times in the shop's time zone). */
    public static function appointment(Appointment $a, ?BarberMembership $member = null, int $target = 0): array
    {
        $tz = Availability::tz();
        $starts = $a->starts_at->copy()->setTimezone($tz);

        return [
            'id'               => $a->id,
            'status'           => $a->status,
            'status_label'     => $a->statusLabel(),
            'customer_name'    => $a->customer_name,
            'customer_phone'   => $a->customer_phone,
            'contact_id'       => $a->contact_id,
            'service_name'     => $a->service_name,
            'duration_minutes' => (int) $a->duration_minutes,
            'starts_at'        => $a->starts_at->toIso8601String(),
            'date'             => $starts->format('Y-m-d'),
            'time'             => $starts->format('H:i'),
            'end_time'         => $a->ends_at->copy()->setTimezone($tz)->format('H:i'),
            'source'           => $a->source,
            'price'            => (float) $a->price,
            'deposit_amount'   => (float) $a->deposit_amount,
            'deposit_paid'     => $a->deposit_paid_at !== null,
            'deposit_method'   => $a->deposit_method,
            'deposit_reference' => $a->deposit_reference,
            'deposit_proof_url' => \App\Services\Barbershop\DepositPayments::proofUrl($a),
            'deposit_reported' => $a->depositReported(),
            // Still to collect at the shop: nothing once it was charged.
            'balance'          => $a->balance_paid_at || $a->status === Appointment::COMPLETED ? 0.0 : $a->balance(),
            'balance_method'   => $a->balance_method,
            'promo_applied'    => (bool) $a->promo_applied,
            'reward_redeemed'  => (bool) $a->reward_redeemed,
            'notes'            => $a->notes,
            'cancel_reason'    => $a->cancel_reason,
            'barber'           => $a->barber_id && $a->relationLoaded('barber') && $a->barber ? ['id' => $a->barber->id, 'name' => $a->barber->name] : null,
            'club'             => $member ? ['stamps' => $member->stamps, 'rewards' => $member->rewards, 'target' => $target] : null,
        ];
    }

    public static function barberCard(Barber $b): array
    {
        return ['id' => $b->id, 'name' => $b->name, 'specialty' => $b->specialty, 'photo_url' => $b->photo_url, 'initials' => $b->initials()];
    }

    public static function service(BarberService $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->name, 'description' => $s->description, 'icon' => $s->icon,
            'duration_minutes' => $s->duration_minutes, 'price' => (float) $s->price,
            'deposit_type' => $s->deposit_type, 'deposit_value' => (float) $s->deposit_value, 'deposit_amount' => $s->depositAmount(),
            'return_after_days' => $s->return_after_days, 'is_popular' => (bool) $s->is_popular, 'is_active' => (bool) $s->is_active,
            'image_url' => $s->image_url, 'appointments_count' => (int) ($s->appointments_count ?? 0),
        ];
    }

    /** Weekly hours as [{weekday, name, open, windows: [{opens, closes}]}], Monday first. */
    public static function week($hours): array
    {
        $byDay = collect($hours)->groupBy('weekday');

        return collect(BarberHour::DAYS)->map(fn ($name, $weekday) => [
            'weekday' => $weekday,
            'name'    => $name,
            'open'    => $byDay->has($weekday),
            'windows' => ($byDay[$weekday] ?? collect())->sortBy('opens_at')->map(fn (BarberHour $h) => ['opens' => $h->opens(), 'closes' => $h->closes()])->values()->all(),
        ])->values()->all();
    }

    /** ['key' => 'Label'] → [{value, label}], keeping the order. */
    public static function options(array $map): array
    {
        return collect($map)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();
    }
}
