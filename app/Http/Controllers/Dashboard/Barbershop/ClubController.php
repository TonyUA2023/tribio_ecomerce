<?php

namespace App\Http\Controllers\Dashboard\Barbershop;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BarberMembership;
use App\Models\Contact;
use App\Models\Store;
use App\Services\Barbershop\Club;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * The exclusive loyalty club: rules (stamps for a free cut, joining by frequency), requests to accept,
 * members and their cards, frequent customers who are not in yet, and adding someone by hand.
 */
class ClubController extends Controller
{
    public function __construct(private Club $club)
    {
    }

    private function shop(): Store
    {
        return Auth::user()->currentStore();
    }

    public function index()
    {
        $store = $this->shop();
        $memberships = $store->barberMemberships()->with('contact')->whereIn('status', [BarberMembership::ACTIVE, BarberMembership::REQUESTED])
            ->orderByRaw("CASE WHEN status = 'requested' THEN 0 ELSE 1 END")->orderByDesc('rewards')->orderByDesc('stamps')->get();

        // Frequent customers who are not members: the ones worth inviting.
        $candidates = $store->contacts()
            ->whereNotIn('id', $store->barberMemberships()->select('contact_id'))
            ->whereHas('appointments', fn ($q) => $q->where('status', Appointment::COMPLETED), '>=', 3)
            ->withCount(['appointments as visits' => fn ($q) => $q->where('status', Appointment::COMPLETED)])
            ->orderByDesc('visits')->limit(10)->get();

        return view('dashboard.barberia.club.index', [
            'store'      => $store,
            'settings'   => $this->club->settings($store),
            'requests'   => $memberships->where('status', BarberMembership::REQUESTED),
            'members'    => $memberships->where('status', BarberMembership::ACTIVE),
            'candidates' => $candidates,
        ]);
    }

    public function updateSettings(Request $request)
    {
        $store = $this->shop();
        $data = $request->validate([
            'loyalty_stamps'     => 'required|integer|min:2|max:30',
            'loyalty_auto_after' => 'nullable|integer|min:0|max:100',
        ], [], ['loyalty_stamps' => 'sellos para el corte gratis', 'loyalty_auto_after' => 'visitas para entrar']);

        $store->update(['booking_settings' => array_merge($store->booking_settings ?? [], [
            'loyalty_enabled'    => $request->boolean('loyalty_enabled'),
            'loyalty_stamps'     => (int) $data['loyalty_stamps'],
            'loyalty_auto_after' => (int) ($data['loyalty_auto_after'] ?? 0),
        ])]);

        return back()->with('success', $request->boolean('loyalty_enabled') ? 'Club guardado y activo en tu página.' : 'Club guardado. Está apagado: no se muestra en tu página.');
    }

    public function add(Request $request)
    {
        $store = $this->shop();
        $data = $request->validate(['contact_id' => ['required', Rule::exists('contacts', 'id')->where('store_id', $store->id)]]);
        $membership = $this->club->activate($store, Contact::findOrFail($data['contact_id']), 'manual');

        return back()->with('success', "{$membership->contact->name} ya es parte del club.");
    }

    public function update(Request $request, BarberMembership $membership)
    {
        $store = $this->shop();
        abort_if((int) $membership->store_id !== (int) $store->id, 403);
        $data = $request->validate([
            'action'  => 'required|in:approve,decline,remove,adjust',
            'stamps'  => 'nullable|integer|min:0|max:30',
            'rewards' => 'nullable|integer|min:0|max:20',
        ]);
        $name = $membership->contact?->name ?? 'El cliente';

        $message = match ($data['action']) {
            'approve' => tap("{$name} ya es parte del club.", fn () => $this->club->activate($store, $membership->contact, $membership->source)),
            'decline' => tap('Solicitud rechazada.', fn () => $membership->update(['status' => BarberMembership::DECLINED])),
            'remove'  => tap("{$name} salió del club.", fn () => $membership->update(['status' => BarberMembership::CANCELLED])),
            'adjust'  => tap("Tarjeta de {$name} actualizada.", fn () => $membership->update([
                'stamps'  => min((int) ($data['stamps'] ?? $membership->stamps), $this->club->settings($store)['stamps'] - 1),
                'rewards' => (int) ($data['rewards'] ?? $membership->rewards),
            ])),
        };

        return back()->with('success', $message);
    }
}
