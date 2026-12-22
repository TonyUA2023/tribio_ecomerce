<?php

namespace App\Http\Controllers;

use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * "Mis datos" of the Tribio Pass: the customer keeps their name, mobile number, WhatsApp/offers
 * permissions and delivery addresses up to date. Plain forms (CSRF-protected, outside customer/*).
 * The new number is used for their next bookings and purchases; what each shop already has stays.
 */
class TribioPassAccountController extends Controller
{
    public const MAX_ADDRESSES = 10;

    public function show()
    {
        $user = Auth::user();
        if (!$user) {
            return redirect()->route('tribio-pass');
        }
        if (!$user->canUseCustomerPortal()) {
            return redirect()->route('admin.dashboard');
        }

        return view('public.tribio-pass-account', [
            'user'      => $user,
            'addresses' => $user->customerAddresses()->orderByDesc('is_default')->orderBy('id')->get(),
            'consents'  => User::consentReady(),
            'max'       => self::MAX_ADDRESSES,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->customer($request);
        $data = $request->validate([
            'name'  => 'required|string|min:3|max:80',
            'phone' => ['required', 'string', 'regex:/^9\d{8}$/'],
        ], [
            'phone.regex' => 'Ingresa un celular válido de 9 dígitos que empiece con 9.',
        ], ['name' => 'nombre', 'phone' => 'celular']);

        $user->fill(['name' => trim($data['name']), 'phone' => '+51' . $data['phone']]);
        if (User::consentReady()) {
            // Ticked by the customer themselves, never pre-ticked; unticking withdraws it at once.
            $user->whatsapp_opt_in_at = $request->boolean('whatsapp') ? ($user->whatsapp_opt_in_at ?? now()) : null;
            $user->marketing_opt_in_at = $request->boolean('marketing') ? ($user->marketing_opt_in_at ?? now()) : null;
        }
        $user->save();

        return redirect()->route('tribio-pass.account')->with('status', 'Listo, guardamos tus datos.');
    }

    public function storeAddress(Request $request): RedirectResponse
    {
        $user = $this->customer($request);
        if ($user->customerAddresses()->count() >= self::MAX_ADDRESSES) {
            return back()->withErrors(['address' => 'Puedes guardar hasta ' . self::MAX_ADDRESSES . ' direcciones. Borra una para agregar otra.'], 'address');
        }
        $data = $this->addressData($request);
        DB::transaction(function () use ($user, $data) {
            $first = $user->customerAddresses()->doesntExist();
            if ($data['is_default'] && !$first) {
                $user->customerAddresses()->update(['is_default' => false]);
            }
            $user->customerAddresses()->create(['is_default' => $data['is_default'] || $first] + $data);
        });

        return redirect()->route('tribio-pass.account')->withFragment('direcciones')->with('status', 'Dirección agregada.');
    }

    public function updateAddress(Request $request, int $address): RedirectResponse
    {
        $user = $this->customer($request);
        $model = $this->address($user, $address);
        $data = $this->addressData($request, "address-{$model->id}");
        DB::transaction(function () use ($user, $model, $data) {
            if ($data['is_default']) {
                $user->customerAddresses()->whereKeyNot($model->id)->update(['is_default' => false]);
            }
            // The default one stays default until another takes its place.
            $model->update(['is_default' => $data['is_default'] || $model->is_default] + $data);
        });

        return redirect()->route('tribio-pass.account')->withFragment('direcciones')->with('status', 'Dirección actualizada.');
    }

    public function makeDefault(Request $request, int $address): RedirectResponse
    {
        $user = $this->customer($request);
        $model = $this->address($user, $address);
        DB::transaction(function () use ($user, $model) {
            $user->customerAddresses()->update(['is_default' => false]);
            $model->update(['is_default' => true]);
        });

        return redirect()->route('tribio-pass.account')->withFragment('direcciones')->with('status', 'Esa es ahora tu dirección principal.');
    }

    public function destroyAddress(Request $request, int $address): RedirectResponse
    {
        $user = $this->customer($request);
        $model = $this->address($user, $address);
        DB::transaction(function () use ($user, $model) {
            $wasDefault = $model->is_default;
            $model->delete();
            if ($wasDefault && ($next = $user->customerAddresses()->orderBy('id')->first())) {
                $next->update(['is_default' => true]);
            }
        });

        return redirect()->route('tribio-pass.account')->withFragment('direcciones')->with('status', 'Dirección eliminada.');
    }

    private function customer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->canUseCustomerPortal(), 403);

        return $user;
    }

    private function address(User $user, int $id): CustomerAddress
    {
        return $user->customerAddresses()->whereKey($id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function addressData(Request $request, string $bag = 'address'): array
    {
        $data = $request->validateWithBag($bag, [
            'type'      => 'required|in:casa,trabajo,otro',
            'title'     => 'nullable|string|max:60',
            'address'   => 'required|string|min:5|max:255',
            'reference' => 'nullable|string|max:255',
            'city'      => 'nullable|string|max:100',
            'state'     => 'nullable|string|max:100',
            'phone'     => ['nullable', 'string', 'regex:/^9\d{8}$/'],
        ], [
            'phone.regex' => 'El celular de contacto debe tener 9 dígitos y empezar con 9.',
        ], ['address' => 'dirección', 'reference' => 'referencia', 'city' => 'distrito o ciudad', 'state' => 'región', 'phone' => 'celular de contacto']);

        return [
            'type'       => $data['type'],
            'title'      => trim((string) ($data['title'] ?? '')) ?: ['casa' => 'Casa', 'trabajo' => 'Trabajo', 'otro' => 'Otra'][$data['type']],
            'address'    => trim($data['address']),
            'reference'  => $data['reference'] ?? null,
            'city'       => $data['city'] ?? null,
            'state'      => $data['state'] ?? null,
            'country'    => 'PE',
            'phone'      => !empty($data['phone']) ? '+51' . $data['phone'] : null,
            'is_default' => $request->boolean('is_default'),
        ];
    }
}
