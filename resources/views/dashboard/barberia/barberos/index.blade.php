@extends('layouts.dashboard')
@section('title', 'Barberos')
@section('page_title', 'Barberos')
@section('content')
@php $team = $barbers->where('is_active', true); @endphp
<div class="grid xl:grid-cols-[minmax(0,1fr)_340px] gap-5 items-start">
    <div class="space-y-4">
        <div class="glass-card p-5">
            @if($team->count() >= 2)
                <p class="text-white font-semibold">Tus clientes eligen con quién reservar</p>
                <p class="text-white/50 text-sm mt-1">Cada barbero tiene su propia agenda. Si el cliente elige «Cualquiera», le asignamos al que esté libre y tenga menos citas ese día.</p>
            @elseif($team->count() === 1)
                <p class="text-white font-semibold">Trabajas con un solo barbero</p>
                <p class="text-white/50 text-sm mt-1">Tu página muestra quién atiende. Agrega a otro barbero y tus clientes podrán elegir con quién reservar.</p>
            @else
                <p class="text-white font-semibold">¿Trabajas solo? No necesitas agregar nada.</p>
                <p class="text-white/50 text-sm mt-1">Tu agenda funciona tal cual. Si tienes equipo, agrega a cada barbero: tendrá su propia agenda y tus clientes podrán elegir con quién reservar.</p>
            @endif
        </div>

        @if($errors->any())
            <div class="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-red-400 text-sm">@foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach</div>
        @endif

        <div class="glass-card overflow-hidden">
            @forelse($barbers as $barber)
                <div class="flex flex-wrap items-center gap-4 p-4 border-b" style="border-color:rgba(255,255,255,0.05);{{ $barber->is_active ? '' : 'opacity:.55' }}">
                    @if($barbers->count() > 1)
                    <div class="flex flex-col gap-1">
                        <form method="POST" action="{{ route('dashboard.barberia.barberos.move', $barber) }}">@csrf<input type="hidden" name="direction" value="up"><button class="btn-ghost py-0 px-2 text-xs" aria-label="Subir a {{ $barber->name }}" @disabled($loop->first)>▲</button></form>
                        <form method="POST" action="{{ route('dashboard.barberia.barberos.move', $barber) }}">@csrf<input type="hidden" name="direction" value="down"><button class="btn-ghost py-0 px-2 text-xs" aria-label="Bajar a {{ $barber->name }}" @disabled($loop->last)>▼</button></form>
                    </div>
                    @endif
                    @if($barber->photo_url)
                        <img src="{{ $barber->photo_url }}" alt="" class="w-14 h-14 shrink-0 rounded-full object-cover">
                    @else
                        <span class="w-14 h-14 shrink-0 rounded-full grid place-items-center text-lg font-bold bb-tile bb-initials">{{ $barber->initials() }}</span>
                    @endif
                    <div class="flex-1 min-w-[180px]">
                        <p class="text-white font-semibold">{{ $barber->name }}
                            @unless($barber->is_active)<span class="badge ml-1">No recibe reservas</span>@endunless
                        </p>
                        <p class="text-white/50 text-xs mt-1">
                            {{ $barber->specialty ? $barber->specialty . ' · ' : '' }}{{ $barber->own_hours ? 'Horario propio' : 'Horario del local' }}
                            · {{ $barber->today }} {{ $barber->today === 1 ? 'cita' : 'citas' }} hoy · {{ $barber->upcoming }} próximas
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('dashboard.barberia.agenda.index', ['barbero' => $barber->id]) }}" class="btn-ghost py-1 px-3 text-xs whitespace-nowrap">Su agenda</a>
                        <a href="{{ route('dashboard.barberia.barberos.edit', $barber) }}" class="btn-ghost py-1 px-3 text-xs whitespace-nowrap">Editar</a>
                        <form method="POST" action="{{ route('dashboard.barberia.barberos.toggle', $barber) }}">@csrf
                            <button class="btn-ghost py-1 px-3 text-xs whitespace-nowrap">{{ $barber->is_active ? 'Pausar' : 'Activar' }}</button>
                        </form>
                        <form method="POST" action="{{ route('dashboard.barberia.barberos.destroy', $barber) }}" onsubmit="return confirm('¿Quitar a {{ addslashes($barber->name) }}? Si tiene historial, solo se desactiva.')">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn-ghost py-1 px-3 text-xs whitespace-nowrap text-red-400">Quitar</button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="text-center py-10 px-6 text-white/50">
                    <p class="text-3xl mb-2" aria-hidden="true">💈</p>
                    <p>Aún no agregaste barberos. Mientras tanto, tu agenda funciona como un solo barbero.</p>
                </div>
            @endforelse
        </div>
    </div>

    <form method="POST" action="{{ route('dashboard.barberia.barberos.store') }}" class="glass-card p-5 space-y-3">
        @csrf
        <div>
            <h2 class="text-white font-bold text-lg">Agregar barbero</h2>
            <p class="text-white/50 text-sm">Luego puedes ponerle foto y, si no trabaja todo el horario del local, su propio horario.</p>
        </div>
        <div>
            <label class="input-label" for="b-name">Nombre</label>
            <input id="b-name" type="text" name="name" class="input-field" value="{{ old('name') }}" required maxlength="80" placeholder="Ej: Luis">
        </div>
        <div>
            <label class="input-label" for="b-specialty">Especialidad <span class="text-white/40 font-normal">(opcional)</span></label>
            <input id="b-specialty" type="text" name="specialty" class="input-field" value="{{ old('specialty') }}" maxlength="80" placeholder="Ej: Fades y diseños">
        </div>
        <button type="submit" class="btn-primary w-full justify-center">+ Agregar</button>
    </form>
</div>
@endsection
