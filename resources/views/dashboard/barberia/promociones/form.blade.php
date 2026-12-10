@extends('layouts.dashboard')
@section('title', $promotion->exists ? 'Editar promoción' : 'Nueva promoción')
@section('page_title', $promotion->exists ? 'Editar promoción' : 'Nueva promoción')
@section('content')
@if($errors->any())
<div class="p-3 mb-4 rounded-xl bg-red-500/10 border border-red-500/20 text-red-400 text-sm">
    @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
</div>
@endif
@php
    $prices = $services->mapWithKeys(fn ($s) => [$s->id => (float) $s->price]);
    $local = fn ($at) => $at?->copy()->setTimezone($tz)->format('Y-m-d\TH:i');
@endphp
<form method="POST" enctype="multipart/form-data"
      action="{{ $promotion->exists ? route('dashboard.barberia.promociones.update', $promotion) : route('dashboard.barberia.promociones.store') }}"
      class="glass-card p-6 max-w-2xl space-y-4"
      x-data="{ service: {{ (int) old('barber_service_id', $promotion->barber_service_id ?? $services->first()?->id) }}, price: '{{ old('promo_price', $promotion->promo_price) }}', prices: @js($prices) }">
    @csrf @if($promotion->exists) @method('PUT') @endif

    <div>
        <label class="input-label" for="p-service">Servicio en promoción</label>
        <select id="p-service" name="barber_service_id" class="input-field" x-model.number="service">
            @foreach($services as $s)<option value="{{ $s->id }}">{{ $s->name }} · S/ {{ number_format($s->price, 2) }}</option>@endforeach
        </select>
    </div>
    <div class="grid sm:grid-cols-2 gap-3">
        <div>
            <label class="input-label" for="p-price">Precio de promoción (S/)</label>
            <input id="p-price" type="number" step="0.10" min="0" name="promo_price" class="input-field" x-model="price" required>
            <p class="text-white/50 text-xs mt-1" x-show="price && prices[service]" x-text="'Antes S/ ' + prices[service].toFixed(2) + ' · ' + Math.round((1 - price / prices[service]) * 100) + '% de descuento'"></p>
        </div>
        <div>
            <label class="input-label" for="p-kicker">Etiqueta (opcional)</label>
            <input id="p-kicker" type="text" name="kicker" maxlength="40" class="input-field" value="{{ old('kicker', $promotion->kicker) }}" placeholder="Promo de lanzamiento">
        </div>
    </div>
    <div>
        <label class="input-label" for="p-title">Título</label>
        <input id="p-title" type="text" name="title" maxlength="80" class="input-field" value="{{ old('title', $promotion->title) }}" placeholder="Corte + Barba a precio especial" required>
    </div>
    <div>
        <label class="input-label" for="p-desc">Detalle (opcional)</label>
        <input id="p-desc" type="text" name="description" maxlength="255" class="input-field" value="{{ old('description', $promotion->description) }}" placeholder="Válido de lunes a jueves. Reserva en línea y asegura tu turno.">
    </div>
    <div class="grid sm:grid-cols-2 gap-3">
        <div>
            <label class="input-label" for="p-start">Empieza (opcional)</label>
            <input id="p-start" type="datetime-local" name="starts_at" class="input-field" value="{{ old('starts_at', $local($promotion->starts_at)) }}">
        </div>
        <div>
            <label class="input-label" for="p-end">Termina</label>
            <input id="p-end" type="datetime-local" name="ends_at" class="input-field" value="{{ old('ends_at', $local($promotion->ends_at)) }}" required>
        </div>
    </div>
    <div>
        <label class="input-label" for="p-image">Imagen del banner (opcional)</label>
        @if($promotion->image_url)
            <div class="flex items-center gap-3 mb-2"><img src="{{ $promotion->image_url }}" alt="" class="w-20 h-20 rounded-xl object-cover"><label class="text-white/70 text-sm"><input type="checkbox" name="remove_image" value="1"> Quitar imagen</label></div>
        @endif
        <input id="p-image" type="file" name="image" accept="image/*" class="input-field">
    </div>
    <label class="flex items-center gap-2 text-white/80 text-sm">
        <input type="checkbox" name="members_only" value="1" @checked(old('members_only', $promotion->members_only))> 👑 Solo para miembros del club
        @unless($clubOn)<span class="text-white/40 text-xs">(activa tu club para usarla)</span>@endunless
    </label>
    <label class="flex items-center gap-2 text-white/80 text-sm">
        <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $promotion->is_active ?? true))> Mostrar en mi página
    </label>
    <div class="flex gap-2">
        <button class="btn-primary">{{ $promotion->exists ? 'Guardar cambios' : 'Crear promoción' }}</button>
        <a href="{{ route('dashboard.barberia.promociones.index') }}" class="btn-ghost">Cancelar</a>
    </div>
</form>
@endsection
