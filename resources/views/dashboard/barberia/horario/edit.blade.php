@extends('layouts.dashboard')
@section('title', 'Horario y reservas')
@section('page_title', 'Horario y reservas')
@section('content')
@if($errors->any())
<div class="p-3 mb-4 rounded-xl bg-red-500/10 border border-red-500/20 text-red-400 text-sm">
    @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
</div>
@endif

<div class="grid xl:grid-cols-2 gap-5">
    {{-- Horario semanal --}}
    <form method="POST" action="{{ route('dashboard.barberia.horario.update') }}" class="glass-card p-6 space-y-3">
        @csrf @method('PUT')
        <div>
            <h2 class="text-white font-bold text-lg">Horario de atención</h2>
            <p class="text-white/50 text-sm">Tus horas normales de cada semana. Usa el segundo turno si cierras para almorzar.</p>
        </div>
        @foreach(\App\Models\BarberHour::DAYS as $num => $name)
            @php
                $rows = $hours->get($num, collect())->values();
                $open = old("days.$num.open", $rows->isNotEmpty());
            @endphp
            <div class="rounded-xl p-3" style="background:rgba(255,255,255,.03);border:1px solid rgba(255,255,255,.06)" x-data="{ open: {{ $open ? 'true' : 'false' }}, split: {{ $rows->count() > 1 ? 'true' : 'false' }} }">
                <div class="flex flex-wrap items-center gap-3">
                    <label class="flex items-center gap-2 w-32 text-white font-medium">
                        <input type="checkbox" name="days[{{ $num }}][open]" value="1" x-model="open"> {{ $name }}
                    </label>
                    <template x-if="open">
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <input type="time" name="days[{{ $num }}][windows][0][opens]" value="{{ old("days.$num.windows.0.opens", $rows->get(0)?->opens() ?? '10:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} abre">
                            <span class="text-white/40">a</span>
                            <input type="time" name="days[{{ $num }}][windows][0][closes]" value="{{ old("days.$num.windows.0.closes", $rows->get(0)?->closes() ?? '20:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} cierra">
                            <template x-if="split">
                                <span class="flex items-center gap-2">
                                    <span class="text-white/40">y</span>
                                    <input type="time" name="days[{{ $num }}][windows][1][opens]" value="{{ old("days.$num.windows.1.opens", $rows->get(1)?->opens() ?? '15:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} segundo turno abre">
                                    <span class="text-white/40">a</span>
                                    <input type="time" name="days[{{ $num }}][windows][1][closes]" value="{{ old("days.$num.windows.1.closes", $rows->get(1)?->closes() ?? '21:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} segundo turno cierra">
                                </span>
                            </template>
                            <button type="button" class="text-xs text-tribio-cyan underline" @click="split = !split" x-text="split ? 'Quitar 2.º turno' : '+ 2.º turno'"></button>
                        </div>
                    </template>
                    <span x-show="!open" class="text-white/40 text-sm">Cerrado</span>
                </div>
            </div>
        @endforeach
        <button type="submit" class="btn-primary">Guardar horario</button>
    </form>

    <div class="space-y-5">
        {{-- Horas libres / extra --}}
        <form method="POST" action="{{ route('dashboard.barberia.horario.blocks.store') }}" class="glass-card p-6 space-y-3"
              x-data="{ kind: '{{ old('kind', 'closed') }}', allDay: {{ old('all_day') ? 'true' : 'false' }}, weekly: {{ old('weekly') ? 'true' : 'false' }} }">
            @csrf
            <div>
                <h2 class="text-white font-bold text-lg">Mis horas libres</h2>
                <p class="text-white/50 text-sm">Bloquea horas en que no atiendes (almuerzo, un trámite, vacaciones) o abre horas extra fuera de tu horario.</p>
            </div>
            <div class="flex gap-2">
                <label class="btn-ghost py-1 px-3 text-sm cursor-pointer" :class="kind === 'closed' && 'ring-2 ring-sky-400'"><input type="radio" name="kind" value="closed" x-model="kind" class="sr-only"> No atiendo</label>
                <label class="btn-ghost py-1 px-3 text-sm cursor-pointer" :class="kind === 'open' && 'ring-2 ring-sky-400'"><input type="radio" name="kind" value="open" x-model="kind" class="sr-only"> Abrir horas extra</label>
            </div>
            <div class="grid sm:grid-cols-2 gap-3">
                <div>
                    <label class="input-label" for="b-date">Fecha</label>
                    <input id="b-date" type="date" name="date" min="{{ $today }}" value="{{ old('date', $today) }}" class="input-field" required>
                </div>
                <div x-show="!weekly">
                    <label class="input-label" for="b-end-date">Hasta (opcional, varios días)</label>
                    <input id="b-end-date" type="date" name="end_date" min="{{ $today }}" value="{{ old('end_date') }}" class="input-field">
                </div>
                <div x-show="!allDay">
                    <label class="input-label" for="b-start">Desde</label>
                    <input id="b-start" type="time" name="start_time" value="{{ old('start_time', '13:00') }}" class="input-field">
                </div>
                <div x-show="!allDay">
                    <label class="input-label" for="b-end">Hasta</label>
                    <input id="b-end" type="time" name="end_time" value="{{ old('end_time', '15:00') }}" class="input-field">
                </div>
            </div>
            <div class="flex flex-wrap gap-5 text-sm text-white/80">
                <label class="flex items-center gap-2"><input type="checkbox" name="all_day" value="1" x-model="allDay"> Todo el día</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="weekly" value="1" x-model="weekly"> Repetir cada semana</label>
            </div>
            <div x-show="weekly">
                <label class="input-label" for="b-until">Repetir hasta (vacío = siempre)</label>
                <input id="b-until" type="date" name="repeat_until" min="{{ $today }}" value="{{ old('repeat_until') }}" class="input-field">
            </div>
            <div>
                <label class="input-label" for="b-reason">Motivo (solo lo ves tú)</label>
                <input id="b-reason" type="text" name="reason" maxlength="120" value="{{ old('reason') }}" class="input-field" placeholder="Ej: Almuerzo, feriado, capacitación">
            </div>
            <button type="submit" class="btn-primary" x-text="kind === 'closed' ? 'Bloquear horas' : 'Abrir horas extra'"></button>

            @if($blocks->isNotEmpty())
            <div class="pt-3 border-t" style="border-color:rgba(255,255,255,.06)">
                <p class="text-white/60 text-xs uppercase tracking-wider mb-2">Programadas</p>
                @foreach($blocks as $block)
                    <div class="flex items-center gap-3 py-2 text-sm">
                        <span class="badge {{ $block->kind === 'open' ? 'badge-gold' : '' }}">{{ $block->kind === 'open' ? 'Extra' : 'Libre' }}</span>
                        <span class="flex-1 text-white/80">{{ $block->describe() }}@if($block->reason) <span class="text-white/40">· {{ $block->reason }}</span>@endif</span>
                        <button type="submit" form="del-block-{{ $block->id }}" class="text-red-400 text-xs underline">Quitar</button>
                    </div>
                @endforeach
            </div>
            @endif
        </form>
        @foreach($blocks as $block)
            <form id="del-block-{{ $block->id }}" method="POST" action="{{ route('dashboard.barberia.horario.blocks.destroy', $block) }}" class="hidden">@csrf @method('DELETE')</form>
        @endforeach

        {{-- Reglas de reserva --}}
        <form method="POST" action="{{ route('dashboard.barberia.horario.settings') }}" class="glass-card p-6 space-y-3">
            @csrf @method('PUT')
            <div>
                <h2 class="text-white font-bold text-lg">Reglas de reserva en línea</h2>
                <p class="text-white/50 text-sm">Cómo se reparten los turnos en tu página.</p>
            </div>
            <div class="grid sm:grid-cols-2 gap-3">
                <div>
                    <label class="input-label" for="s-cap">Clientes atendidos a la vez</label>
                    <input id="s-cap" type="number" min="1" max="20" name="capacity" value="{{ old('capacity', $settings['capacity']) }}" class="input-field">
                    <p class="text-white/40 text-xs mt-1">Sillas o barberos trabajando al mismo tiempo.</p>
                </div>
                <div>
                    <label class="input-label" for="s-step">Turnos cada</label>
                    <select id="s-step" name="slot_minutes" class="input-field">
                        @foreach([10, 15, 20, 30, 45, 60] as $m)<option value="{{ $m }}" @selected($settings['slot_minutes'] == $m)>{{ $m }} minutos</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="input-label" for="s-notice">Anticipación mínima (minutos)</label>
                    <input id="s-notice" type="number" min="0" max="2880" name="min_notice_minutes" value="{{ old('min_notice_minutes', $settings['min_notice_minutes']) }}" class="input-field">
                    <p class="text-white/40 text-xs mt-1">Ej: 60 = no se puede reservar para dentro de menos de 1 hora.</p>
                </div>
                <div>
                    <label class="input-label" for="s-ahead">Reservar hasta (días adelante)</label>
                    <input id="s-ahead" type="number" min="1" max="120" name="max_days_ahead" value="{{ old('max_days_ahead', $settings['max_days_ahead']) }}" class="input-field">
                </div>
                <div>
                    <label class="input-label" for="s-hold">Tiempo para pagar el anticipo (minutos)</label>
                    <input id="s-hold" type="number" min="5" max="120" name="hold_minutes" value="{{ old('hold_minutes', $settings['hold_minutes']) }}" class="input-field">
                    <p class="text-white/40 text-xs mt-1">El turno se aparta ese tiempo; si no paga, se libera.</p>
                </div>
            </div>
            <button type="submit" class="btn-primary">Guardar reglas</button>
        </form>

        {{-- Avisos por WhatsApp (solo avisos: confirmación, recordatorio y "te toca volver") --}}
        <div class="glass-card p-6 space-y-3">
            <h3 class="text-white font-semibold">Avisos por WhatsApp</h3>
            <p class="text-white/50 text-sm">Salen solos desde tu número de WhatsApp, solo a clientes que aceptaron recibirlos.</p>
            @unless($notices['connected'])
                <p class="text-sm text-amber-300">Conecta tu número de WhatsApp Business para enviar avisos.
                    @if(Route::has('dashboard.whatsapp.connection.edit'))<a class="underline" href="{{ route('dashboard.whatsapp.connection.edit') }}">Conectar</a>@endif</p>
            @endunless
            <ul class="space-y-2">
                @foreach($notices['items'] as $n)
                    <li class="flex items-start justify-between gap-3 text-sm">
                        <span><b class="text-white">{{ $n['name'] }}</b><br><span class="text-white/50 text-xs">{{ $n['when'] }}</span></span>
                        @php $st = $notices['connected'] ? $n['status'] : null; @endphp
                        <span class="badge {{ $st === 'APPROVED' ? 'badge-green' : ($st === 'PENDING' ? 'badge-gold' : ($st ? 'badge-red' : 'badge-gray')) }} whitespace-nowrap">
                            {{ $st === 'APPROVED' ? 'Activo' : ($st === 'PENDING' ? 'En revisión' : ($st ? 'Rechazado' : 'Apagado')) }}
                        </span>
                    </li>
                @endforeach
            </ul>
            @if($notices['connected'] && $notices['templates_ready'] && collect($notices['items'])->contains(fn ($n) => $n['status'] !== 'APPROVED'))
                <a href="{{ route('dashboard.whatsapp.templates.index') }}" class="btn-ghost inline-block text-sm">Enviar plantillas a revisión de Meta</a>
            @endif
        </div>
    </div>
</div>
@endsection
