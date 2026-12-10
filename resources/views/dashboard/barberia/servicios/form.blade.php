@extends('layouts.dashboard')
@section('title', $service->exists ? 'Editar servicio' : 'Nuevo servicio')
@section('page_title', $service->exists ? 'Editar servicio' : 'Nuevo servicio')
@section('content')
<form method="POST" enctype="multipart/form-data"
      action="{{ $service->exists ? route('dashboard.barberia.servicios.update', $service) : route('dashboard.barberia.servicios.store') }}"
      class="glass-card p-6 md:p-8 max-w-3xl space-y-5"
      x-data="{ type: '{{ old('deposit_type', $service->deposit_type) }}', price: {{ (float) old('price', $service->price ?? 0) }}, value: {{ (float) old('deposit_value', $service->deposit_value ?? 0) }} }">
    @csrf
    @if($service->exists) @method('PUT') @endif

    @if($errors->any())
    <div class="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-red-400 text-sm">
        @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
    </div>
    @endif

    <div class="grid md:grid-cols-2 gap-4">
        <div class="md:col-span-2">
            <label class="input-label" for="name">Nombre del servicio *</label>
            <input id="name" type="text" name="name" class="input-field" value="{{ old('name', $service->name) }}" required maxlength="80" placeholder="Ej: Corte + Barba">
        </div>
        <div class="md:col-span-2">
            <label class="input-label" for="description">Descripción corta</label>
            <input id="description" type="text" name="description" class="input-field" value="{{ old('description', $service->description) }}" maxlength="255" placeholder="Ej: Corte, perfilado y toalla caliente">
        </div>
        <div>
            <label class="input-label" for="price">Precio (S/) *</label>
            <input id="price" type="number" step="0.01" min="0" name="price" class="input-field" x-model.number="price" required>
        </div>
        <div>
            <label class="input-label" for="duration">Duración (minutos) *</label>
            <input id="duration" type="number" min="5" max="480" step="5" name="duration_minutes" class="input-field" value="{{ old('duration_minutes', $service->duration_minutes) }}" required>
            <p class="text-white/40 text-xs mt-1">Define cuánto espacio ocupa en tu agenda.</p>
        </div>
        <div>
            <label class="input-label">Anticipo para reservar *</label>
            <div class="flex gap-2">
                <select name="deposit_type" class="input-field" style="max-width:150px" x-model="type">
                    <option value="fixed">Monto (S/)</option>
                    <option value="percent">Porcentaje (%)</option>
                </select>
                <input type="number" step="0.01" min="0" name="deposit_value" class="input-field" x-model.number="value" required>
            </div>
            <p class="text-white/40 text-xs mt-1">El cliente paga <b x-text="'S/ ' + Math.min(price, type === 'percent' ? Math.round(price * value) / 100 : value).toFixed(2)"></b> al reservar; el resto en la barbería. Pon 0 para no pedir anticipo.</p>
        </div>
        <div>
            <label class="input-label" for="return">Recordarle volver a los (días)</label>
            <input id="return" type="number" min="1" max="365" name="return_after_days" class="input-field" value="{{ old('return_after_days', $service->return_after_days) }}" placeholder="Ej: 21">
            <p class="text-white/40 text-xs mt-1">Le llegará un WhatsApp cuando le toque su siguiente corte. Vacío = sin recordatorio.</p>
        </div>
        <div>
            <label class="input-label" for="icon">Ícono</label>
            <select id="icon" name="icon" class="input-field">
                @foreach(\App\Models\BarberService::ICONS as $key => $label)
                    <option value="{{ $key }}" @selected(old('icon', $service->icon) === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="input-label" for="image">Foto (opcional)</label>
            <input id="image" type="file" name="image" accept="image/*" class="input-field">
            @if($service->image_url)
                <label class="flex items-center gap-2 text-xs text-white/60 mt-2"><input type="checkbox" name="remove_image" value="1"> Quitar la foto actual</label>
            @endif
        </div>
    </div>

    <div class="flex flex-wrap gap-6 pt-1">
        <label class="flex items-center gap-2 text-sm text-white/80"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $service->is_active))> Visible en mi página</label>
        <label class="flex items-center gap-2 text-sm text-white/80"><input type="checkbox" name="is_popular" value="1" @checked(old('is_popular', $service->is_popular))> Marcar como "Más pedido"</label>
    </div>

    <div class="flex gap-3 pt-2">
        <button type="submit" class="btn-primary">Guardar servicio</button>
        <a href="{{ route('dashboard.barberia.servicios.index') }}" class="btn-ghost">Cancelar</a>
    </div>
</form>
@endsection
