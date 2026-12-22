@extends('layouts.dashboard')
@section('title', 'Agenda')
@section('page_title', 'Agenda')
@section('compact', true)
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
        'barber' => (string) old('barber_id', $barber?->id ?? ''),
    ];
    $keep = $barber ? ['barbero' => $barber->id] : [];
    $whoseName = fn ($a) => $a->barber?->name ?? $team->first()?->name;
    $hour = (int) $now->format('G');
    $greeting = $hour < 12 ? 'Buenos días' : ($hour < 19 ? 'Buenas tardes' : 'Buenas noches');
    $firstName = \Illuminate\Support\Str::of(auth()->user()->name)->explode(' ')->first();
    // Open now? Only meaningful while looking at today.
    $openState = null;
    if ($isToday) {
        $current = collect($windows)->first(fn ($w) => $now->between($w[0], $w[1]));
        $later = collect($windows)->first(fn ($w) => $w[0]->gt($now));
        $openState = $current ? ['open', 'Abierto · cierra ' . $current[1]->format('H:i')]
            : ($later ? ['soon', 'Abre a las ' . $later[0]->format('H:i')] : ['closed', 'Cerrado por hoy']);
    }
    $tone = [
        Appointment::PENDING_PAYMENT => 'gold', Appointment::CONFIRMED => 'blue', Appointment::IN_SERVICE => 'live',
        Appointment::COMPLETED => 'done', Appointment::NO_SHOW => 'red', Appointment::CANCELLED => 'off',
    ];
    $group = fn ($status) => match ($status) {
        Appointment::COMPLETED => 'done',
        Appointment::CANCELLED, Appointment::NO_SHOW => 'off',
        default => 'todo',
    };
    $counts = $appointments->countBy(fn ($a) => $group($a->status));
    $initials = fn ($name) => \Illuminate\Support\Str::of($name)->explode(' ')->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->join('');
    $hours = fn ($minutes) => $minutes >= 60 ? rtrim(rtrim(number_format($minutes / 60, 1), '0'), '.') . ' h' : $minutes . ' min';
    $navRoutes = collect(\App\Support\DashboardNav::items($store))->pluck('route');
    $shortcuts = collect([
        ['dashboard.barberia.servicios.index', 'tag', 'Servicios', 'Precios y duración'],
        ['dashboard.barberia.horario.edit', 'clock', 'Horario y avisos', 'Atención y WhatsApp'],
        ['dashboard.clientes.index', 'users', 'Clientes', 'Historial y visitas'],
        ['dashboard.barberia.club.index', 'sparkles', 'Club', 'Sellos y premios'],
        ['dashboard.barberia.promociones.index', 'megaphone', 'Promociones', 'Ofertas en tu página'],
    ])->filter(fn ($s) => $navRoutes->contains($s[0]));
    $nowMarked = false;
@endphp

@if($errors->any())
<div class="bb-alert bb-alert-error" role="alert">
    @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
</div>
@endif

<div class="bb-agenda" x-data="agenda(@js($prefill))">
    {{-- Portada del día --}}
    <section class="bb-hero" aria-labelledby="bb-day-title">
        <div class="bb-hero-pole" aria-hidden="true"></div>
        <div class="bb-hero-main">
            <p class="bb-eyebrow">{{ $greeting }}, {{ $firstName }}@if($barber) · Agenda de {{ $barber->name }}@endif</p>
            <h1 id="bb-day-title" class="bb-hero-title">
                @if($isToday)<span>Hoy,</span> {{ $day->locale('es')->isoFormat('dddd D [de] MMMM') }}
                @else{{ ucfirst($day->locale('es')->isoFormat('dddd D [de] MMMM')) }}@endif
            </h1>
            <div class="bb-hero-meta">
                @if($openState)<span class="bb-status is-{{ $openState[0] }}"><i aria-hidden="true"></i>{{ $openState[1] }}</span>@endif
                <span class="bb-hero-hours">
                    <x-dashboard-icon name="clock"/>
                    @forelse($windows as [$o, $c]){{ $loop->first ? '' : ' · ' }}{{ $o->format('H:i') }}–{{ $c->format('H:i') }}@empty Cerrado según tu horario @endforelse
                </span>
            </div>
        </div>
        <div class="bb-hero-side">
            <div class="bb-daynav">
                <a href="{{ route('dashboard.barberia.agenda.index', ['fecha' => $day->subDay()->format('Y-m-d')] + $keep) }}" class="bb-daynav-btn" aria-label="Día anterior"><x-dashboard-icon name="chevron-left"/></a>
                <form method="GET" action="{{ route('dashboard.barberia.agenda.index') }}" class="bb-daynav-date">
                    <input type="date" name="fecha" value="{{ $day->format('Y-m-d') }}" onchange="this.form.submit()" aria-label="Ir a una fecha">
                    @if($barber)<input type="hidden" name="barbero" value="{{ $barber->id }}">@endif
                </form>
                <a href="{{ route('dashboard.barberia.agenda.index', ['fecha' => $day->addDay()->format('Y-m-d')] + $keep) }}" class="bb-daynav-btn" aria-label="Día siguiente"><x-dashboard-icon name="chevron"/></a>
                @unless($isToday)<a href="{{ route('dashboard.barberia.agenda.index', $keep) }}" class="bb-daynav-today">Hoy</a>@endunless
            </div>
            <div class="bb-hero-actions">
                <button type="button" class="bb-btn bb-btn-outline" @click="walkIn()"><x-dashboard-icon name="scissors"/>Atender ahora</button>
                <button type="button" class="bb-btn bb-btn-gold" @click="openForm()"><x-dashboard-icon name="plus"/>Nueva cita</button>
            </div>
        </div>
    </section>

    {{-- Pagos Yape/Plin informados por clientes --}}
    @if($toVerify->isNotEmpty())
    <section class="bb-verify" aria-labelledby="bb-verify-title">
        <div class="bb-verify-head">
            <span class="bb-verify-icon"><x-dashboard-icon name="wallet"/></span>
            <div>
                <h2 id="bb-verify-title">Pagos por verificar ({{ $toVerify->count() }})</h2>
                <p>Revisa en tu app que el anticipo llegó. El horario queda apartado hasta que confirmes o rechaces.</p>
            </div>
        </div>
        <div class="bb-verify-list">
            @foreach($toVerify as $a)
            <div class="bb-verify-item">
                <div class="bb-verify-text">
                    <p><strong>{{ $a->customer_name }}</strong> · S/ {{ number_format($a->deposit_amount, 2) }} por {{ \App\Services\Payments\ManualPayments::label($a->deposit_method) ?? $a->deposit_method }}</p>
                    <small>Operación <b>{{ $a->deposit_reference }}</b> · {{ $a->service_name }} · {{ $local($a->starts_at)->locale('es')->isoFormat('ddd D MMM, HH:mm') }}</small>
                    @if($proof = \App\Services\Barbershop\DepositPayments::proofUrl($a))
                        <a class="bb-proof" href="{{ $proof }}" target="_blank" rel="noopener"><img src="{{ $proof }}" alt="Captura del pago de {{ $a->customer_name }}" loading="lazy"><span>Ver captura del pago</span></a>
                    @endif
                </div>
                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="confirm_deposit"><button class="bb-btn bb-btn-dark">Sí llegó</button></form>
                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}" onsubmit="return confirm('¿No encontraste el pago? La reserva se cancelará y el horario quedará libre.')">@csrf @method('PATCH')<input type="hidden" name="action" value="reject_deposit"><button class="bb-btn bb-btn-line bb-danger">No lo encontré</button></form>
            </div>
            @endforeach
        </div>
    </section>
    @endif

    {{-- Resumen del día --}}
    <section class="bb-kpis" aria-label="Resumen del día">
        <article class="bb-kpi">
            <header><span>Citas del día</span><x-dashboard-icon name="list"/></header>
            <strong>{{ $stats['count'] }}</strong>
            @php $total = max(1, $stats['count']); @endphp
            <div class="bb-meter is-split" aria-hidden="true"><i class="is-done" style="width: {{ $stats['done'] / $total * 100 }}%"></i><i class="is-todo" style="width: {{ $stats['pending'] / $total * 100 }}%"></i></div>
            <p><b class="bb-dot-done"></b>{{ $stats['done'] }} Atendidos · <b class="bb-dot-todo"></b>{{ $stats['pending'] }} Por atender</p>
        </article>
        <article class="bb-kpi">
            <header><span>Ocupación</span><x-dashboard-icon name="trend"/></header>
            <div class="bb-kpi-ring">
                <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.5" class="bb-ring-track"/><circle cx="18" cy="18" r="15.5" class="bb-ring-fill" stroke-dasharray="{{ round($occupancy['percent'] * 0.974, 1) }} 100"/></svg>
                <strong>{{ $occupancy['percent'] }}%</strong>
            </div>
            <p>{{ $occupancy['open'] ? $hours($occupancy['booked']) . ' reservadas de ' . $hours($occupancy['open']) : 'Sin horario de atención este día' }}</p>
        </article>
        <article class="bb-kpi">
            <header><span>Cobrado hoy</span><x-dashboard-icon name="coins"/></header>
            <strong><small>S/</small> {{ number_format($stats['collected'], 2) }}</strong>
            <div class="bb-meter" aria-hidden="true"><i class="is-gold" style="width: {{ $stats['expected'] > 0 ? min(100, $stats['collected'] / $stats['expected'] * 100) : 0 }}%"></i></div>
            <p>S/ {{ number_format($stats['expected'], 2) }} en citas {{ $isToday ? 'de hoy' : 'de este día' }}</p>
        </article>
        <article class="bb-kpi bb-kpi-next">
            <header><span>{{ $next['chair'] ? 'En el sillón' : ($isToday ? 'Próximo cliente' : 'Primera cita') }}</span><x-dashboard-icon name="users"/></header>
            @php $focus = $next['chair'] ?? $next['next']; @endphp
            @if($focus)
                <div class="bb-next">
                    <span class="bb-avatar">{{ $initials($focus->customer_name) }}</span>
                    <div><strong>{{ $focus->customer_name }}</strong><small>{{ $focus->service_name }} · {{ $local($focus->starts_at)->format('H:i') }}</small></div>
                </div>
                @if($next['chair'] && $next['next'])
                    <p>Luego: {{ $next['next']->customer_name }} a las {{ $local($next['next']->starts_at)->format('H:i') }}</p>
                @elseif($isToday && !$next['chair'])
                    <p class="bb-countdown" x-data="bbCountdown({{ $focus->starts_at->getTimestamp() }})" x-text="label">{{ $local($focus->starts_at)->format('H:i') }}</p>
                @else
                    <p>{{ $sources[$focus->source] ?? $focus->source }}</p>
                @endif
            @else
                <div class="bb-next is-empty"><span class="bb-avatar">💈</span><div><strong>Sin más citas</strong><small>{{ $isToday ? 'Tienes el resto del día libre' : 'Nadie reservó este día' }}</small></div></div>
                <p><button type="button" class="bb-link" @click="walkIn()">Atender a alguien ahora →</button></p>
            @endif
        </article>
    </section>

    @if($team->count() > 1)
    <nav class="bb-team" aria-label="Agenda por barbero">
        <a href="{{ route('dashboard.barberia.agenda.index', ['fecha' => $day->format('Y-m-d')]) }}" class="{{ $barber ? '' : 'is-on' }}" @if(!$barber) aria-current="page" @endif>
            <span class="bb-team-all" aria-hidden="true">✂</span>Todo el equipo
        </a>
        @foreach($team as $member)
            <a href="{{ route('dashboard.barberia.agenda.index', ['fecha' => $day->format('Y-m-d'), 'barbero' => $member->id]) }}" class="{{ $barber?->id === $member->id ? 'is-on' : '' }}" @if($barber?->id === $member->id) aria-current="page" @endif>
                @if($member->photo_url)<img src="{{ $member->photo_url }}" alt="">@else<span aria-hidden="true">{{ $member->initials() }}</span>@endif{{ $member->name }}
            </a>
        @endforeach
    </nav>
    @endif

    <div class="bb-layout">
        {{-- Citas del día --}}
        <section class="bb-panel bb-timeline-panel" aria-labelledby="bb-list-title" x-data="{ filter: 'all' }">
            <header class="bb-panel-head">
                <div>
                    <h2 id="bb-list-title">Citas del día</h2>
                    <p>{{ $appointments->count() }} {{ $appointments->count() === 1 ? 'cita' : 'citas' }} · las reservas de tu página aparecen aquí solas</p>
                </div>
                @if($appointments->isNotEmpty())
                <div class="bb-chips" role="group" aria-label="Filtrar citas">
                    <button type="button" :class="filter === 'all' && 'is-on'" :aria-pressed="filter === 'all'" @click="filter = 'all'">Todas <span>{{ $appointments->count() }}</span></button>
                    <button type="button" :class="filter === 'todo' && 'is-on'" :aria-pressed="filter === 'todo'" @click="filter = 'todo'">Por atender <span>{{ $counts['todo'] ?? 0 }}</span></button>
                    <button type="button" :class="filter === 'done' && 'is-on'" :aria-pressed="filter === 'done'" @click="filter = 'done'">Atendidas <span>{{ $counts['done'] ?? 0 }}</span></button>
                    @if(($counts['off'] ?? 0) > 0)<button type="button" :class="filter === 'off' && 'is-on'" :aria-pressed="filter === 'off'" @click="filter = 'off'">No vinieron <span>{{ $counts['off'] }}</span></button>@endif
                </div>
                @endif
            </header>

            <div class="bb-timeline">
            @forelse($appointments as $a)
                @php
                    $start = $local($a->starts_at); $end = $local($a->ends_at);
                    $past = $a->ends_at->isPast();
                    $waPhone = preg_replace('/\D/', '', (string) $a->customer_phone);
                    $g = $group($a->status);
                    $m = $members->get($a->contact_id);
                @endphp
                @if($isToday && !$nowMarked && $a->starts_at->isFuture())
                    @php $nowMarked = true; @endphp
                    <div class="bb-now" x-show="filter === 'all'"><span>Ahora · {{ $now->format('H:i') }}</span></div>
                @endif
                <article class="bb-appt is-{{ $tone[$a->status] ?? 'off' }}" x-show="filter === 'all' || filter === '{{ $g }}'">
                    <div class="bb-appt-time"><strong>{{ $start->format('H:i') }}</strong><small>{{ $end->format('H:i') }}</small></div>
                    <div class="bb-appt-rail" aria-hidden="true"><i></i></div>
                    <div class="bb-appt-card">
                        <div class="bb-appt-main">
                            <span class="bb-avatar">{{ $initials($a->customer_name) }}</span>
                            <div class="bb-appt-info">
                                <p class="bb-appt-name">
                                    @if($a->contact)<a href="{{ route('dashboard.clientes.show', $a->contact) }}">{{ $a->customer_name }}</a>@else{{ $a->customer_name }}@endif
                                    <span class="badge {{ $badge[$a->status] ?? 'badge-gray' }}">{{ $a->depositReported() ? 'Pago por verificar' : $a->statusLabel() }}</span>
                                    @if($m)<span class="badge badge-purple" title="Club">👑 {{ $m->stamps }}/{{ $clubTarget }}{{ $m->rewards ? ' · 🎁 ' . $m->rewards : '' }}</span>@endif
                                    @if($a->promo_applied)<span class="badge badge-gold">🏷️ Promo</span>@endif
                                    @if($a->reward_redeemed)<span class="badge badge-green">🎁 Corte gratis</span>@endif
                                </p>
                                <p class="bb-appt-service">
                                    <span>{{ $a->service_name }}</span><b>S/ {{ number_format($a->price, 2) }}</b>
                                    @if($a->deposit_paid_at)<em class="is-ok">Anticipo S/ {{ number_format($a->deposit_amount, 2) }} pagado</em>
                                    @elseif($a->deposit_amount > 0 && $a->status === Appointment::PENDING_PAYMENT)<em class="is-wait">Anticipo S/ {{ number_format($a->deposit_amount, 2) }} pendiente</em>
                                    @endif
                                    @if($a->status === Appointment::COMPLETED && $a->balance_paid_at)<em class="is-ok">Cobrado ({{ $methods[$a->balance_method] ?? $a->balance_method }})</em>@endif
                                </p>
                                <p class="bb-appt-meta">
                                    @if($team->isNotEmpty() && !$barber)<span class="bb-appt-barber"><x-dashboard-icon name="scissors"/>{{ $whoseName($a) }}</span>@endif
                                    <span>{{ $sources[$a->source] ?? $a->source }}</span>
                                    @if($waPhone)<a href="https://wa.me/{{ $waPhone }}" target="_blank" rel="noopener"><x-dashboard-icon name="chat"/>{{ $a->customer_phone }}</a>@endif
                                    @if($a->notes)<span class="bb-note">“{{ $a->notes }}”</span>@endif
                                    @if($a->cancel_reason)<span>{{ $a->cancel_reason }}</span>@endif
                                </p>
                            </div>
                        </div>
                        @if(in_array($a->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT, Appointment::IN_SERVICE]))
                        <div class="bb-appt-actions">
                            @if(in_array($a->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT]) && !$a->depositReported())
                                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="arrived"><button class="bb-btn bb-btn-dark">Llegó</button></form>
                            @endif
                            @if(!$a->depositReported())
                                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}" class="bb-pay">@csrf @method('PATCH')
                                    <input type="hidden" name="action" value="complete">
                                    @if($m && $m->rewards > 0 && !$a->reward_redeemed)
                                        <label class="bb-reward"><input type="checkbox" name="reward" value="1"> 🎁 Usar corte gratis</label>
                                    @endif
                                    @if($a->balance() > 0)
                                        <select name="method" class="bb-select" aria-label="Medio de pago">
                                            @foreach($methods as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                                        </select>
                                    @endif
                                    <button class="bb-btn {{ $a->status === Appointment::IN_SERVICE ? 'bb-btn-gold' : 'bb-btn-line' }}">{{ $a->balance() > 0 ? 'Terminar y cobrar S/ ' . number_format($a->balance(), 2) : 'Terminar' }}</button>
                                </form>
                            @endif
                            @if(in_array($a->status, [Appointment::CONFIRMED, Appointment::PENDING_PAYMENT]) && $past)
                                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}">@csrf @method('PATCH')<input type="hidden" name="action" value="no_show"><button class="bb-btn bb-btn-line">No vino</button></form>
                            @endif
                            @if($team->count() > 1)
                                <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}" class="bb-reassign">@csrf @method('PATCH')
                                    <input type="hidden" name="action" value="reassign">
                                    <select name="barber_id" class="bb-select" aria-label="Pasar a otro barbero" onchange="this.form.submit()">
                                        <option value="">Pasar a…</option>
                                        @foreach($team as $member)@if($member->id !== (int) ($a->barber_id ?? $team->first()->id))<option value="{{ $member->id }}">{{ $member->name }}</option>@endif @endforeach
                                    </select>
                                </form>
                            @endif
                            <form method="POST" action="{{ route('dashboard.barberia.citas.update', $a) }}" class="bb-cancel" onsubmit="const r = prompt('¿Por qué se cancela? (opcional)'); if (r === null) return false; this.reason.value = r;">@csrf @method('PATCH')
                                <input type="hidden" name="action" value="cancel"><input type="hidden" name="reason">
                                <button class="bb-btn bb-btn-text bb-danger">Cancelar</button>
                            </form>
                        </div>
                        @endif
                    </div>
                </article>
                @if($isToday && !$nowMarked && $loop->last)
                    <div class="bb-now" x-show="filter === 'all'"><span>Ahora · {{ $now->format('H:i') }}</span></div>
                @endif
            @empty
                <div class="bb-empty">
                    <div class="bb-empty-pole" aria-hidden="true"></div>
                    <p class="bb-empty-title">Sin citas para este día</p>
                    <p>Las reservas de tu página aparecen aquí solas. También puedes agendar a quien llegue al local.</p>
                    <div class="bb-empty-actions">
                        <button type="button" class="bb-btn bb-btn-dark" @click="walkIn()">Atender ahora</button>
                        <button type="button" class="bb-btn bb-btn-line" @click="openForm()">Agendar una cita</button>
                    </div>
                </div>
            @endforelse
            </div>
        </section>

        <aside class="bb-aside" aria-label="Tu barbería">
            {{-- Primeros pasos de una barbería nueva --}}
            @if($setup)
            @php $doneSteps = collect($setup)->where('done', true)->count(); @endphp
            <section class="bb-panel bb-setup">
                <header class="bb-panel-head"><div><h2>Deja lista tu barbería para recibir reservas</h2><p>{{ $doneSteps }} de {{ count($setup) }} pasos listos</p></div></header>
                <div class="bb-meter" aria-hidden="true"><i class="is-gold" style="width: {{ $doneSteps / count($setup) * 100 }}%"></i></div>
                <ol class="bb-steps">
                    @foreach($setup as $i => $step)
                        <li class="{{ $step['done'] ? 'is-done' : '' }}">
                            <span>{{ $step['done'] ? '✓' : $i + 1 }}</span>
                            @if(!$step['done'] && $step['url'])<a href="{{ $step['url'] }}">{{ $step['text'] }} →</a>
                            @else<p>{{ $step['text'] }}</p>@endif
                        </li>
                    @endforeach
                </ol>
            </section>
            @endif

            @if($store->hasStorefront())
            <section class="bb-share" x-data="{ copied: false }">
                <p class="bb-share-kicker">Tu página de reservas</p>
                <a href="{{ $store->url }}" target="_blank" rel="noopener" class="bb-share-url">{{ preg_replace('#^https?://#', '', $store->url) }}</a>
                <div class="bb-share-actions">
                    <button type="button" class="bb-btn bb-btn-gold" @click="navigator.clipboard.writeText(@js($store->url)).then(() => { copied = true; setTimeout(() => copied = false, 2000) })" x-text="copied ? '¡Enlace copiado!' : 'Copiar enlace'">Copiar enlace</button>
                    <a href="https://wa.me/?text={{ rawurlencode('Reserva tu corte aquí: ' . $store->url) }}" target="_blank" rel="noopener" class="bb-btn bb-btn-outline"><x-dashboard-icon name="chat"/>Compartir</a>
                </div>
            </section>
            @endif

            @if($byBarber->isNotEmpty())
            <section class="bb-panel">
                <header class="bb-panel-head"><div><h2>Tu equipo {{ $isToday ? 'hoy' : 'este día' }}</h2><p>Citas y lo que suman</p></div></header>
                <ul class="bb-team-stats">
                    @foreach($byBarber as $row)
                        <li>
                            <a href="{{ route('dashboard.barberia.agenda.index', ['fecha' => $day->format('Y-m-d'), 'barbero' => $row['barber']->id]) }}">{{ $row['barber']->name }}</a>
                            <span>{{ $row['count'] }} {{ $row['count'] === 1 ? 'cita' : 'citas' }}{{ $row['done'] ? ' · ' . $row['done'] . ' atendida' . ($row['done'] === 1 ? '' : 's') : '' }}</span>
                            <b>S/ {{ number_format($row['total'], 2) }}</b>
                        </li>
                    @endforeach
                </ul>
            </section>
            @endif

            @if($byService->isNotEmpty())
            <section class="bb-panel">
                <header class="bb-panel-head"><div><h2>Servicios del día</h2><p>Lo que más te piden {{ $isToday ? 'hoy' : 'este día' }}</p></div></header>
                @php $maxCount = $byService->max('count'); @endphp
                <ul class="bb-bars">
                    @foreach($byService as $row)
                    <li>
                        <div><span>{{ $row['name'] }}</span><b>{{ $row['count'] }} · S/ {{ number_format($row['total'], 2) }}</b></div>
                        <i style="--w: {{ $row['count'] / $maxCount * 100 }}%"></i>
                    </li>
                    @endforeach
                </ul>
                @if($bySource->isNotEmpty())
                <div class="bb-sources">
                    @foreach(['web' => 'Página web', 'local' => 'En el local', 'phone' => 'Teléfono'] as $key => $label)
                        <span><b>{{ $bySource[$key] ?? 0 }}</b>{{ $label }}</span>
                    @endforeach
                </div>
                @endif
            </section>
            @endif

            @if($shortcuts->isNotEmpty())
            <section class="bb-panel">
                <header class="bb-panel-head"><div><h2>Tu barbería</h2></div></header>
                <nav class="bb-shortcuts" aria-label="Accesos rápidos">
                    @foreach($shortcuts as [$route, $icon, $label, $hint])
                    <a href="{{ route($route) }}"><span><x-dashboard-icon :name="$icon"/></span><div><strong>{{ $label }}</strong><small>{{ $hint }}</small></div><x-dashboard-icon name="chevron"/></a>
                    @endforeach
                </nav>
            </section>
            @endif
        </aside>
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
                    <div class="flex items-center justify-between rounded-xl p-3" style="background:#f8f1e3">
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

            @if($team->isNotEmpty())
            <div>
                <label class="input-label" for="ag-barber">Barbero</label>
                <select id="ag-barber" name="barber_id" class="input-field" x-model="barber">
                    <option value="">Cualquiera (el que esté libre)</option>
                    @foreach($team as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach
                </select>
            </div>
            @endif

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
                {{-- A time typed by hand that is not free: say so before saving (the server refuses it without "Sobreturno"). --}}
                <p class="text-amber-300 text-xs mt-2" x-show="takenTime()" x-cloak>Esa hora ya está ocupada<span x-show="barber"> para ese barbero</span>. Elige una de las horas libres o marca «Sobreturno».</p>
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
    function bbCountdown(ts) {
        return {
            label: '',
            init() { this.tick(); setInterval(() => this.tick(), 30000); },
            tick() {
                const min = Math.round((ts * 1000 - Date.now()) / 60000);
                if (min > 59) { const h = Math.floor(min / 60), m = min % 60; this.label = `Llega en ${h} h${m ? ' ' + m + ' min' : ''}`; }
                else if (min > 0) this.label = `Llega en ${min} min`;
                else if (min === 0) this.label = 'Llega ahora';
                else this.label = `Debió llegar hace ${-min} min`;
            },
        };
    }
    function agenda(init) {
        const urls = { slots: @json(route('dashboard.barberia.agenda.slots')), customers: @json(route('dashboard.barberia.agenda.customers')) };
        const pad = n => String(n).padStart(2, '0');
        return {
            ...init, walkInMode: false, slots: [], loading: false, q: '', results: [], contact: null,
            init() {
                this.$watch('service', () => this.loadSlots());
                this.$watch('date', () => this.loadSlots());
                this.$watch('barber', () => this.loadSlots());
                if (this.open) this.loadSlots();
            },
            openForm() { this.walkInMode = false; this.open = true; this.loadSlots(); },
            takenTime() { return !this.walkInMode && !this.loading && !this.overbook && !!this.time && !this.slots.includes(this.time); },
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
                    const r = await fetch(`${urls.slots}?servicio=${this.service}&fecha=${this.date}${this.barber ? '&barbero=' + this.barber : ''}`, { headers: { Accept: 'application/json' } });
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
