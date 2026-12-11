@extends('layouts.dashboard')
@section('title', 'Promociones')
@section('page_title', 'Promociones')
@section('content')
@php $tz = \App\Services\Barbershop\Availability::tz(); @endphp
<div class="flex flex-wrap items-center justify-between gap-3 mb-5">
    <p class="text-white/60 text-sm">La promoción vigente aparece como banner debajo de la portada de tu página, con su cuenta regresiva.</p>
    <a href="{{ route('dashboard.barberia.promociones.create') }}" class="btn-primary">+ Nueva promoción</a>
</div>

<div class="glass-card p-2 sm:p-4">
    @forelse($promotions as $p)
        @php
            $running = $p->isRunning();
            $state = !$p->is_active ? ['Pausada', 'badge-gray'] : ($p->ends_at->isPast() ? ['Terminó', 'badge-gray'] : ($running ? ['En tu página', 'badge-green'] : ['Programada', 'badge-blue']));
        @endphp
        <div class="flex flex-wrap items-center gap-3 p-3" style="border-bottom:1px solid rgba(127,127,127,.12)">
            @if($p->image_url)<img src="{{ $p->image_url }}" alt="" class="w-14 h-14 rounded-xl object-cover">@else<span class="w-14 h-14 rounded-xl grid place-items-center text-xl" style="background:rgba(56,189,248,.12)">🏷️</span>@endif
            <div class="flex-1 min-w-[200px]">
                <p class="text-white font-semibold">{{ $p->title }} <span class="badge {{ $state[1] }} ml-1">{{ $state[0] }}</span>@if($p->members_only)<span class="badge badge-purple ml-1">👑 Solo club</span>@endif</p>
                <p class="text-white/60 text-sm">{{ $p->service?->name }} · <s>S/ {{ number_format((float) $p->service?->price, 2) }}</s> <b>S/ {{ number_format($p->promo_price, 2) }}</b> (-{{ $p->discountPercent() }}%)</p>
                <p class="text-white/40 text-xs">
                    {{ $p->starts_at ? 'Desde ' . $p->starts_at->copy()->setTimezone($tz)->locale('es')->isoFormat('D MMM, HH:mm') . ' · ' : '' }}Hasta {{ $p->ends_at->copy()->setTimezone($tz)->locale('es')->isoFormat('D MMM YYYY, HH:mm') }} · {{ $p->appointments_count }} reserva(s)
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <form method="POST" action="{{ route('dashboard.barberia.promociones.toggle', $p) }}">@csrf<button class="btn-ghost">{{ $p->is_active ? 'Pausar' : 'Activar' }}</button></form>
                <a href="{{ route('dashboard.barberia.promociones.edit', $p) }}" class="btn-ghost">Editar</a>
                <form method="POST" action="{{ route('dashboard.barberia.promociones.destroy', $p) }}" onsubmit="return confirm('¿Eliminar esta promoción?')">@csrf @method('DELETE')<button class="btn-ghost text-red-400">Eliminar</button></form>
            </div>
        </div>
    @empty
        <div class="text-center py-12">
            <p class="text-4xl mb-2">🏷️</p>
            <p class="text-white font-semibold">Aún no tienes promociones</p>
            <p class="text-white/50 text-sm">Crea una para llenar los días flojos: aparece en tu página con cuenta regresiva.</p>
        </div>
    @endforelse
</div>
@endsection
