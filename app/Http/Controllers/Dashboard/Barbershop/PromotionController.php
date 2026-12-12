<?php

namespace App\Http\Controllers\Dashboard\Barbershop;

use App\Http\Controllers\Controller;
use App\Models\BarberPromotion;
use App\Models\BarberService;
use App\Models\Store;
use App\Services\Barbershop\Availability;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Promotions: a special price of one service for a while, shown as the banner under the cover. */
class PromotionController extends Controller
{
    private function shop(): Store
    {
        return Auth::user()->currentStore();
    }

    public function index()
    {
        $store = $this->shop();

        return view('dashboard.barberia.promociones.index', [
            'store'      => $store,
            'promotions' => $store->barberPromotions()->with('service')->withCount('appointments')->latest()->get(),
        ]);
    }

    public function create()
    {
        $now = Availability::now();

        return $this->form(new BarberPromotion([
            'kicker' => 'Promo de la semana', 'ends_at' => $now->addDays(14)->setTime(23, 59), 'is_active' => true,
        ]));
    }

    public function store(Request $request)
    {
        $store = $this->shop();
        $data = $this->validated($request, $store);
        $data['image_path'] = $request->hasFile('image') ? \App\Services\Media\ImageOptimizer::store($request->file('image'), "barberia/{$store->id}/promos") : null;
        $store->barberPromotions()->create($data);

        return redirect()->route('dashboard.barberia.promociones.index')->with('success', 'Promoción creada. Ya aparece como banner en tu página.');
    }

    public function edit(BarberPromotion $promocion)
    {
        $this->own($promocion);

        return $this->form($promocion);
    }

    public function update(Request $request, BarberPromotion $promocion)
    {
        $this->own($promocion);
        $data = $this->validated($request, $this->shop());
        if ($request->hasFile('image') || $request->boolean('remove_image')) {
            if ($promocion->image_path) {
                Storage::disk('public')->delete($promocion->image_path);
            }
            $data['image_path'] = $request->hasFile('image') ? \App\Services\Media\ImageOptimizer::store($request->file('image'), "barberia/{$promocion->store_id}/promos") : null;
        }
        $promocion->update($data);

        return redirect()->route('dashboard.barberia.promociones.index')->with('success', 'Promoción actualizada.');
    }

    public function toggle(BarberPromotion $promocion)
    {
        $this->own($promocion);
        $promocion->update(['is_active' => !$promocion->is_active]);

        return back()->with('success', $promocion->is_active ? 'Promoción activada.' : 'Promoción pausada: ya no se muestra.');
    }

    public function destroy(BarberPromotion $promocion)
    {
        $this->own($promocion);
        if ($promocion->image_path) {
            Storage::disk('public')->delete($promocion->image_path);
        }
        $promocion->delete();

        return back()->with('success', 'Promoción eliminada. Las citas que la usaron conservan su precio.');
    }

    private function form(BarberPromotion $promotion)
    {
        $store = $this->shop();

        return view('dashboard.barberia.promociones.form', [
            'store'     => $store,
            'promotion' => $promotion,
            'services'  => $store->barberServices()->get(),
            'tz'        => Availability::tz(),
            'clubOn'    => app(\App\Services\Barbershop\Club::class)->enabled($store),
        ]);
    }

    private function validated(Request $request, Store $store): array
    {
        $data = $request->validate([
            'barber_service_id' => ['required', Rule::exists('barber_services', 'id')->where('store_id', $store->id)],
            'kicker'            => 'nullable|string|max:40',
            'title'             => 'required|string|max:80',
            'description'       => 'nullable|string|max:255',
            'promo_price'       => 'required|numeric|min:0|max:99999',
            'starts_at'         => 'nullable|date',
            'ends_at'           => 'required|date',
            'members_only'      => 'nullable|boolean',
            'is_active'         => 'nullable|boolean',
            'image'             => 'nullable|image|max:4096',
        ], [], ['barber_service_id' => 'servicio', 'title' => 'título', 'promo_price' => 'precio de promoción', 'ends_at' => 'fecha de fin', 'starts_at' => 'fecha de inicio', 'image' => 'imagen']);

        $service = BarberService::findOrFail($data['barber_service_id']);
        if ((float) $data['promo_price'] >= (float) $service->price) {
            throw ValidationException::withMessages(['promo_price' => 'El precio de promoción debe ser menor al precio normal (S/ ' . number_format($service->price, 2) . ').']);
        }
        $appTz = config('app.timezone');
        $ends = \Carbon\CarbonImmutable::parse($data['ends_at'], Availability::tz());
        $starts = !empty($data['starts_at']) ? \Carbon\CarbonImmutable::parse($data['starts_at'], Availability::tz()) : null;
        if ($ends->isPast() || ($starts && $starts->gte($ends))) {
            throw ValidationException::withMessages(['ends_at' => 'La promoción debe terminar en el futuro y después de su inicio.']);
        }

        unset($data['image']);

        return array_merge($data, [
            'starts_at'    => $starts?->setTimezone($appTz),
            'ends_at'      => $ends->setTimezone($appTz),
            'members_only' => $request->boolean('members_only'),
            'is_active'    => $request->boolean('is_active'),
        ]);
    }

    private function own(BarberPromotion $promotion): void
    {
        abort_if((int) $promotion->store_id !== (int) $this->shop()->id, 403);
    }
}
