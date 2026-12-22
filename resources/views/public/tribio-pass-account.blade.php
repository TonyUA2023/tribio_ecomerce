@extends('layouts.public')

@section('title', 'Mis datos | Tribio Pass')
@section('meta_description', 'Actualiza tu nombre, celular, permisos y direcciones de tu Tribio Pass.')

@push('head')
<meta name="robots" content="noindex">
<style>
    .tp-wrap { max-width: 44rem; margin: 0 auto; }
    .tp-card { background: #fff; border: 1px solid #eef0f3; border-radius: 1.5rem; padding: 1.25rem; }
    @media (min-width: 640px) { .tp-card { padding: 1.75rem; } }
    .tp-card + .tp-card { margin-top: 1.25rem; }
    .tp-h2 { font-size: 1.05rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: .5rem; }
    .tp-sub { color: #64748b; font-size: .78rem; margin-top: .25rem; line-height: 1.5; }
    .tp-form { display: grid; gap: .9rem; margin-top: 1.1rem; }
    .tp-field { display: grid; gap: .35rem; min-width: 0; }
    .tp-grid { display: grid; gap: .9rem; grid-template-columns: 1fr; }
    @media (min-width: 560px) { .tp-grid { grid-template-columns: 1fr 1fr; } }
    .tp-label { font-size: .72rem; font-weight: 700; color: #334155; }
    .tp-opt { font-weight: 500; color: #94a3b8; }
    /* 16px on phones: iOS doesn't zoom into the field. */
    .tp-input { width: 100%; min-width: 0; border: 1px solid #e2e8f0; border-radius: .85rem; padding: .7rem .85rem; font-size: 16px; color: #0f172a; background: #fff; }
    @media (min-width: 640px) { .tp-input { font-size: .875rem; } }
    .tp-input:focus { outline: none; border-color: #0ea5e9; box-shadow: 0 0 0 3px rgba(14,165,233,.15); }
    .tp-input[readonly] { background: #f8fafc; color: #64748b; }
    .tp-input[aria-invalid="true"] { border-color: #ef4444; }
    .tp-phone { display: flex; align-items: stretch; }
    .tp-phone span { display: flex; align-items: center; padding: 0 .75rem; border: 1px solid #e2e8f0; border-right: 0; border-radius: .85rem 0 0 .85rem; background: #f8fafc; color: #475569; font-size: .85rem; font-weight: 700; }
    .tp-phone .tp-input { border-radius: 0 .85rem .85rem 0; }
    .tp-err { color: #dc2626; font-size: .72rem; }
    .tp-check { display: flex; gap: .65rem; align-items: flex-start; font-size: .8rem; color: #334155; line-height: 1.45; cursor: pointer; }
    .tp-check input { width: 1.15rem; height: 1.15rem; margin-top: .1rem; flex-shrink: 0; accent-color: #0ea5e9; }
    .tp-check small { display: block; color: #64748b; font-size: .72rem; }
    .tp-types { display: flex; flex-wrap: wrap; gap: .5rem; border: 0; padding: 0; margin: 0; }
    .tp-types legend { margin-bottom: .4rem; }
    .tp-chip input { position: absolute; opacity: 0; pointer-events: none; }
    .tp-chip span { display: inline-flex; align-items: center; min-height: 2.5rem; padding: 0 .9rem; border: 1px solid #e2e8f0; border-radius: 999px; font-size: .78rem; font-weight: 700; color: #475569; cursor: pointer; }
    .tp-chip input:checked + span { border-color: #0ea5e9; background: #f0f9ff; color: #0369a1; }
    .tp-chip input:focus-visible + span { box-shadow: 0 0 0 3px rgba(14,165,233,.3); }
    .tp-actions { display: flex; justify-content: flex-end; gap: .5rem; flex-wrap: wrap; }
    .tp-btn { display: inline-flex; align-items: center; justify-content: center; min-height: 2.75rem; padding: 0 1.15rem; border-radius: .85rem; font-size: .78rem; font-weight: 800; transition: background .15s; }
    .tp-btn-primary { background: #0ea5e9; color: #fff; }
    .tp-btn-primary:hover { background: #0284c7; }
    .tp-btn-ghost { color: #475569; background: #f1f5f9; }
    .tp-btn-ghost:hover { background: #e2e8f0; }
    .tp-btn-sm { min-height: 2.25rem; padding: 0 .8rem; font-size: .72rem; }
    .tp-btn-danger { color: #dc2626; background: #fef2f2; }
    .tp-btn-danger:hover { background: #fee2e2; }
    @media (max-width: 479px) { .tp-actions .tp-btn { flex: 1; } }
    .tp-alert { border-radius: .9rem; padding: .7rem .9rem; font-size: .78rem; }
    .tp-alert-ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #15803d; }
    .tp-alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; }
    .tp-addr { border: 1px solid #eef0f3; border-radius: 1.1rem; padding: 1rem; }
    .tp-addr + .tp-addr { margin-top: .75rem; }
    .tp-addr.is-default { border-color: #bae6fd; background: #f8fcff; }
    .tp-badge { display: inline-flex; align-items: center; padding: .15rem .5rem; border-radius: 999px; font-size: .62rem; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; background: #e0f2fe; color: #0369a1; }
    .tp-addr-actions { display: flex; flex-wrap: wrap; gap: .4rem; margin-top: .75rem; }
    .tp-addr-actions form { display: contents; }
    .tp-empty { text-align: center; padding: 1.5rem 1rem; border: 1px dashed #e2e8f0; border-radius: 1.1rem; color: #64748b; font-size: .8rem; }
</style>
@endpush

@section('content')
@php
    $phone = $user->phone ? preg_replace('/^\+?51/', '', preg_replace('/\D/', '', $user->phone)) : '';
    $profileErrors = $errors->getBag('default');
@endphp
<section class="relative bg-[#F6F6F6] min-h-screen pt-28 pb-20 lg:pt-36">
    <div class="container-tribio tp-wrap">

        <a href="{{ route('tribio-pass') }}" class="inline-flex items-center gap-1 text-xs font-bold text-slate-500 hover:text-slate-800 mb-4">← Mi Tribio Pass</a>
        <div class="flex items-center gap-3 mb-6">
            <div class="w-12 h-12 rounded-full bg-sky-100 text-sky-600 font-black flex items-center justify-center text-xl flex-shrink-0" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name ?: '?', 0, 1)) }}</div>
            <div class="min-w-0">
                <h1 class="text-2xl font-extrabold text-slate-900">Mis datos</h1>
                <p class="text-slate-500 text-xs">Se usan en tus reservas y compras en cualquier negocio de Tribio.</p>
            </div>
        </div>

        @if(session('status'))
            <div class="tp-alert tp-alert-ok mb-5" role="status">{{ session('status') }}</div>
        @endif

        {{-- ══════════ Datos personales y permisos ══════════ --}}
        <div class="tp-card" id="datos">
            <h2 class="tp-h2">🪪 Datos personales</h2>
            <p class="tp-sub">Tu celular es el número al que te escriben los negocios por tus reservas y pedidos.</p>

            <form method="POST" action="{{ route('tribio-pass.account.update') }}" class="tp-form" novalidate>
                @csrf
                @method('PUT')
                <div class="tp-field">
                    <label class="tp-label" for="name">Nombre y apellido</label>
                    <input id="name" name="name" required minlength="3" maxlength="80" autocomplete="name" class="tp-input"
                           value="{{ old('name', $user->name) }}" @if($profileErrors->has('name')) aria-invalid="true" aria-describedby="name-err" @endif>
                    @if($profileErrors->has('name'))<p id="name-err" class="tp-err">{{ $profileErrors->first('name') }}</p>@endif
                </div>
                <div class="tp-grid">
                    <div class="tp-field">
                        <label class="tp-label" for="phone">Celular</label>
                        <div class="tp-phone">
                            <span aria-hidden="true">+51</span>
                            <input id="phone" name="phone" required inputmode="numeric" pattern="9[0-9]{8}" maxlength="9" autocomplete="tel-national" class="tp-input" placeholder="9XXXXXXXX"
                                   value="{{ old('phone', $phone) }}" @if($profileErrors->has('phone')) aria-invalid="true" aria-describedby="phone-err" @endif>
                        </div>
                        @if($profileErrors->has('phone'))<p id="phone-err" class="tp-err">{{ $profileErrors->first('phone') }}</p>@endif
                    </div>
                    <div class="tp-field">
                        <label class="tp-label" for="email">Correo</label>
                        <input id="email" type="email" class="tp-input" value="{{ $user->email }}" readonly aria-describedby="email-help">
                        <p id="email-help" class="tp-sub" style="margin-top:0">Es tu acceso: no se puede cambiar aquí.</p>
                    </div>
                </div>

                @if($consents)
                    <div class="grid gap-3 pt-1">
                        <p class="tp-label">Permisos <span class="tp-opt">· puedes cambiarlos cuando quieras</span></p>
                        <label class="tp-check">
                            <input type="checkbox" name="whatsapp" value="1" @checked(old('whatsapp', $user->whatsapp_opt_in_at !== null))>
                            <span>Avisos de mis citas por WhatsApp
                                <small>La confirmación y un recordatorio de cada reserva. Nada de publicidad.</small></span>
                        </label>
                        <label class="tp-check">
                            <input type="checkbox" name="marketing" value="1" @checked(old('marketing', $user->marketing_opt_in_at !== null))>
                            <span>Promociones y novedades
                                <small>Ofertas de los negocios donde compras o reservas, y el aviso de «te toca volver».</small></span>
                        </label>
                    </div>
                @endif

                <div class="tp-actions">
                    <button type="submit" class="tp-btn tp-btn-primary">Guardar mis datos</button>
                </div>
            </form>
        </div>

        {{-- ══════════ Direcciones ══════════ --}}
        <div class="tp-card" id="direcciones" x-data="{ adding: {{ $errors->getBag('address')->any() ? 'true' : 'false' }}, editing: {{ collect($addresses)->first(fn ($a) => $errors->getBag('address-' . $a->id)->any())?->id ?? 'null' }} }">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="tp-h2">📍 Mis direcciones</h2>
                    <p class="tp-sub">Para tus pedidos a domicilio. La principal se elige sola al comprar.</p>
                </div>
                @if($addresses->count() < $max)
                    <button type="button" class="tp-btn tp-btn-ghost tp-btn-sm flex-shrink-0" x-show="!adding" @click="adding = true; editing = null; $nextTick(() => $refs.newAddress.querySelector('input[name=address]').focus())">+ Agregar</button>
                @endif
            </div>

            <div x-show="adding" x-cloak x-ref="newAddress" class="tp-addr mt-4" style="{{ $errors->getBag('address')->any() ? '' : 'display:none' }}">
                <p class="tp-label">Nueva dirección</p>
                @include('public.partials.tribio-pass-address-form', ['address' => null, 'action' => route('tribio-pass.addresses.store'), 'bag' => 'address', 'cancel' => 'adding = false'])
            </div>

            <div class="mt-4">
                @forelse($addresses as $address)
                    <div class="tp-addr {{ $address->is_default ? 'is-default' : '' }}">
                        <div x-show="editing !== {{ $address->id }}">
                            <div class="flex items-center gap-2 flex-wrap">
                                <p class="text-slate-900 font-bold text-sm">{{ ['casa' => '🏠', 'trabajo' => '💼'][$address->type] ?? '📍' }} {{ $address->title }}</p>
                                @if($address->is_default)<span class="tp-badge">Principal</span>@endif
                            </div>
                            <p class="text-slate-700 text-sm mt-1 break-words">{{ $address->address }}</p>
                            @if($address->reference)<p class="text-slate-500 text-xs mt-0.5 break-words">Ref.: {{ $address->reference }}</p>@endif
                            @if($address->city || $address->state)<p class="text-slate-500 text-xs mt-0.5">{{ collect([$address->city, $address->state])->filter()->join(', ') }}</p>@endif
                            @if($address->phone)<p class="text-slate-500 text-xs mt-0.5">📞 {{ $address->phone }}</p>@endif

                            <div class="tp-addr-actions">
                                <button type="button" class="tp-btn tp-btn-ghost tp-btn-sm" @click="editing = {{ $address->id }}; adding = false">Editar</button>
                                @unless($address->is_default)
                                    <form method="POST" action="{{ route('tribio-pass.addresses.default', $address->id) }}">
                                        @csrf
                                        <button type="submit" class="tp-btn tp-btn-ghost tp-btn-sm">Hacer principal</button>
                                    </form>
                                @endunless
                                <form method="POST" action="{{ route('tribio-pass.addresses.destroy', $address->id) }}" onsubmit="return confirm('¿Eliminar esta dirección?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="tp-btn tp-btn-danger tp-btn-sm">Eliminar</button>
                                </form>
                            </div>
                        </div>
                        <div x-show="editing === {{ $address->id }}" x-cloak style="display:none">
                            <p class="tp-label">Editar dirección</p>
                            @include('public.partials.tribio-pass-address-form', ['address' => $address, 'action' => route('tribio-pass.addresses.update', $address->id), 'bag' => 'address-' . $address->id, 'cancel' => 'editing = null'])
                        </div>
                    </div>
                @empty
                    <div class="tp-empty" x-show="!adding">Aún no tienes direcciones guardadas.</div>
                @endforelse
            </div>
        </div>

    </div>
</section>
@endsection
