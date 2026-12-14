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
        @include('dashboard.barberia._week', ['hours' => $hours])
        <button type="submit" class="btn-primary">Guardar horario</button>
    </form>

    <div class="space-y-5">
        {{-- Horas libres / extra --}}
        <form method="POST" action="{{ route('dashboard.barberia.horario.blocks.store') }}" class="glass-card p-6 space-y-3"
              x-data="{ kind: '{{ old('kind', 'closed') }}', allDay: {{ old('all_day') ? 'true' : 'false' }}, weekly: {{ old('weekly') ? 'true' : 'false' }} }">
            @csrf
            <div>
                <h2 class="text-white font-bold text-lg">{{ $team->isNotEmpty() ? 'Horas libres' : 'Mis horas libres' }}</h2>
                <p class="text-white/50 text-sm">Bloquea horas en que no atiendes (almuerzo, un trámite, vacaciones) o abre horas extra fuera de tu horario.</p>
            </div>
            @if($team->isNotEmpty())
            <div>
                <label class="input-label" for="b-barber">¿Para quién?</label>
                <select id="b-barber" name="barber_id" class="input-field">
                    <option value="">Todo el local</option>
                    @foreach($team as $member)<option value="{{ $member->id }}" @selected((int) old('barber_id') === $member->id)>{{ $member->name }}</option>@endforeach
                </select>
            </div>
            @endif
            <div class="flex gap-2">
                <label class="btn-ghost py-1 px-3 text-sm cursor-pointer" :class="kind === 'closed' && 'ring-2 ring-amber-500'"><input type="radio" name="kind" value="closed" x-model="kind" class="sr-only"> No atiendo</label>
                <label class="btn-ghost py-1 px-3 text-sm cursor-pointer" :class="kind === 'open' && 'ring-2 ring-amber-500'"><input type="radio" name="kind" value="open" x-model="kind" class="sr-only"> Abrir horas extra</label>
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
                        <span class="flex-1 text-white/80">@if($block->barber)<strong class="text-white">{{ $block->barber->name }}:</strong> @endif{{ $block->describe() }}@if($block->reason) <span class="text-white/40">· {{ $block->reason }}</span>@endif</span>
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
                @if($team->isNotEmpty())
                    <input type="hidden" name="capacity" value="{{ $settings['capacity'] }}">
                    <div>
                        <p class="input-label">Clientes atendidos a la vez</p>
                        <p class="text-white text-sm font-semibold">{{ $team->count() }} — uno por barbero</p>
                        <p class="text-white/40 text-xs mt-1">Lo define tu equipo en <a href="{{ route('dashboard.barberia.barberos.index') }}" class="underline">Barberos</a>.</p>
                    </div>
                @else
                <div>
                    <label class="input-label" for="s-cap">Clientes atendidos a la vez</label>
                    <input id="s-cap" type="number" min="1" max="20" name="capacity" value="{{ old('capacity', $settings['capacity']) }}" class="input-field">
                    <p class="text-white/40 text-xs mt-1">Sillas trabajando al mismo tiempo.@if(\App\Services\Barbershop\BarbershopSchema::barbersReady()) Si tienes equipo, mejor agrega a cada uno en <a href="{{ route('dashboard.barberia.barberos.index') }}" class="underline">Barberos</a>.@endif</p>
                </div>
                @endif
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
            @unless($notices['connected'] || $notices['linked']['status'] === 'open')
                <p class="text-sm text-amber-300">Conecta tu número de WhatsApp Business para enviar avisos.
                    @if(Route::has('dashboard.whatsapp.connection.edit'))<a class="underline" href="{{ route('dashboard.whatsapp.connection.edit') }}">Conectar</a>@endif</p>
            @endunless
            <ul class="space-y-2">
                @foreach($notices['items'] as $n)
                    <li class="flex items-start justify-between gap-3 text-sm">
                        <span><b class="text-white">{{ $n['name'] }}</b><br><span class="text-white/50 text-xs">{{ $n['when'] }}</span></span>
                        @php $st = $notices['connected'] || $n['status'] === 'LINKED' ? $n['status'] : null; @endphp
                        @if($n['status'] === 'OFF')
                            <span class="badge badge-gray whitespace-nowrap">Apagado</span>
                        @else
                        <span class="badge {{ in_array($st, ['APPROVED', 'LINKED'], true) ? 'badge-green' : ($st === 'PENDING' ? 'badge-gold' : ($st ? 'badge-red' : 'badge-gray')) }} whitespace-nowrap">
                            {{ $st === 'LINKED' ? 'Activo · tu WhatsApp' : ($st === 'APPROVED' ? 'Activo' : ($st === 'PENDING' ? 'En revisión' : ($st ? 'Rechazado' : 'Apagado'))) }}
                        </span>
                        @endif
                    </li>
                @endforeach
            </ul>

            {{-- Un solo recordatorio: el dueño elige cuándo (o ninguno). La confirmación sale siempre, apenas la cita queda confirmada. --}}
            <form method="POST" action="{{ route('dashboard.barberia.horario.reminder') }}" class="border-t border-white/10 pt-4 flex flex-wrap items-end gap-3">
                @csrf @method('PUT')
                <div class="flex-1 min-w-[200px]">
                    <label class="input-label" for="s-reminder">Recordatorio por WhatsApp</label>
                    <select id="s-reminder" name="reminder_minutes" class="input-field">
                        @foreach($notices['reminder_options'] as $minutes => $label)
                            <option value="{{ $minutes }}" @selected((int) old('reminder_minutes', $notices['reminder']) === (int) $minutes)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="text-white/40 text-xs mt-1">Se envía uno solo por cita. Si el cliente reservó o pagó poco antes, no se le repite: la confirmación ya le dio la fecha y la hora.</p>
                    @error('reminder_minutes')<p class="text-sm text-red-300">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="btn-primary text-sm">Guardar</button>
            </form>
            @if($notices['connected'] && $notices['templates_ready'] && collect($notices['items'])->contains(fn ($n) => $n['status'] !== 'APPROVED'))
                <a href="{{ route('dashboard.whatsapp.templates.index') }}" class="btn-ghost inline-block text-sm">Enviar plantillas a revisión de Meta</a>
            @endif

            @if($notices['linked']['available'])
                @php $l = $notices['linked']; @endphp
                <div class="border-t border-white/10 pt-4 space-y-3" x-data="linkedWhatsapp(@js(route('dashboard.barberia.horario.whatsapp.show')), @js((bool) session('linking')))">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <b class="text-white text-sm">Avisos desde tu propio WhatsApp</b>
                            <p class="text-white/50 text-xs">Sin costo por mensaje. La confirmación y el recordatorio salen desde tu número, como si los escribieras tú, y tus clientes te responden en tu chat de siempre.</p>
                        </div>
                        <span class="badge {{ $l['status'] === 'open' ? 'badge-green' : ($l['status'] === 'pending' ? 'badge-gold' : ($l['status'] === 'close' ? 'badge-red' : 'badge-gray')) }} whitespace-nowrap">
                            {{ $l['status'] === 'open' ? 'Conectado' : ($l['status'] === 'pending' ? 'Falta escanear' : ($l['status'] === 'close' ? 'Desconectado' : 'Sin conectar')) }}
                        </span>
                    </div>

                    @if($l['status'] === 'open')
                        <p class="text-sm text-emerald-300">Conectado{{ $l['phone'] ? ': +' . $l['phone'] : '' }}. Solo se envían estos dos avisos; Tribio no lee ni guarda tus chats.</p>
                        @if($l['owner'])
                            <form method="POST" action="{{ route('dashboard.barberia.horario.whatsapp.destroy') }}" onsubmit="return confirm('¿Desvincular tu WhatsApp? Dejarán de salir los avisos desde tu número.')">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn-ghost text-sm">Desconectar mi WhatsApp</button>
                            </form>
                        @endif
                    @else
                        @if($l['status'] === 'close' && $l['error'])
                            <p class="text-sm text-amber-300">{{ $l['error'] }}</p>
                        @endif
                        @if($l['owner'])
                            @if($l['status'] === 'pending')
                                <button type="button" class="btn-primary text-sm" @click="open()">Ver código QR</button>
                            @endif
                            <form method="POST" action="{{ route('dashboard.barberia.horario.whatsapp.store') }}" class="space-y-2">
                                @csrf
                                <ul class="list-disc pl-5 text-xs text-white/60 space-y-1">
                                    <li>Es una conexión no oficial (como WhatsApp Web). WhatsApp podría restringir o bloquear tu número y Tribio no puede evitarlo. Activa la copia de seguridad de tus chats.</li>
                                    <li>Solo salen dos avisos: la confirmación y un recordatorio (a la hora que elijas arriba), y solo a clientes que aceptaron recibirlos. Nunca promociones.</li>
                                    <li>Tribio no lee ni guarda tus chats ni tus contactos: solo envía estos avisos.</li>
                                    <li>Puedes desconectarlo cuando quieras desde aquí o desde tu celular (Dispositivos vinculados).</li>
                                </ul>
                                <label class="flex items-start gap-2 text-sm text-white/80">
                                    <input type="checkbox" name="accept" value="1" required class="mt-1 shrink-0">
                                    <span>Entiendo los riesgos y autorizo a Tribio a enviar estos dos avisos desde mi número de WhatsApp.</span>
                                </label>
                                @error('accept')<p class="text-sm text-red-300">{{ $message }}</p>@enderror
                                @error('linked')<p class="text-sm text-red-300">{{ $message }}</p>@enderror
                                <button type="submit" class="{{ $l['status'] === 'pending' ? 'btn-ghost' : 'btn-primary' }} text-sm">{{ $l['status'] ? 'Generar un código nuevo' : 'Conectar mi WhatsApp' }}</button>
                            </form>
                        @else
                            <p class="text-sm text-white/50">Solo el dueño del negocio puede conectar su WhatsApp.</p>
                        @endif
                    @endif
                    <p class="text-white/30 text-[11px]">Esta función usa Evolution API, software de código abierto.</p>

                    <div x-show="show" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4" @keydown.escape.window="close()">
                        <div class="glass-card p-6 w-full max-w-sm space-y-4 text-center" @click.outside="close()">
                            <template x-if="status !== 'open'">
                                <div class="space-y-3">
                                    <h4 class="text-white font-semibold">Escanea con tu WhatsApp</h4>
                                    <ol class="text-left text-xs text-white/60 list-decimal pl-5 space-y-1">
                                        <li>Abre WhatsApp en tu celular.</li>
                                        <li>Toca ⋮ (Android) o Configuración (iPhone) → <b>Dispositivos vinculados</b> → <b>Vincular un dispositivo</b>.</li>
                                        <li>Apunta la cámara a este código.</li>
                                    </ol>
                                    <div class="bg-white rounded-xl p-3 mx-auto w-64 h-64 flex items-center justify-center">
                                        <img x-show="qr" :src="qr" alt="Código QR para vincular WhatsApp" class="w-full h-full">
                                        <span x-show="!qr" class="text-gray-500 text-sm">Generando código…</span>
                                    </div>
                                    <p class="text-white/40 text-[11px]">El código cambia cada pocos segundos; se actualiza solo.</p>
                                </div>
                            </template>
                            <template x-if="status === 'open'">
                                <div class="space-y-2">
                                    <h4 class="text-white font-semibold">¡Listo! Tu WhatsApp quedó conectado ✅</h4>
                                    <p class="text-white/60 text-sm" x-show="phone" x-text="'Número: +' + phone"></p>
                                </div>
                            </template>
                            <button type="button" class="btn-ghost text-sm" @click="close()" x-text="status === 'open' ? 'Listo' : 'Cerrar'"></button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
function linkedWhatsapp(url, autoOpen) {
    return {
        show: false, qr: null, status: null, phone: null, timer: null,
        init() { if (autoOpen) this.open(); },
        open() {
            this.show = true;
            this.poll();
            clearInterval(this.timer);
            this.timer = setInterval(() => this.poll(), 4000);
        },
        close() {
            clearInterval(this.timer);
            this.show = false;
            if (this.status === 'open') location.reload();
        },
        async poll() {
            try {
                const res = await fetch(url, { headers: { Accept: 'application/json' } });
                if (!res.ok) return;
                const data = await res.json();
                this.status = data.status;
                this.phone = data.phone;
                if (data.qr) this.qr = data.qr;
                if (data.status === 'open') clearInterval(this.timer);
            } catch (e) {}
        },
    };
}
</script>
@endpush
