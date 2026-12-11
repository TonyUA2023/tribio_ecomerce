@extends('layouts.dashboard')
@php $isBarbershop = $store?->isBarbershop(); @endphp
@section('title', $isBarbershop ? 'Datos del negocio' : 'Mi tienda')
@section('page_title', $isBarbershop ? 'Datos del negocio' : 'Mi tienda')
@section('content')
{{-- Only the basics. Contact, shipping, payments and advanced options each have their own page,
     and each page saves only its own fields. --}}
<div class="settings-page">
    @if($errors->any())
        <div class="settings-errors" role="alert">
            @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
        </div>
    @endif

    <div class="settings-grid">
        <form method="POST" action="{{ route('dashboard.store.update') }}" class="glass-card settings-card">
            @csrf
            <header class="settings-head">
                <h2>Lo principal</h2>
                <p>Así se presenta tu {{ $isBarbershop ? 'barbería' : 'tienda' }} a tus clientes.</p>
            </header>

            <div class="settings-fields">
                <div>
                    <label class="input-label" for="s-name">Nombre</label>
                    <input id="s-name" type="text" name="name" class="input-field" value="{{ old('name', $store?->name) }}" required maxlength="255">
                </div>
                <div>
                    <label class="input-label" for="s-category">Rubro</label>
                    <select id="s-category" name="category" class="input-field" required>
                        @foreach(\App\Support\BusinessProfile::options() as $value => $label)
                            <option value="{{ $value }}" @selected(old('category', $store?->category) == $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="settings-span">
                    <label class="input-label" for="s-slug">Enlace de tu página</label>
                    <div class="flex items-stretch">
                        <span class="settings-prefix">{{ parse_url(config('app.url'), PHP_URL_HOST) }}/tienda/</span>
                        <input id="s-slug" type="text" name="slug" class="input-field rounded-l-none" value="{{ old('slug', $store?->slug) }}" maxlength="150">
                    </div>
                    @if($store)
                        <p class="settings-hint"><a href="{{ $store->url }}" target="_blank" rel="noopener" class="text-tribio-cyan hover:underline">Ver mi página ↗</a></p>
                    @endif
                </div>
                <div class="settings-span">
                    <label class="input-label" for="s-tagline">Frase corta <span class="settings-optional">opcional</span></label>
                    <input id="s-tagline" type="text" name="tagline" class="input-field" value="{{ old('tagline', $store?->tagline) }}" maxlength="150" placeholder="{{ $isBarbershop ? 'Ej: Cortes clásicos y modernos' : 'Ej: El sabor que te enamora' }}">
                </div>
                <div class="settings-span">
                    <label class="input-label" for="s-description">Descripción <span class="settings-optional">opcional</span></label>
                    <textarea id="s-description" name="description" class="input-field" rows="3" maxlength="1000" placeholder="Cuéntales en pocas líneas qué haces.">{{ old('description', $store?->description) }}</textarea>
                </div>
            </div>

            <div class="settings-actions">
                <button type="submit" class="btn-primary">Guardar</button>
            </div>
        </form>

        {{-- Logo y portada: each one uploads on its own, so they are separate forms. --}}
        <section class="glass-card settings-card" aria-labelledby="s-images">
            <header class="settings-head">
                <h2 id="s-images">Logo y portada</h2>
                <p>Elige la imagen y pulsa «Guardar» debajo de ella.</p>
            </header>
            <div class="settings-images">
                <form method="POST" action="{{ route('dashboard.store.logo') }}" enctype="multipart/form-data">@csrf
                    <x-image-picker name="logo" label="Logo" :current="$store?->logo_path ? $store->logo_url : null" :max-mb="2" save-label="Guardar logo" />
                </form>
                <form method="POST" action="{{ route('dashboard.store.cover') }}" enctype="multipart/form-data">@csrf
                    <x-image-picker name="cover" label="Portada" :current="$store?->cover_path ? $store->cover_url : null" :max-mb="5" :wide="true" save-label="Guardar portada" />
                </form>
            </div>
            @if($store?->logo_palette && !$isBarbershop)
                <div class="settings-palette">
                    <p class="font-bold text-white text-sm">Colores detectados en tu logo</p>
                    <div class="flex gap-2 my-2" aria-label="Paleta extraída del logo">
                        @foreach(['primary' => 'Principal', 'secondary' => 'Secundario', 'background' => 'Fondo', 'text' => 'Texto'] as $colorKey => $colorLabel)
                            <span class="settings-swatch" title="{{ $colorLabel }}" style="background-color: {{ $store->logo_palette[$colorKey] }}"></span>
                        @endforeach
                    </div>
                    <a href="{{ route('dashboard.store.builder') }}" class="text-xs font-bold text-tribio-cyan hover:underline">Usarlos en mi portada →</a>
                </div>
            @endif
        </section>
    </div>

    <nav class="settings-more" aria-label="Otros ajustes">
        <a href="{{ route('dashboard.store.contact') }}"><strong>Contacto y redes</strong><span>WhatsApp, dirección y redes sociales</span></a>
        <a href="{{ route('dashboard.store.advanced') }}"><strong>Dominio propio y avanzado</strong><span>{{ $isBarbershop ? 'Conecta tu propio dominio' : 'Dominio, idiomas, ventas por encargo' }}</span></a>
    </nav>
</div>
@endsection
