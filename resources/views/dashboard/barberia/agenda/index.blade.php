@extends('layouts.dashboard')
@section('title', 'Agenda')
@section('page_title', 'Agenda')
@section('content')
@php
    use App\Models\Appointment;
    $badge = [
        Appointment::PENDING_PAYMENT => 'badge-gold', Appointment::CONFIRMED => 'badge-blue', Appointment::IN_SERVICE => 'badge-purple',
        Appointment::COMPLETED => 'badge-green', Appointment::NO_SHOW => 'badge-red', Appointment::CANCELLED => 'badge-gray',
    ];
    $sources = ['web' => 'Web', 'local' => 'En el local', 'phone' => 'Por teléfono'];
    $local = fn ($at) => $at->copy()->setTimezone($tz);
    $now = \App\Services\Barbershop\Availability::now();
    $prefill = [
        'date' => old('date', $day->format('Y-m-d')),
        'time' => old('time'),
        'service' => (int) old('service_id', $services->firstWhere('is_active', true)?->id),
        'name' => old('name', ''), 'phone' => old('phone', ''), 'source' => old('source', 'local'),
        'deposit' => old('deposit', 'waived'), 'method' => old('deposit_method', 'efectivo'), 'overbook' => (bool) old('overbook'),
        'open' => $errors->any() || session('error') ? true : false,
    ];
@endphp

@if($errors->any())
<div class="p-3 mb-4 rounded-xl bg-red-500/10 border border-red-500/20 text-red-400 text-sm">
    @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
</div>
@endif

<div x-data="agenda(@js($prefill))">
    {{-- Día y acciones --}}
    <div class="flex flex-col lg:flex-row lg:items-center gap-3 mb-4">
        <div class="flex items-center gap-2 lg:flex-1 min-w-0">
            <a href="{{ route('dashboard.barberia.agenda.index', ['fecha' => $day->subDay()->format('Y-m-d')]) }}" class="btn-ghost px-3 shrink-0" aria-label="Día anterior">‹</a>
            <div class="flex-1 lg:flex-none min-w-0 text-center lg:text-left">
                <p class="text-white font-bold text-lg leading-tight">{{ $isToday ? 'Hoy, ' . $day->locale('es')->isoFormat('dddd D [de] MMMM') : ucfirst($day->locale('es')->isoFormat('dddd D [de] MMMM')) }}</p>
                <p class="text-white/50 text-xs">
                    @forelse($windows as [$o, $c]){{ $loop->first ? 'Abierto ' : ' · ' }}{{ $o->format('H:i') }}–{{ $c->format('H:i') }}@empty Cerrado según tu horario @endforelse
                </p>
            </div>
            <a href="{{ route('dashboard.barberia.agenda.index', ['fecha' => $day->addDay()->format('Y-m-d')]) }}" class="btn-ghost px-3 shrink-0" aria-label="Día siguiente">›</a>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="GET" action="{{ route('dashboard.barberia.agenda.index') }}">
                <input type="date" name="fecha" value="{{ $day->format('Y-m-d') }}" class="input-field py-1.5" onchange="this.form.submit()" aria-label="Ir a una fecha">
            </form>
            @unless($isToday)<a href="{{ route('dashboard.barberia.agenda.index') }}" class="btn-ghost">Hoy</a>@endunless
            <div class="flex gap-2 ml-auto">
                <button type="button" class="btn-ghost" @click="walkIn()">Atender ahora</button>
                <button type="button" class="btn-primary" @click="openForm()">+ Nueva cita</button>
            </div>
        </div>
    </div>

    {{-- Primeros pasos de una barbería nueva --}}
    @if($setup)
    <div class="glass-card p-5 mb-5">
        <p class="text-white font-semibold mb-1">Deja lista tu barbería para recibir reservas</p>
        <p class="text-white/50 text-xs mb-3">Tus clientes reservan desde <a href="{{ $store->url }}" target="_blank" class="underline">{{ $store->url }}</a></p>
        <ol class="space-y-2">
            @foreach($setup as $i => $step)
                <li class="flex items-center gap-3 text-sm">
                    <span class="w-6 h-6 rounded-full grid place-items-center text-xs font-bold shrink-0 {{ $step['done'] ? 'bg-emerald-500 text-white' : 'border border-white/20 text-white/60' }}">{{ $step['done'] ? '✓' : $i + 1 }}</span>
                    @if(!$step['done'] && $step['url'])<a href="{{ $step['url'] }}" class="text-white hover:underline">{{ $step['text'] }} →</a>
                    @else<span class="{{ $step['done'] ? 'text-white/40 line-through' : 'text-white' }}">{{ $step['text'] }}</span>@endif
                </li>
            @endforeach
        </ol>
    </div>
    @endif

    {{-- Resumen del día --}}
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-5">
        <div class="glass-card p-4"><p class="text-white/50 text-xs">Citas del día</p><p class="text-white text-2xl font-bold">{{ $stats['count'] }}</p></div>
        <div class="glass-card p-4"><p class="text-white/50 text-xs">Por atender</p><p class="text-white text-2xl font-bold">{{ $stats['pending'] }}</p></div>
        <div class="glass-card p-4"><p class="text-white/50 text-xs">Atendidos</p><p class="text-white text-2xl font-bold">{{ $stats['done'] }}</p></div>
        <div class="glass-card p-4"><p class="text-white/50 text-xs">Cobrado hoy</p><p class="text-white text-2xl font-bold">S/ {{ number_format($stats['collected'], 2) }}</p></div>
    </div>

    {{-- Pagos Yape/Plin informados por clientes --}}
    @if($toVerify->isNotEmpty())
    <div class="glass-card p-5 mb-5" style="border-color:rgba(245,158,11,.4)">
        <h2 class="text-white font-bold">Pagos por verificar ({{ $toVerify->count() }})</h2>
        <p class="text-white/50 text-sm mb-3">Revisa en tu app que el anticipo llegó. El horario queda apartado hasta que confirmes o rechaces.</p>
        <div class="space-y-2">
            @foreach($toVerify as $a)
            <div class="flex flex-wrap items-center gap-3 rounded-xl p-3" style="background:rgba(245,158,11,.06)">
                <div class="flex-1 min-w-[220px]">
                    <p class="text-white font-semibold">{{ $a->customer_name }} · S/ {{ number_format($a->deposit_amount, 2) }} por {{ \App\Services\Payments\ManualPayments::label($a->deposit_method) ?? $a->deposit_method }}</p>
                    <p class="text-white/50 text-sm">Operación <b class="text-white/80">{{ $a->deposit_reference }}</b> · {{ $a->service_name }} · {{ $local($a->starts_at)->locale('es')->isoFormat('ddd D MMM, HH:mm') }}</p>
                </div>
                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="confirm_deposit"><button class="btn-primary">Sí llegó</button></form>
                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}" onsubmit="return confirm('¿No encontraste el pago? La reserva se cancelará y el horario quedará libre.')">@csrf @method('PATCH')<input type="hidden" name="action" value="reject_deposit"><button class="btn-ghost text-red-400">No lo encontré</button></form>
            </div>
            @endforeach
        </div>
    </div>
    @endif

    {{-- Citas del día --}}
    <div class="glass-card p-2 sm:p-4">
        @forelse($appointments as $a)
            @php
                $start = $local($a->starts_at); $end = $local($a->ends_at);
                $past = $a->ends_at->isPast();
                $waPhone = preg_replace('/\D/', '', (string) $a->customer_phone);
            @endphp
            <div class="flex flex-wrap items-start gap-3 p-3 rounded-xl {{ in_array($a->status, [Appointment::CANCELLED, Appointment::NO_SHOW]) ? 'opacity-50' : '' }}" style="border-bottom:1px solid rgba(127,127,127,.12)">
                <div class="w-16 shrink-0 text-center">
                    <p class="text-white font-bold text-lg leading-none">{{ $start->format('H:i') }}</p>
                    <p class="text-white/40 text-xs mt-1">{{ $end->format('H:i') }}</p>
                </div>
                <div class="flex-1 min-w-[200px]">
                    <p class="text-white font-semibold">
                        @if($a->contact)<a href="{{ route('dashboard.clientes.show', $a->contact) }}" class="hover:underline">{{ $a->customer_name }}</a>@else{{ $a->customer_name }}@endif
                        <span class="badge {{ $badge[$a->status] ?? 'badge-gray' }} ml-1">{{ $a->depositReported() ? 'Pago por verificar' : $a->statusLabel() }}</span>
                        @if($m = $members->get($a->contact_id))<span class="badge badge-purple ml-1" title="Club">👑 {{ $m->stamps }}/{{ $clubTarget }}{{ $m->rewards ? ' · 🎁 ' . $m->rewards : '' }}</span>@endif
                        @if($a->reward_redeemed)<span class="badge badge-green ml-1">🎁 Corte gratis</span>@endif
                    </p>
                    <p class="text-white/60 text-sm">
                        {{ $a->service_name }} · S/ {{ number_format($a->price, 2) }}
                        @if($a->deposit_paid_at) · Anticipo S/ {{ number_format($a->deposit_amount, 2) }} pagado
                        @elseif($a->deposit_amount > 0 && $a->status === Appointment::PENDING_PAYMENT) · Anticipo S/ {{ number_format($a->deposit_amount, 2) }} pendiente
                        @endif
                        @if($a->status === Appointment::COMPLETED && $a->balance_paid_at) · Cobrado ({{ $methods[$a->balance_method] ?? $a->balance_method }})@endif
                    </p>
                    <p class="text-white/40 text-xs">
                        {{ $sources[$a->source] ?? $a->source }}
                        @if($waPhone) · <a href="https://wa.me/{{ $waPhone }}" target="_blank" rel="noopener" class="hover:underline">{{ $a->customer_phone }}</a>@endif
                        @if($a->notes) · {{ $a->notes }}@endif
                        @if($a->cancel_reason) · {{ $a->cancel_reason }}@endif
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if(in_array($a->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT]) && !$a->depositReported())
                        <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="arrived"><button class="btn-primary">Llegó</button></form>
                    @endif
                    @if(in_array($a->status, [Appointment::CONFIRMED, Appointment::IN_SERVICE, Appointment::PENDING_PAYMENT]) && !$a->depositReported())
                        <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}" class="flex items-center gap-1">@csrf @method('PATCH')
                            <input type="hidden" name="action" value="complete">
                            @php $m = $members->get($a->contact_id); @endphp
                            @if($m && $m->rewards > 0 && !$a->reward_redeemed)
                                <label class="flex items-center gap-1 text-white/70 text-xs whitespace-nowrap"><input type="checkbox" name="reward" value="1"> 🎁 Usar corte gratis</label>
                            @endif
                            @if($a->balance() > 0)
                                <select name="method" class="input-field py-1.5" style="width:auto;min-width:0" aria-label="Medio de pago">
                                    @foreach($methods as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                                </select>
                            @endif
                            <button class="{{ $a->status === Appointment::IN_SERVICE ? 'btn-primary' : 'btn-ghost' }} whitespace-nowrap">{{ $a->balance() > 0 ? 'Terminar y cobrar S/ ' . number_format($a->balance(), 2) : 'Terminar' }}</button>
                        </form>
                    @endif
                    @if(in_array($a->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT]) && $past)
                        <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="no_show"><button class="btn-ghost">No vino</button></form>
                    @endif
                    @if(in_array($a->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT, Appointment::IN_SERVICE]))
                        <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}" onsubmit="const r = prompt('¿Por qué se cancela? (opcional)'); if (r === null) return false; this.reason.value = r;">@csrf @method('PATCH')
                            <input type="hidden" name="action" value="cancel"><input type="hidden" name="reason">
                            <button class="btn-ghost text-red-400">Cancelar</button>
                        </form>
                    @endif
                </div>
            </div>
        @empty
            <div class="text-center py-12">
                <p class="text-4xl mb-2">💈</p>
                <p class="text-white font-semibold">Sin citas para este día</p>
                <p class="text-white/50 text-sm">Las reservas de tu página aparecen aquí solas. También puedes agendar a quien llegue al local.</p>
            </div>
        @endforelse
    </div>

    {{-- Nueva cita: en el local (ahora u otro día) o por teléfono --}}
    <div x-show="open" x-cloak class="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-0 sm:p-4" style="background:rgba(0,0,0,.55)" @keydown.escape.window="open = false">
        <form method="POST" action="{{ route('dashboard.barberia.citas.store') }}" class="glass-card w-full sm:max-w-lg max-h-[92vh] overflow-y-auto p-6 space-y-4 rounded-b-none sm:rounded-2xl" style="background:var(--card-bg, #fff)" @click.outside="open = false">
            @csrf
            <div class="flex items-center justify-between">
                <h2 class="text-white font-bold text-lg" x-text="walkInMode ? 'Atender ahora' : 'Nueva cita'"></h2>
                <button type="button" class="btn-ghost px-3" @click="open = false" aria-label="Cerrar">✕</button>
            </div>

            <div>
                <label class="input-label">Cliente</label>
                <template x-if="contact">
                    <div class="flex items-center justify-between rounded-xl p-3" style="background:rgba(56,189,248,.08)">
                        <div><p class="text-white font-semibold" x-text="contact.name"></p><p class="text-white/50 text-xs" x-text="(contact.phone || 'Sin celular') + ' · ' + contact.visits + ' visita(s)'"></p></div>
                        <button type="button" class="btn-ghost" @click="contact = null; q = ''">Cambiar</button>
                    </div>
                </template>
                <div x-show="!contact" class="space-y-2">
                    <input type="text" class="input-field" placeholder="Busca por nombre o celular…" x-model="q" @input.debounce.300ms="search()" autocomplete="off">
                    <div x-show="results.length" class="rounded-xl overflow-hidden" style="border:1px solid rgba(127,127,127,.2)">
                        <template x-for="r in results" :key="r.id">
                            <button type="button" class="w-full text-left px-3 py-2 hover:bg-white/5" @click="pick(r)">
                                <span class="text-white font-medium" x-text="r.name"></span> <span class="text-white/50 text-xs" x-text="(r.phone || '') + ' · ' + r.visits + ' visita(s)'"></span>
                            </button>
                        </template>
                    </div>
                    <p class="text-white/50 text-xs">¿Cliente nuevo? Escribe sus datos:</p>
                    <div class="grid grid-cols-2 gap-2">
                        <input type="text" name="name" class="input-field" placeholder="Nombre" x-model="name" maxlength="80" :required="!contact">
                        <input type="tel" name="phone" class="input-field" placeholder="Celular 9XXXXXXXX" x-model="phone" inputmode="numeric" maxlength="9" @input="phone = phone.replace(/\D/g, '')">
                    </div>
                </div>
                <input type="hidden" name="contact_id" :value="contact ? contact.id : ''">
            </div>

            <div>
                <label class="input-label" for="ag-service">Servicio</label>
                <select id="ag-service" name="service_id" class="input-field" x-model.number="service">
                    @foreach($services as $s)
                        <option value="{{ $s->id }}">{{ $s->name }} · {{ $s->duration_minutes }} min · S/ {{ number_format($s->price, 2) }}{{ $s->is_active ? '' : ' (oculto)' }}</option>
                    @endforeach
                </select>
            </div>

            <div class="grid grid-cols-2 gap-2" x-show="!walkInMode">
                <div><label class="input-label" for="ag-date">Fecha</label><input id="ag-date" type="date" name="date" class="input-field" x-model="date"></div>
                <div><label class="input-label" for="ag-time">Hora</label><input id="ag-time" type="time" name="time" class="input-field" x-model="time" step="300"></div>
            </div>
            <template x-if="walkInMode"><div><input type="hidden" name="date" :value="date"><input type="hidden" name="time" :value="time">
                <p class="text-white/70 text-sm">Empieza ahora, a las <b x-text="time"></b>.</p></div></template>
            <div x-show="!walkInMode">
                <p class="text-white/50 text-xs mb-1" x-show="slots.length">Horas libres:</p>
                <p class="text-white/50 text-xs" x-show="!loading && !slots.length">No quedan horas libres ese día para este servicio. Puedes igual agendar marcando «Sobreturno».</p>
                <div class="flex flex-wrap gap-1.5">
                    <template x-for="s in slots" :key="s"><button type="button" class="badge" :class="time === s ? 'badge-blue' : ''" @click="time = s" x-text="s"></button></template>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label class="input-label" for="ag-source">¿Cómo reservó?</label>
                    <select id="ag-source" name="source" class="input-field" x-model="source"><option value="local">En el local</option><option value="phone">Por teléfono / WhatsApp</option></select>
                </div>
                <div>
                    <label class="input-label" for="ag-deposit">Anticipo</label>
                    <select id="ag-deposit" name="deposit" class="input-field" x-model="deposit"><option value="waived">Sin anticipo</option><option value="paid">Ya lo pagó</option></select>
                </div>
            </div>
            <div x-show="deposit === 'paid'">
                <label class="input-label" for="ag-method">¿Cómo pagó el anticipo?</label>
                <select id="ag-method" name="deposit_method" class="input-field" x-model="method">
                    @foreach($methods as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                </select>
            </div>
            <div><label class="input-label" for="ag-notes">Nota (opcional)</label><input id="ag-notes" type="text" name="notes" class="input-field" maxlength="300" value="{{ old('notes') }}" placeholder="Ej: degradado bajo, viene con su hijo"></div>
            <label class="flex items-center gap-2 text-white/80 text-sm"><input type="checkbox" name="overbook" value="1" x-model="overbook"> Sobreturno (agendar aunque el horario esté ocupado)</label>
            <label class="flex items-start gap-2 text-white/80 text-sm"><input type="checkbox" name="notify" value="1" class="mt-1 shrink-0" @checked(old('notify'))>
                <span>El cliente acepta recibir por WhatsApp la confirmación y el recordatorio de su cita. <span class="text-white/40">Pregúntale antes de marcarlo.</span></span></label>

            <button class="btn-primary w-full justify-center" :disabled="!canSave()">Guardar cita</button>
            <p class="text-white/40 text-xs">Guardamos solo nombre y celular del cliente para su cita, en tu lista de Clientes.</p>
        </form>
    </div>
</div>

<script>
    function agenda(init) {
        const urls = { slots: @json(route('dashboard.barberia.agenda.slots')), customers: @json(route('dashboard.barberia.agenda.customers')) };
        const pad = n => String(n).padStart(2, '0');
        return {
            ...init, walkInMode: false, slots: [], loading: false, q: '', results: [], contact: null,
            init() {
                this.$watch('service', () => this.loadSlots());
                this.$watch('date', () => this.loadSlots());
                if (this.open) this.loadSlots();
            },
            openForm() { this.walkInMode = false; this.open = true; this.loadSlots(); },
            walkIn() {
                const now = new Date(new Date().toLocaleString('en-US', { timeZone: @json($tz) }));
                this.date = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
                this.time = `${pad(now.getHours())}:${pad(Math.floor(now.getMinutes() / 5) * 5)}`;
                this.walkInMode = true; this.source = 'local'; this.open = true;
            },
            async loadSlots() {
                if (this.walkInMode || !this.service || !this.date) return;
                this.loading = true;
                try {
                    const r = await fetch(`${urls.slots}?servicio=${this.service}&fecha=${this.date}`, { headers: { Accept: 'application/json' } });
                    this.slots = r.ok ? (await r.json()).slots : [];
                } catch (e) { this.slots = []; }
                this.loading = false;
            },
            async search() {
                if (this.q.length < 2) { this.results = []; return; }
                try {
                    const r = await fetch(`${urls.customers}?q=${encodeURIComponent(this.q)}`, { headers: { Accept: 'application/json' } });
                    this.results = r.ok ? (await r.json()).customers : [];
                } catch (e) { this.results = []; }
            },
            pick(r) { this.contact = r; this.results = []; this.phone = /^9\d{8}$/.test(r.local || '') ? r.local : ''; },
            canSave() { return (this.contact || this.name.trim().length >= 2) && this.service && this.date && /^\d{2}:\d{2}$/.test(this.time || '') && (!this.phone || /^9\d{8}$/.test(this.phone)); },
        };
    }
</script>
@endsection
