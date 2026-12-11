@extends('layouts.dashboard')

@section('title', 'Zonas de envío')
@section('page_title', 'Zonas de envío')

@section('content')
<div class="w-full max-w-[1600px] mx-auto space-y-6">

    @if(session('success'))
        <div class="p-4 rounded-xl bg-green-500/10 border border-green-500/20 text-green-400 font-medium">
            ✅ {{ session('success') }}
        </div>
    @endif


    @if($errors->any())
        <div class="settings-errors" role="alert">@foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach</div>
    @endif

    {{-- Reglas generales (antes en Mi tienda): una sola tarifa por país, express, envío gratis y descuento por volumen. --}}
    @php
        $supported = \App\Helpers\CurrencyHelper::supportedCountries();
        $countryCostsSaved = is_array($store->country_shipping_costs) ? $store->country_shipping_costs : [];
        $toggle = fn (string $model) => "<span class=\"settings-switch\" :class=\"{ 'is-on': $model }\" aria-hidden=\"true\"><span></span></span>";
    @endphp
    <form method="POST" action="{{ route('dashboard.shipping.settings') }}" class="glass-card settings-card" x-data="{
        countries: {{ json_encode(old('enabled_countries', $store->getEnabledCountriesList() ?? ['PE'])) }},
        on(code) { return code === 'PE' || this.countries.includes(code); },
        flip(code) { if (code === 'PE') return; const i = this.countries.indexOf(code); i > -1 ? this.countries.splice(i, 1) : this.countries.push(code); },
        express: {{ old('is_express_shipping_enabled', $store->is_express_shipping_enabled) ? 'true' : 'false' }},
        free: {{ old('free_shipping_enabled', $store->free_shipping_min_quantity || $store->free_shipping_min_amount) ? 'true' : 'false' }},
        bulk: {{ old('bulk_discount_enabled', (bool) $store->bulk_discount_min_quantity) ? 'true' : 'false' }},
    }">
        @csrf
        <header class="settings-head">
            <h2>Dónde vendes y cuánto cobras</h2>
            <p>Marca los países y, si quieres, una tarifa única para cada uno. Vacío = se usan las zonas de abajo.</p>
        </header>

        <div class="ship-countries">
            @foreach($supported as $code => $country)
                <div class="ship-country" :class="{ 'is-on': on('{{ $code }}') }">
                    <button type="button" @click="flip('{{ $code }}')" :aria-pressed="on('{{ $code }}')" @if($code === 'PE') disabled title="Tu país base" @endif>
                        <span class="text-xl">{{ $country['flag'] }}</span>
                        <span class="ship-country-name">{{ $country['name'] }}<small>{{ $country['currency'] }}</small></span>
                    </button>
                    <template x-if="on('{{ $code }}')"><input type="hidden" name="enabled_countries[]" value="{{ $code }}"></template>
                    <label class="ship-cost" x-show="on('{{ $code }}')" x-cloak>
                        <span>{{ $country['symbol'] }}</span>
                        @if($code === 'PE')
                            <input type="number" step="0.01" min="0" name="national_shipping_cost" value="{{ old('national_shipping_cost', $store->national_shipping_cost) }}" placeholder="Tarifa" aria-label="Tarifa única para todo el Perú">
                        @else
                            <input type="number" step="0.01" min="0" name="country_shipping_costs[{{ $code }}]" value="{{ old('country_shipping_costs.' . $code, $countryCostsSaved[$code] ?? '') }}" placeholder="Tarifa" aria-label="Tarifa única para {{ $country['name'] }}">
                        @endif
                    </label>
                </div>
            @endforeach
        </div>

        <div class="settings-options">
            <div>
                <label class="settings-toggle">
                    <input type="checkbox" name="is_express_shipping_enabled" value="1" class="sr-only" x-model="express">
                    {!! $toggle('express') !!}
                    <span><strong>Envío express</strong><small>El cliente puede pagar más para recibirlo antes.</small></span>
                </label>
                <div x-show="express" x-cloak class="settings-sub settings-sub--row">
                    <label class="input-label" for="sh-express">Costo (S/)</label>
                    <input id="sh-express" type="number" step="0.01" min="0" name="express_shipping_cost" class="input-field !w-32" value="{{ old('express_shipping_cost', $store->express_shipping_cost ?? '0.00') }}">
                </div>
            </div>
            <div>
                <label class="settings-toggle">
                    <input type="checkbox" name="free_shipping_enabled" value="1" class="sr-only" x-model="free">
                    {!! $toggle('free') !!}
                    <span><strong>Envío gratis</strong><small>Desde cierta cantidad de productos o monto (lo que se cumpla primero).</small></span>
                </label>
                <div x-show="free" x-cloak class="settings-sub settings-sub--row">
                    <label class="input-label" for="sh-free-q">Desde</label>
                    <input id="sh-free-q" type="number" step="1" min="1" name="free_shipping_min_quantity" class="input-field !w-24" value="{{ old('free_shipping_min_quantity', $store->free_shipping_min_quantity) }}" placeholder="3"><span class="text-white/60 text-sm">productos</span>
                    <span class="text-white/40 text-sm">o</span>
                    <span class="text-white/60 text-sm">S/</span><input type="number" step="0.01" min="0" name="free_shipping_min_amount" class="input-field !w-28" value="{{ old('free_shipping_min_amount', $store->free_shipping_min_amount) }}" placeholder="100" aria-label="Monto mínimo">
                </div>
            </div>
            <div>
                <label class="settings-toggle">
                    <input type="checkbox" name="bulk_discount_enabled" value="1" class="sr-only" x-model="bulk">
                    {!! $toggle('bulk') !!}
                    <span><strong>Descuento por volumen</strong><small>Rebaja automática cuando llevan muchos productos.</small></span>
                </label>
                <div x-show="bulk" x-cloak class="settings-sub settings-sub--row">
                    <label class="input-label" for="sh-bulk-q">Desde</label>
                    <input id="sh-bulk-q" type="number" step="1" min="1" name="bulk_discount_min_quantity" class="input-field !w-24" value="{{ old('bulk_discount_min_quantity', $store->bulk_discount_min_quantity) }}" placeholder="10"><span class="text-white/60 text-sm">productos,</span>
                    <input type="number" step="0.01" min="0" name="bulk_discount_value" class="input-field !w-24" value="{{ old('bulk_discount_value', $store->bulk_discount_value) }}" placeholder="10" aria-label="Valor del descuento">
                    <select name="bulk_discount_type" class="input-field !w-auto" aria-label="Tipo de descuento">
                        <option value="percentage" @selected(old('bulk_discount_type', $store->bulk_discount_type) !== 'fixed')>% menos</option>
                        <option value="fixed" @selected(old('bulk_discount_type', $store->bulk_discount_type) === 'fixed')>S/ menos</option>
                    </select>
                </div>
            </div>
        </div>

        <div class="settings-actions"><button type="submit" class="btn-primary">Guardar</button></div>
    </form>

    @php
        $peStates = app(\App\Services\Geo\GeoCatalog::class)->states('PE');
        $selectedCoverage = old('departments', $store->delivery_coverage ?? []);
    @endphp
    <form method="POST" action="{{ route('dashboard.delivery-coverage.update') }}" class="glass-card p-4 sm:p-6 space-y-3">
        @csrf
        <div>
            <h3 class="text-white font-bold text-sm">Cobertura de envío (Perú)</h3>
            <p class="text-xs text-white/50 mt-1">Marca los departamentos a los que envías. Si no marcas ninguno, envías a todo el país. Los compradores de otras zonas verán un aviso al pagar.</p>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
            @foreach($peStates as $dep)
                <label class="flex items-center gap-2 text-sm text-white/80"><input type="checkbox" name="departments[]" value="{{ $dep }}" @checked(in_array($dep, $selectedCoverage, true))> {{ $dep }}</label>
            @endforeach
        </div>
        <div class="max-w-xs">
            <label class="input-label">Plazo para cambios <span class="text-white/40 normal-case font-normal">(desde el día que el cliente recibe su compra)</span></label>
            <select name="exchange_hours" class="input-field">
                <option value="">No indicar plazo</option>
                @foreach([24 => '24 horas', 48 => '48 horas', 72 => '72 horas', 120 => '5 días', 168 => '7 días'] as $h => $hl)
                    <option value="{{ $h }}" @selected((int) old('exchange_hours', $store->exchange_hours) === $h)>{{ $hl }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex justify-end"><button type="submit" class="btn-primary text-sm">Guardar cobertura y cambios</button></div>
    </form>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        
        <!-- Formulario -->
        <div class="lg:col-span-1">
            <div class="glass-card p-6">
                <h3 class="text-white font-bold text-sm mb-4">Añadir Tarifa</h3>
                <form action="{{ route('dashboard.shipping.store') }}" method="POST" class="space-y-4"
                      x-data="{ country: '{{ old('country_code', 'PE') }}', state: @js(old('state', '')), states: [], loading: false,
                                async load() {
                                    this.states = [];
                                    if (this.country === 'ALL') { this.state = ''; return; }
                                    this.loading = true;
                                    try {
                                        const r = await fetch(`/api/geo/countries/${this.country}/states`);
                                        this.states = (await r.json()).data || [];
                                    } catch (e) { this.states = []; }
                                    if (this.state && !this.states.includes(this.state)) this.state = '';
                                    this.loading = false;
                                } }" x-init="load()">
                    @csrf
                    <div>
                        <label class="input-label">País</label>
                        <select name="country_code" class="input-field" required x-model="country" @change="state = ''; load()">
                            <option value="ALL">🌎 Resto del Mundo (ALL)</option>
                            @foreach($countries as $country)
                                <option value="{{ $country['code'] }}">{{ $country['flag'] }} {{ $country['name'] }} ({{ $country['code'] }})</option>
                            @endforeach
                        </select>
                        <p class="text-[10px] text-white/40 mt-1">Lista mundial: la misma que ve el comprador al registrar su dirección. "Resto del Mundo" aplica a los países sin tarifa propia.</p>
                    </div>

                    <div>
                        <label class="input-label">Estado / Departamento (Opcional)</label>
                        <template x-if="states.length">
                            <select name="state" class="input-field" x-model="state">
                                <option value="">Todo el país</option>
                                <template x-for="s in states" :key="s"><option :value="s" x-text="s"></option></template>
                            </select>
                        </template>
                        <template x-if="!states.length">
                            <input type="text" name="state" class="input-field" placeholder="Ej: Lima, California" x-model="state" :disabled="country === 'ALL'">
                        </template>
                        <p class="text-[10px] text-white/40 mt-1"><span x-show="loading">Cargando departamentos…</span><span x-show="!loading">Los departamentos/estados son los mismos que ve el comprador al registrarse. "Todo el país" aplica a todo el país.</span></p>
                        @error('state')<p class="text-[11px] text-red-400 mt-1">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="input-label">Costo de Envío</label>
                        <div class="flex items-center">
                            <span class="px-3 py-2 bg-black/20 border border-white/5 border-r-0 rounded-l-lg text-xs text-white/50">$</span>
                            <input type="number" step="0.01" name="cost" class="input-field rounded-l-none" required placeholder="15.00">
                        </div>
                    </div>

                    <button type="submit" class="btn-primary w-full justify-center">Guardar Tarifa</button>
                </form>
            </div>
        </div>

        <!-- Lista de Tarifas -->
        <div class="lg:col-span-2">
            <div class="glass-card p-0 overflow-hidden">
                <div class="p-6 border-b border-white/5 flex justify-between items-center">
                    <h3 class="text-white font-bold text-sm">Zonas Configuradas</h3>
                </div>
                
                @if($rates->count() > 0)
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm text-white/70">
                        <thead class="text-xs uppercase bg-black/20 text-white/40">
                            <tr>
                                <th class="px-6 py-3 font-medium">País</th>
                                <th class="px-6 py-3 font-medium">Estado / Depto</th>
                                <th class="px-6 py-3 font-medium">Costo</th>
                                <th class="px-6 py-3 font-medium text-right">Acción</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5">
                            @php
                                $countryCosts = is_array($store->country_shipping_costs) ? $store->country_shipping_costs : [];
                            @endphp
                            @foreach($rates as $rate)
                            @php
                                // Una zona sin departamento/estado queda sobrescrita si Mi Tienda ya
                                // tiene un valor para ese mismo país — ver resolveShippingCostForStore().
                                $isShadowed = false;
                                if (!$rate->state) {
                                    if ($rate->country_code === 'PE') {
                                        $isShadowed = $store->national_shipping_cost !== null;
                                    } elseif ($rate->country_code !== 'ALL') {
                                        $isShadowed = isset($countryCosts[$rate->country_code]);
                                    }
                                }
                            @endphp
                            <tr class="hover:bg-white/[0.02] transition-colors">
                                <td class="px-6 py-4 font-bold text-white">
                                    {{ $rate->country_code === 'ALL' ? '🌎 Resto del Mundo' : (app(\App\Services\Geo\GeoCatalog::class)->countryName($rate->country_code) ?? $rate->country_code) }}
                                    @if($isShadowed)
                                        <span class="ml-1.5 px-1.5 py-0.5 rounded bg-amber-500/15 text-amber-400 text-[10px] font-semibold align-middle" title="Arriba tienes una tarifa única para este país: esa se usa en vez de esta.">⚠️ Reemplazada por la tarifa única</span>
                                    @endif
                                </td>
                                <td class="px-6 py-4">
                                    @if($rate->state)
                                        <span class="px-2 py-1 rounded bg-white/10 text-xs">{{ $rate->state }}</span>
                                    @else
                                        <span class="text-white/30 text-xs italic">Aplica a todo el país</span>
                                    @endif
                                </td>
                                <td class="px-6 py-4 font-bold text-tribio-cyan">
                                    {{ number_format($rate->cost, 2) }}
                                </td>
                                <td class="px-6 py-4 text-right">
                                    <form action="{{ route('dashboard.shipping.destroy', $rate) }}" method="POST" class="inline-block" onsubmit="return confirm('¿Eliminar tarifa?');">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="text-red-400 hover:text-red-300">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @else
                <div class="p-12 text-center">
                    <div class="w-16 h-16 bg-white/5 rounded-full flex items-center justify-center mx-auto mb-4">
                        <svg class="w-8 h-8 text-white/20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    </div>
                    <p class="text-white/50 text-sm">No has configurado costos de envío.</p>
                    <p class="text-white/30 text-xs mt-1">El envío aparecerá como gratuito si no configuras zonas.</p>
                </div>
                @endif
            </div>
        </div>
        
    </div>
</div>
@endsection
