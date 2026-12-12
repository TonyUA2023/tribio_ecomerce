<?php

namespace App\Http\Controllers\Dashboard\Barbershop;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Store;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\BarbershopSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The team. A shop working alone needs nothing here; once barbers are added, each one has their own
 * agenda and customers choose who cuts their hair (or "Cualquiera").
 */
class BarberController extends Controller
{
    private function shop(): Store
    {
        abort_unless(BarbershopSchema::barbersReady(), 404);

        return Auth::user()->currentStore();
    }

    public function index()
    {
        $store = $this->shop();
        $today = Availability::now()->startOfDay();
        $appTz = config('app.timezone');
        $barbers = $store->barbers()
            ->withCount(['appointments as upcoming' => fn ($q) => $q->occupying()->where('ends_at', '>', now())])
            ->withCount(['appointments as today' => fn ($q) => $q->occupying()
                ->where('starts_at', '>=', $today->setTimezone($appTz))->where('starts_at', '<', $today->addDay()->setTimezone($appTz))])
            ->get();

        return view('dashboard.barberia.barberos.index', compact('store', 'barbers'));
    }

    public function store(Request $request)
    {
        $store = $this->shop();
        $data = $request->validate(['name' => 'required|string|max:80', 'specialty' => 'nullable|string|max:80'], [], ['name' => 'nombre']);

        $barber = DB::transaction(function () use ($store, $data) {
            $first = !$store->barbers()->exists();
            $barber = $store->barbers()->create($data + ['sort_order' => (int) $store->barbers()->max('sort_order') + 1]);
            // Upcoming appointments of the single agenda now belong to the first barber.
            if ($first) {
                $store->appointments()->whereNull('barber_id')->where('ends_at', '>', now())->update(['barber_id' => $barber->id]);
            }

            return $barber;
        });

        return redirect()->route('dashboard.barberia.barberos.index')->with('success', $store->bookingTeam()->count() > 1
            ? "{$barber->name} ya aparece en tu página: tus clientes pueden elegir con quién reservar."
            : "{$barber->name} agregado. Cuando agregues a otro barbero, tus clientes podrán elegir con quién reservar.");
    }

    public function edit(Barber $barbero)
    {
        $this->own($barbero);

        return view('dashboard.barberia.barberos.edit', [
            'store'  => $this->shop(),
            'barber' => $barbero,
            'hours'  => $barbero->hours()->get()->groupBy('weekday'),
            'shopHours' => $this->shop()->barberHours()->whereNull('staff_user_id')->whereNull('barber_id')->get()->groupBy('weekday'),
        ]);
    }

    public function update(Request $request, Barber $barbero)
    {
        $this->own($barbero);
        $store = $this->shop();
        $data = $request->validate([
            'name'      => 'required|string|max:80',
            'specialty' => 'nullable|string|max:80',
            'photo'     => 'nullable|image|max:3072',
            'own_hours' => 'nullable|boolean',
        ], [], ['name' => 'nombre', 'photo' => 'foto']);

        $ownHours = $request->boolean('own_hours');
        $rows = $ownHours ? ScheduleController::hoursFrom($request, $store, $barbero->id) : null;

        DB::transaction(function () use ($barbero, $request, $data, $ownHours, $rows) {
            $barbero->update(['name' => $data['name'], 'specialty' => $data['specialty'] ?? null, 'own_hours' => $ownHours, 'photo_path' => $this->photo($request, $barbero)]);
            if ($rows !== null) {
                $barbero->hours()->delete();
                if ($rows) {
                    \App\Models\BarberHour::insert($rows);
                }
            }
        });

        return redirect()->route('dashboard.barberia.barberos.index')->with('success', "Datos de {$barbero->name} guardados.");
    }

    /** Takes no bookings while inactive; their appointments stay where they are. */
    public function toggle(Barber $barbero)
    {
        $this->own($barbero);
        $barbero->update(['is_active' => !$barbero->is_active]);
        if ($barbero->is_active) {
            return back()->with('success', "{$barbero->name} vuelve a recibir reservas.");
        }
        $response = back()->with('success', "{$barbero->name} ya no recibe reservas.");
        if ($upcoming = $this->upcoming($barbero)) {
            $response->with('info', "Tiene {$upcoming} cita(s) próximas: pásalas a otro barbero desde la agenda.");
        }

        return $response;
    }

    /** With history it is switched off (reports keep who did each cut); with upcoming appointments, never removed. */
    public function destroy(Barber $barbero)
    {
        $this->own($barbero);
        if ($upcoming = $this->upcoming($barbero)) {
            return back()->with('error', "{$barbero->name} tiene {$upcoming} cita(s) próximas. Pásalas a otro barbero desde la agenda antes de quitarlo.");
        }
        if ($barbero->appointments()->exists()) {
            $barbero->update(['is_active' => false]);

            return back()->with('success', "{$barbero->name} tiene citas en su historial: lo desactivamos en lugar de borrarlo.");
        }
        if ($barbero->photo_path) {
            Storage::disk('public')->delete($barbero->photo_path);
        }
        $barbero->hours()->delete();
        $barbero->delete();

        return back()->with('success', 'Barbero eliminado.');
    }

    public function move(Request $request, Barber $barbero)
    {
        $this->own($barbero);
        $barbers = $this->shop()->barbers()->get()->values();
        $index = $barbers->search(fn ($b) => $b->id === $barbero->id);
        $swap = $request->input('direction') === 'up' ? $index - 1 : $index + 1;
        if ($swap >= 0 && $swap < $barbers->count()) {
            [$barbers[$index], $barbers[$swap]] = [$barbers[$swap], $barbers[$index]];
        }
        $barbers->each(fn ($b, $i) => $b->update(['sort_order' => $i + 1]));

        return back();
    }

    private function upcoming(Barber $barber): int
    {
        return $barber->appointments()->occupying()->where('ends_at', '>', now())->count();
    }

    private function photo(Request $request, Barber $barber): ?string
    {
        if ($request->boolean('remove_photo') && $barber->photo_path) {
            Storage::disk('public')->delete($barber->photo_path);

            return null;
        }
        if (!$request->hasFile('photo')) {
            return $barber->photo_path;
        }
        if ($barber->photo_path) {
            Storage::disk('public')->delete($barber->photo_path);
        }

        return \App\Services\Media\ImageOptimizer::store($request->file('photo'), 'barbers', maxSide: 600);
    }

    private function own(Barber $barber): void
    {
        abort_if((int) $barber->store_id !== (int) $this->shop()->id, 403);
    }
}
