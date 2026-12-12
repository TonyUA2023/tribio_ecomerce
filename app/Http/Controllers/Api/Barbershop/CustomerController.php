<?php

namespace App\Http\Controllers\Api\Barbershop;

use App\Http\Controllers\Api\Concerns\ResolvesCurrentStore;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BarberMembership;
use App\Models\Contact;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\Club;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The barbershop's customers in the app: who comes, how often, when they last came, and their club card.
 * Only the shop's own customers (contacts of the current store); nothing is shared between businesses.
 */
class CustomerController extends Controller
{
    use ResolvesCurrentStore;

    /** Days without coming back after which a regular counts as "por recuperar". */
    public const AWAY_DAYS = 45;

    public const FILTERS = ['todos', 'club', 'frecuentes', 'por_recuperar', 'nuevos'];

    public function index(Request $request): JsonResponse
    {
        $request->validate(['q' => 'nullable|string|max:80', 'filtro' => 'nullable|in:' . implode(',', self::FILTERS), 'page' => 'nullable|integer|min:1']);
        $store = $this->currentStore();
        $completed = fn ($q) => $q->where('status', Appointment::COMPLETED);
        $filter = $request->input('filtro', 'todos');
        // An appointment still to come (a completed one never counts as "next", even if it was dated ahead).
        $ahead = fn ($q) => $q->whereIn('status', [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT, Appointment::IN_SERVICE])->where('starts_at', '>', now());
        $members = $store->barberMemberships()->where('status', BarberMembership::ACTIVE)->select('contact_id');

        $query = $store->contacts()->search($request->input('q'))
            ->whereHas('appointments')
            ->withCount(['appointments as visits' => $completed])
            ->withMax(['appointments as last_visit' => $completed], 'starts_at')
            ->withMin(['appointments as next_visit' => $ahead], 'starts_at')
            ->when($filter === 'club', fn ($q) => $q->whereIn('id', $members))
            ->when($filter === 'frecuentes', fn ($q) => $q->whereHas('appointments', $completed, '>=', 3))
            ->when($filter === 'por_recuperar', fn ($q) => $q->whereHas('appointments', $completed)
                ->whereDoesntHave('appointments', fn ($a) => $a->where(fn ($w) => $w->where('status', Appointment::COMPLETED)->where('starts_at', '>=', now()->subDays(self::AWAY_DAYS))
                    ->orWhere(fn ($u) => $ahead($u)))))
            ->when($filter === 'nuevos', fn ($q) => $q->whereHas('appointments', $completed, '<=', 1))
            ->orderByDesc('last_visit')->orderByDesc('id');

        $page = $query->paginate(30);
        $club = $store->barberMemberships()->whereIn('contact_id', $page->getCollection()->pluck('id'))
            ->whereIn('status', [BarberMembership::ACTIVE, BarberMembership::REQUESTED])->get()->keyBy('contact_id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (Contact $c) => [
                'id'         => $c->id,
                'name'       => $c->name,
                'phone'      => $c->phone_display,
                'visits'     => (int) $c->visits,
                'last_visit' => $c->last_visit ? \Carbon\Carbon::parse($c->last_visit)->toIso8601String() : null,
                'next_visit' => $c->next_visit ? \Carbon\Carbon::parse($c->next_visit)->toIso8601String() : null,
                'club'       => isset($club[$c->id]) ? ['status' => $club[$c->id]->status, 'stamps' => $club[$c->id]->stamps, 'rewards' => $club[$c->id]->rewards] : null,
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => [
                'todos' => $store->contacts()->whereHas('appointments')->count(),
                'club'  => $store->barberMemberships()->where('status', BarberMembership::ACTIVE)->count(),
            ],
        ]);
    }

    public function show(int $contact): JsonResponse
    {
        $store = $this->currentStore();
        $contact = $store->contacts()->findOrFail($contact);
        $appointments = $contact->appointments()->where('store_id', $store->id)->with('barber')->orderByDesc('starts_at')->limit(60)->get();
        $done = $appointments->where('status', Appointment::COMPLETED);
        $membership = app(Club::class)->membership($store, $contact);
        $settings = app(Club::class)->settings($store);
        $upcoming = $appointments->filter(fn (Appointment $a) => $a->ends_at->isFuture()
            && in_array($a->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT, Appointment::IN_SERVICE], true))->sortBy('starts_at');

        $last = $done->first();
        $gaps = $done->pluck('starts_at')->sort()->values();
        $every = $gaps->count() > 1 ? (int) round($gaps->first()->diffInDays($gaps->last()) / ($gaps->count() - 1)) : null;

        return response()->json([
            'data' => [
                'id'      => $contact->id,
                'name'    => $contact->name,
                'phone'   => $contact->phone_display,
                'whatsapp' => $contact->phone ? 'https://wa.me/' . preg_replace('/\D+/', '', $contact->phone) : null,
                'email'   => $contact->email,
                'notes'   => $contact->notes,
                'accepts_marketing' => (bool) $contact->accepts_marketing,
                'stats'   => [
                    'visits'      => $done->count(),
                    'spent'       => round((float) $done->sum('price'), 2),
                    'no_shows'    => $appointments->where('status', Appointment::NO_SHOW)->count(),
                    'cancelled'   => $appointments->where('status', Appointment::CANCELLED)->count(),
                    'last_visit'  => $last?->starts_at->toIso8601String(),
                    'days_away'   => $last ? (int) $last->starts_at->diffInDays(now()) : null,
                    'every_days'  => $every,
                    'favorite_service' => $done->countBy('service_name')->sortDesc()->keys()->first(),
                    'favorite_barber'  => $done->filter(fn ($a) => $a->barber)->countBy(fn ($a) => $a->barber->name)->sortDesc()->keys()->first(),
                ],
                'club' => $membership && in_array($membership->status, [BarberMembership::ACTIVE, BarberMembership::REQUESTED], true) ? [
                    'id' => $membership->id, 'status' => $membership->status, 'stamps' => $membership->stamps,
                    'rewards' => $membership->rewards, 'target' => $settings['stamps'],
                ] : null,
                'club_enabled' => $settings['enabled'],
                'upcoming' => $upcoming->map(fn (Appointment $a) => BarbershopController::appointment($a))->values(),
                'history'  => $appointments->diff($upcoming)->map(fn (Appointment $a) => BarbershopController::appointment($a))->values(),
            ],
            'tz' => Availability::tz(),
        ]);
    }

    /** "Cómo le gusta su corte": a private note only the shop sees. */
    public function notes(Request $request, int $contact): JsonResponse
    {
        $data = $request->validate(['notes' => 'nullable|string|max:1000'], [], ['notes' => 'nota']);
        $contact = $this->currentStore()->contacts()->findOrFail($contact);
        $contact->update(['notes' => $data['notes'] ?? null]);

        return response()->json(['message' => 'Nota guardada.', 'notes' => $contact->notes]);
    }
}
