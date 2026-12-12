<?php

namespace App\Http\Controllers\Dashboard\Barbershop;

use App\Http\Controllers\Controller;
use App\Models\BarberService;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/** Barbershop services (corte, barba…): price, duration, deposit and when the customer should come back. */
class ServiceController extends Controller
{
    private function shop(): Store
    {
        return Auth::user()->currentStore();
    }

    public function index()
    {
        $store = $this->shop();
        $services = $store->barberServices()->withCount('appointments')->get();

        return view('dashboard.barberia.servicios.index', compact('store', 'services'));
    }

    public function create()
    {
        return view('dashboard.barberia.servicios.form', ['store' => $this->shop(), 'service' => new BarberService([
            'duration_minutes' => 30, 'deposit_type' => 'fixed', 'deposit_value' => 10, 'icon' => 'scissors', 'is_active' => true, 'return_after_days' => 21,
        ])]);
    }

    public function store(Request $request)
    {
        $store = $this->shop();
        $data = $this->validated($request);
        $data['sort_order'] = (int) $store->barberServices()->max('sort_order') + 1;
        $data['image_path'] = $this->upload($request, null);
        $store->barberServices()->create($data);

        return redirect()->route('dashboard.barberia.servicios.index')->with('success', 'Servicio creado. Ya aparece en tu página para reservar.');
    }

    public function edit(BarberService $servicio)
    {
        $this->own($servicio);

        return view('dashboard.barberia.servicios.form', ['store' => $this->shop(), 'service' => $servicio]);
    }

    public function update(Request $request, BarberService $servicio)
    {
        $this->own($servicio);
        $data = $this->validated($request);
        $data['image_path'] = $this->upload($request, $servicio);
        $servicio->update($data);

        return redirect()->route('dashboard.barberia.servicios.index')->with('success', 'Servicio actualizado. Las citas ya reservadas conservan su precio.');
    }

    /** With bookings it is only switched off (they keep their history); without any it is deleted. */
    public function destroy(BarberService $servicio)
    {
        $this->own($servicio);
        if ($servicio->appointments()->exists()) {
            $servicio->update(['is_active' => false]);

            return back()->with('success', 'El servicio tiene citas registradas: lo ocultamos de tu página en lugar de borrarlo.');
        }
        if ($servicio->image_path) {
            Storage::disk('public')->delete($servicio->image_path);
        }
        $servicio->delete();

        return back()->with('success', 'Servicio eliminado.');
    }

    public function toggle(BarberService $servicio)
    {
        $this->own($servicio);
        $servicio->update(['is_active' => !$servicio->is_active]);

        return back()->with('success', $servicio->is_active ? 'Servicio visible en tu página.' : 'Servicio oculto de tu página.');
    }

    /** Drag-free reordering: move one place up or down. */
    public function move(Request $request, BarberService $servicio)
    {
        $this->own($servicio);
        $services = $this->shop()->barberServices()->get()->values();
        $index = $services->search(fn ($s) => $s->id === $servicio->id);
        $swap = $request->input('direction') === 'up' ? $index - 1 : $index + 1;
        if ($swap >= 0 && $swap < $services->count()) {
            [$a, $b] = [$services[$index], $services[$swap]];
            $services[$index] = $b;
            $services[$swap] = $a;
        }
        $services->each(fn ($s, $i) => $s->update(['sort_order' => $i + 1]));

        return back();
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name'              => 'required|string|max:80',
            'description'       => 'nullable|string|max:255',
            'icon'              => 'required|in:' . implode(',', array_keys(BarberService::ICONS)),
            'duration_minutes'  => 'required|integer|min:5|max:480',
            'price'             => 'required|numeric|min:0|max:99999',
            'deposit_type'      => 'required|in:fixed,percent',
            'deposit_value'     => 'required|numeric|min:0|max:99999',
            'return_after_days' => 'nullable|integer|min:1|max:365',
            'is_popular'        => 'nullable|boolean',
            'is_active'         => 'nullable|boolean',
            'image'             => 'nullable|image|max:4096',
        ], [], [
            'name' => 'nombre', 'duration_minutes' => 'duración', 'price' => 'precio', 'deposit_value' => 'anticipo',
            'return_after_days' => 'días para volver', 'image' => 'foto',
        ]);

        if ($data['deposit_type'] === 'percent' && $data['deposit_value'] > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['deposit_value' => 'El anticipo en porcentaje no puede pasar de 100%.']);
        }
        if ($data['deposit_type'] === 'fixed' && $data['deposit_value'] > $data['price']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['deposit_value' => 'El anticipo no puede ser mayor que el precio.']);
        }

        unset($data['image']);
        $data['is_popular'] = $request->boolean('is_popular');
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }

    private function upload(Request $request, ?BarberService $service): ?string
    {
        if ($request->boolean('remove_image') && $service?->image_path) {
            Storage::disk('public')->delete($service->image_path);

            return null;
        }
        if (!$request->hasFile('image')) {
            return $service?->image_path;
        }
        if ($service?->image_path) {
            Storage::disk('public')->delete($service->image_path);
        }

        return \App\Services\Media\ImageOptimizer::store($request->file('image'), 'barberia/' . $this->shop()->id . '/servicios', maxSide: 1600);
    }

    private function own(BarberService $service): void
    {
        abort_if((int) $service->store_id !== (int) $this->shop()->id, 403);
    }
}
