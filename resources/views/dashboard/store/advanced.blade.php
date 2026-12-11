@extends('layouts.dashboard')
@section('title', 'Dominio y avanzado')
@section('page_title', 'Dominio y avanzado')
@section('content')
@php
    $profile = \App\Support\BusinessProfile::forStore($store);
    $toggle = fn (string $model) => "<span class=\"settings-switch\" :class=\"{ 'is-on': $model }\" aria-hidden=\"true\"><span></span></span>";
@endphp
<div class="settings-page" x-data="{
    lang: {{ old('is_multilanguage_enabled', $store->is_multilanguage_enabled) ? 'true' : 'false' }},
    mto: {{ old('made_to_order_enabled', $store->made_to_order_enabled) ? 'true' : 'false' }},
    deposit: {{ (int) old('deposit_percent', $store->deposit_percent ?? 100) }},
    regions: {{ json_encode(old('distributors', $store->distributors ?? []) ?: []) }},
    addRegion() { this.regions.push({ region: '', locations: [''] }); },
}">
    <p class="mb-4"><a href="{{ route('dashboard.store.edit') }}" class="text-sm text-white/60 hover:text-white">← {{ $store->isBarbershop() ? 'Datos del negocio' : 'Mi tienda' }}</a></p>

    @if($errors->any())
        <div class="settings-errors" role="alert">
            @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('dashboard.store.advanced.update') }}" class="settings-stack settings-narrow">
        @csrf

        {{-- Dominio propio --}}
        <section class="glass-card settings-card">
            <header class="settings-head">
                <h2>Dominio propio</h2>
                <p>Usa tu propia dirección web en lugar de {{ parse_url(config('app.url'), PHP_URL_HOST) }}/tienda/{{ $store->slug }}.</p>
            </header>
            <label class="input-label" for="a-domain">Tu dominio <span class="settings-optional">opcional</span></label>
            <input id="a-domain" type="text" name="custom_domain" class="input-field" value="{{ old('custom_domain', $store->custom_domain) }}" placeholder="mitienda.com" autocapitalize="off" spellcheck="false">
            @if($store->custom_domain)
                <details class="settings-details">
                    <summary>Cómo conectarlo (DNS)</summary>
                    <p>En tu proveedor de dominio (GoDaddy, Namecheap…) crea estos registros. Puede tardar hasta 48 horas.</p>
                    <dl class="settings-dns">
                        <div><dt>A · @</dt><dd><code>{{ config('tribio.custom_domain_ip') ?: 'IP_DE_TU_SERVIDOR' }}</code></dd></div>
                        <div><dt>CNAME · www</dt><dd><code>{{ parse_url(config('app.url'), PHP_URL_HOST) }}</code></dd></div>
                    </dl>
                </details>
            @endif
        </section>

        @if($sections['madeToOrder'])
        <section class="glass-card settings-card">
            <label class="settings-toggle">
                <input type="checkbox" name="made_to_order_enabled" value="1" class="sr-only" x-model="mto">
                {!! $toggle('mto') !!}
                <span><strong>Ventas por encargo</strong>
                    @if($profile->recommendsMadeToOrder())<span class="badge badge-gold ml-1">Recomendado para {{ $profile->label() }}</span>@endif
                    <small>Para lo que haces a pedido: bordados, estampados, regalos personalizados.</small></span>
            </label>
            <div x-show="mto" x-cloak class="settings-sub">
                <p class="input-label">¿Cuánto cobras al hacer el pedido?</p>
                <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Porcentaje de adelanto">
                    @foreach([100 => 'Todo', 70 => '70%', 50 => '50%', 30 => '30%'] as $pct => $pctLabel)
                        <button type="button" @click="deposit = {{ $pct }}" class="settings-chip" :class="{ 'is-on': deposit === {{ $pct }} }" :aria-pressed="deposit === {{ $pct }}">{{ $pctLabel }}</button>
                    @endforeach
                    <input type="number" name="deposit_percent" x-model.number="deposit" min="1" max="100" class="input-field !w-20" aria-label="Otro porcentaje">
                </div>
                <p class="settings-hint">Luego, en cada producto elige «Lo hago por encargo».</p>
            </div>
        </section>
        @endif

        @if($sections['language'])
        <section class="glass-card settings-card">
            <label class="settings-toggle">
                <input type="checkbox" name="is_multilanguage_enabled" value="1" class="sr-only" x-model="lang">
                {!! $toggle('lang') !!}
                <span><strong>Español e inglés</strong><small>Muestra un selector de idioma en tu tienda.</small></span>
            </label>
        </section>
        @endif

        @if($sections['hero'])
        <section class="glass-card settings-card">
            <header class="settings-head">
                <h2>Textos de la portada</h2>
                <p>Lo primero que se lee al entrar a tu tienda.</p>
            </header>
            <div class="settings-fields">
                <div class="settings-span"><label class="input-label" for="a-badge">Etiqueta <span class="settings-optional">opcional</span></label><input id="a-badge" type="text" name="hero_badge" class="input-field" value="{{ old('hero_badge', $store->hero_badge) }}" maxlength="50" placeholder="Ej: ENVÍO EXPRESS"></div>
                <div class="settings-span"><label class="input-label" for="a-title">Título</label><input id="a-title" type="text" name="hero_title" class="input-field" value="{{ old('hero_title', $store->hero_title) }}" maxlength="100"></div>
                <div class="settings-span"><label class="input-label" for="a-sub">Subtítulo</label><textarea id="a-sub" name="hero_subtitle" class="input-field" rows="2" maxlength="200">{{ old('hero_subtitle', $store->hero_subtitle) }}</textarea></div>
            </div>
        </section>
        @elseif($sections['heroInTemplates'])
        <section class="glass-card settings-card settings-row">
            <p><strong>Textos y colores de la portada</strong><small>Se editan con vista previa en Plantillas.</small></p>
            <a href="{{ route('dashboard.plantillas.customize') }}" class="btn-secondary text-xs whitespace-nowrap">Personalizar portada →</a>
        </section>
        @endif

        @if($sections['distributors'])
        <section class="glass-card settings-card">
            <header class="settings-head">
                <h2>Distribuidores</h2>
                <p>Regiones y ciudades donde te encuentran. Se muestran en tu página de inicio.</p>
            </header>
            <div class="space-y-3">
                <template x-for="(reg, r) in regions" :key="r">
                    <div class="settings-region">
                        <div class="flex gap-2">
                            <input type="text" :name="'distributors[' + r + '][region]'" x-model="reg.region" class="input-field" placeholder="Región (Ej: América del Sur)" aria-label="Región">
                            <button type="button" @click="regions.splice(r, 1)" class="btn-ghost text-red-400" aria-label="Quitar región">✕</button>
                        </div>
                        <template x-for="(loc, l) in reg.locations" :key="l">
                            <div class="flex gap-2 mt-2 pl-4">
                                <input type="text" :name="'distributors[' + r + '][locations][' + l + ']'" x-model="reg.locations[l]" class="input-field" placeholder="Ciudad o sucursal" aria-label="Ciudad o sucursal">
                                <button type="button" @click="reg.locations.length > 1 ? reg.locations.splice(l, 1) : reg.locations[0] = ''" class="btn-ghost" aria-label="Quitar ciudad">✕</button>
                            </div>
                        </template>
                        <button type="button" @click="reg.locations.push('')" class="text-xs font-bold text-tribio-cyan mt-2 pl-4">+ Ciudad</button>
                    </div>
                </template>
            </div>
            <button type="button" @click="addRegion()" class="btn-secondary text-xs mt-3">+ Región</button>
        </section>
        @endif

        @if($sections['buildMode'])
        <section class="glass-card settings-card">
            <header class="settings-head">
                <h2>Modo de construcción</h2>
                <p>Solo para tiendas hechas a medida por un desarrollador.</p>
            </header>
            <select name="build_mode" class="input-field" aria-label="Modo de construcción">
                <option value="builder" @selected(old('build_mode', $store->build_mode) === 'builder')>Constructor visual (recomendado)</option>
                <option value="custom_code" @selected(old('build_mode', $store->build_mode) === 'custom_code')>Código a medida</option>
            </select>
        </section>
        @endif

        <div class="settings-actions">
            <button type="submit" class="btn-primary">Guardar</button>
        </div>
    </form>
</div>
@endsection
