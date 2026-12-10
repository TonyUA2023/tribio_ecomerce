@extends('layouts.dashboard')
@section('title', 'Servicios')
@section('page_title', 'Servicios')
@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <p class="text-white/60 text-sm">Lo que tus clientes pueden reservar en tu página: precio, duración y anticipo.</p>
    <a href="{{ route('dashboard.barberia.servicios.create') }}" class="btn-primary">+ Nuevo servicio</a>
</div>

<div class="glass-card overflow-hidden">
    @forelse($services as $service)
    <div class="flex flex-wrap items-center gap-4 p-4 border-b" style="border-color:rgba(255,255,255,0.05);{{ $service->is_active ? '' : 'opacity:.55' }}">
        <div class="flex flex-col gap-1">
            <form method="POST" action="{{ route('dashboard.barberia.servicios.move', $service) }}">@csrf<input type="hidden" name="direction" value="up"><button class="btn-ghost py-0 px-2 text-xs" aria-label="Subir {{ $service->name }}" @disabled($loop->first)>▲</button></form>
            <form method="POST" action="{{ route('dashboard.barberia.servicios.move', $service) }}">@csrf<input type="hidden" name="direction" value="down"><button class="btn-ghost py-0 px-2 text-xs" aria-label="Bajar {{ $service->name }}" @disabled($loop->last)>▼</button></form>
        </div>
        @if($service->image_url)
            <img src="{{ $service->image_url }}" alt="" class="w-14 h-14 rounded-xl object-cover">
        @else
            <span class="w-14 h-14 rounded-xl grid place-items-center text-xl" style="background:rgba(56,189,248,.12)">{{ ['scissors' => '✂️', 'clipper' => '💈', 'beard' => '🧔', 'razor' => '🪒', 'crown' => '👑'][$service->icon] ?? '✂️' }}</span>
        @endif
        <div class="flex-1 min-w-[200px]">
            <p class="text-white font-semibold">{{ $service->name }}
                @if($service->is_popular)<span class="badge badge-gold ml-1">Más pedido</span>@endif
                @unless($service->is_active)<span class="badge ml-1">Oculto</span>@endunless
            </p>
            <p class="text-white/50 text-xs mt-1">
                {{ $service->duration_minutes }} min ·
                Anticipo S/ {{ number_format($service->depositAmount(), 2) }}{{ $service->deposit_type === 'percent' ? ' (' . rtrim(rtrim($service->deposit_value, '0'), '.') . '%)' : '' }}
                @if($service->return_after_days) · Recordar volver a los {{ $service->return_after_days }} días @endif
                · {{ $service->appointments_count }} citas
            </p>
        </div>
        <p class="text-white text-lg font-bold">S/ {{ number_format($service->price, 2) }}</p>
        <div class="flex items-center gap-2">
            <form method="POST" action="{{ route('dashboard.barberia.servicios.toggle', $service) }}">@csrf
                <button class="btn-ghost py-1 px-3 text-xs">{{ $service->is_active ? 'Ocultar' : 'Mostrar' }}</button>
            </form>
            <a href="{{ route('dashboard.barberia.servicios.edit', $service) }}" class="btn-ghost py-1 px-3 text-xs">Editar</a>
            <form method="POST" action="{{ route('dashboard.barberia.servicios.destroy', $service) }}" onsubmit="return confirm('¿Eliminar {{ addslashes($service->name) }}? Si tiene citas, solo se ocultará.')">
                @csrf @method('DELETE')
                <button type="submit" class="btn-ghost py-1 px-3 text-xs text-red-400">Eliminar</button>
            </form>
        </div>
    </div>
    @empty
    <div class="text-center py-12 text-white/50">
        <p class="mb-3">Aún no tienes servicios. Agrega tu primer corte para que tus clientes puedan reservar.</p>
        <a href="{{ route('dashboard.barberia.servicios.create') }}" class="btn-primary">+ Crear mi primer servicio</a>
    </div>
    @endforelse
</div>

@if($services->isNotEmpty() && $store->barberHours()->doesntExist())
<div class="glass-card p-4 mt-4 text-sm text-amber-300">
    Falta tu horario de atención: sin él no aparecen turnos para reservar.
    <a href="{{ route('dashboard.barberia.horario.edit') }}" class="underline">Configurar horario</a>
</div>
@endif
@endsection
