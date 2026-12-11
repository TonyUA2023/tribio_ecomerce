@extends('layouts.dashboard')
@section('title', 'Club de clientes')
@section('page_title', 'Club de clientes')
@section('content')
@if($errors->any())
<div class="p-3 mb-4 rounded-xl bg-red-500/10 border border-red-500/20 text-red-400 text-sm">
    @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
</div>
@endif
@php $sources = \App\Models\BarberMembership::SOURCES; @endphp

<div class="grid xl:grid-cols-3 gap-5">
    <div class="space-y-5">
        <form method="POST" action="{{ route('dashboard.barberia.club.settings') }}" class="glass-card p-6 space-y-3">
            @csrf @method('PUT')
            <div>
                <h2 class="text-white font-bold text-lg">Reglas del club</h2>
                <p class="text-white/50 text-sm">Un club exclusivo: entran quienes lo piden y tú aceptas, los que llegan a cierta cantidad de visitas, o los que agregas tú.</p>
            </div>
            <label class="flex items-center gap-2 text-white font-medium"><input type="checkbox" name="loyalty_enabled" value="1" @checked($settings['enabled'])> Club activo en mi página</label>
            <div>
                <label class="input-label" for="c-stamps">Sellos para un corte gratis</label>
                <input id="c-stamps" type="number" name="loyalty_stamps" min="2" max="30" class="input-field" value="{{ old('loyalty_stamps', $settings['stamps']) }}">
                <p class="text-white/40 text-xs mt-1">Cada visita atendida de un miembro suma un sello.</p>
            </div>
            <div>
                <label class="input-label" for="c-auto">Entran solos al llegar a… visitas</label>
                <input id="c-auto" type="number" name="loyalty_auto_after" min="0" max="100" class="input-field" value="{{ old('loyalty_auto_after', $settings['auto_after']) }}">
                <p class="text-white/40 text-xs mt-1">0 = nadie entra solo; solo por solicitud o porque tú lo agregas.</p>
            </div>
            <button class="btn-primary">Guardar reglas</button>
        </form>

        <div class="glass-card p-6 space-y-3" x-data="{ q: '', results: [], async search() { if (this.q.length < 2) { this.results = []; return; } const r = await fetch(@js(route('dashboard.barberia.agenda.customers')) + '?q=' + encodeURIComponent(this.q), { headers: { Accept: 'application/json' } }); this.results = r.ok ? (await r.json()).customers : []; } }">
            <h2 class="text-white font-bold text-lg">Agregar a alguien</h2>
            <input type="text" class="input-field" placeholder="Busca por nombre o celular…" x-model="q" @input.debounce.300ms="search()">
            <template x-for="r in results" :key="r.id">
                <form method="POST" action="{{ route('dashboard.barberia.club.members.store') }}" class="flex items-center justify-between gap-2 rounded-xl p-2" style="background:rgba(127,127,127,.06)">
                    @csrf
                    <input type="hidden" name="contact_id" :value="r.id">
                    <span class="text-white text-sm"><b x-text="r.name"></b> <span class="text-white/50" x-text="r.visits + ' visita(s)'"></span></span>
                    <button class="btn-ghost">Agregar</button>
                </form>
            </template>
        </div>
    </div>

    <div class="xl:col-span-2 space-y-5">
        @if($requests->isNotEmpty())
        <div class="glass-card p-5" style="border-color:rgba(245,158,11,.4)">
            <h2 class="text-white font-bold mb-3">Solicitudes ({{ $requests->count() }})</h2>
            @foreach($requests as $m)
                <div class="flex flex-wrap items-center gap-3 p-2">
                    <div class="flex-1"><p class="text-white font-semibold">{{ $m->contact?->name }}</p><p class="text-white/50 text-xs">{{ $m->contact?->phone_display }} · pidió entrar {{ $m->requested_at?->diffForHumans() }}</p></div>
                    <form method="POST" action="{{ route('dashboard.barberia.club.members.update', $m) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="approve"><button class="btn-primary">Aceptar</button></form>
                    <form method="POST" action="{{ route('dashboard.barberia.club.members.update', $m) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="decline"><button class="btn-ghost">Rechazar</button></form>
                </div>
            @endforeach
        </div>
        @endif

        <div class="glass-card p-5">
            <h2 class="text-white font-bold mb-3">Miembros ({{ $members->count() }})</h2>
            @forelse($members as $m)
                <div class="flex flex-wrap items-center gap-3 p-2" style="border-bottom:1px solid rgba(127,127,127,.12)" x-data="{ edit: false }">
                    <div class="flex-1 min-w-[180px]">
                        <p class="text-white font-semibold">@if($m->contact)<a href="{{ route('dashboard.clientes.show', $m->contact) }}" class="hover:underline">{{ $m->contact->name }}</a>@endif
                            @if($m->rewards)<span class="badge badge-green ml-1">🎁 {{ $m->rewards }} gratis</span>@endif</p>
                        <p class="text-white/50 text-xs">{{ $sources[$m->source] ?? $m->source }} · desde {{ $m->joined_at?->locale('es')->isoFormat('D MMM YYYY') }} · {{ $m->rewards_used }} canjeado(s)</p>
                    </div>
                    <div class="flex gap-1" aria-label="{{ $m->stamps }} de {{ $settings['stamps'] }} sellos">
                        @for($i = 1; $i <= $settings['stamps']; $i++)<span class="w-3 h-3 rounded-full" style="background:{{ $i <= $m->stamps ? '#c9a35b' : 'rgba(127,127,127,.25)' }}"></span>@endfor
                    </div>
                    <button type="button" class="btn-ghost" @click="edit = !edit">Ajustar</button>
                    <form x-show="edit" x-cloak method="POST" action="{{ route('dashboard.barberia.club.members.update', $m) }}" class="w-full flex flex-wrap items-end gap-2">
                        @csrf @method('PATCH')<input type="hidden" name="action" value="adjust">
                        <div><label class="input-label">Sellos</label><input type="number" name="stamps" min="0" max="{{ $settings['stamps'] - 1 }}" value="{{ $m->stamps }}" class="input-field w-24"></div>
                        <div><label class="input-label">Cortes gratis</label><input type="number" name="rewards" min="0" max="20" value="{{ $m->rewards }}" class="input-field w-24"></div>
                        <button class="btn-primary">Guardar</button>
                        <button form="rm-{{ $m->id }}" class="btn-ghost text-red-400 ml-auto">Sacar del club</button>
                    </form>
                    <form id="rm-{{ $m->id }}" method="POST" action="{{ route('dashboard.barberia.club.members.update', $m) }}" onsubmit="return confirm('¿Sacar a este cliente del club?')">@csrf @method('PATCH')<input type="hidden" name="action" value="remove"></form>
                </div>
            @empty
                <p class="text-white/50 text-sm py-6 text-center">Todavía no hay miembros. Acepta solicitudes, agrega a tus clientes fieles o define cuántas visitas los hacen entrar solos.</p>
            @endforelse
        </div>

        @if($candidates->isNotEmpty())
        <div class="glass-card p-5">
            <h2 class="text-white font-bold">Clientes frecuentes que aún no están</h2>
            <p class="text-white/50 text-sm mb-3">Con 3 visitas o más. Invítalos con un clic.</p>
            @foreach($candidates as $c)
                <form method="POST" action="{{ route('dashboard.barberia.club.members.store') }}" class="flex items-center justify-between gap-2 p-2">
                    @csrf<input type="hidden" name="contact_id" value="{{ $c->id }}">
                    <span class="text-white text-sm"><b>{{ $c->name }}</b> <span class="text-white/50">{{ $c->visits }} visitas</span></span>
                    <button class="btn-ghost">Agregar al club</button>
                </form>
            @endforeach
        </div>
        @endif
    </div>
</div>
@endsection
