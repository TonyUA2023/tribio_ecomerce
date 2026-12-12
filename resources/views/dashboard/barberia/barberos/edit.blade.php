@extends('layouts.dashboard')
@section('title', $barber->name)
@section('page_title', $barber->name)
@section('content')
<p class="mb-4"><a href="{{ route('dashboard.barberia.barberos.index') }}" class="text-sm text-white/60 hover:text-white">← Barberos</a></p>
<form method="POST" enctype="multipart/form-data" action="{{ route('dashboard.barberia.barberos.update', $barber) }}"
      class="grid xl:grid-cols-[minmax(0,380px)_minmax(0,1fr)] gap-5 items-start" x-data="{ own: {{ old('own_hours', $barber->own_hours) ? 'true' : 'false' }} }">
    @csrf @method('PUT')
    <div class="glass-card p-5 space-y-4">
        @if($errors->any())
            <div class="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-red-400 text-sm">@foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach</div>
        @endif
        <div class="flex items-center gap-4">
            @if($barber->photo_url)
                <img src="{{ $barber->photo_url }}" alt="" class="w-20 h-20 shrink-0 rounded-full object-cover">
            @else
                <span class="w-20 h-20 shrink-0 rounded-full grid place-items-center text-2xl font-bold bb-tile bb-initials">{{ $barber->initials() }}</span>
            @endif
            <div class="space-y-1">
                <label class="input-label" for="b-photo">Foto <span class="text-white/40 font-normal">(se ve al reservar)</span></label>
                <input id="b-photo" type="file" name="photo" accept="image/*" class="text-sm text-white/70">
                @if($barber->photo_path)
                    <label class="flex items-center gap-2 text-xs text-white/60"><input type="checkbox" name="remove_photo" value="1"> Quitar foto</label>
                @endif
            </div>
        </div>
        <div>
            <label class="input-label" for="b-name">Nombre</label>
            <input id="b-name" type="text" name="name" class="input-field" value="{{ old('name', $barber->name) }}" required maxlength="80">
        </div>
        <div>
            <label class="input-label" for="b-specialty">Especialidad <span class="text-white/40 font-normal">(opcional)</span></label>
            <input id="b-specialty" type="text" name="specialty" class="input-field" value="{{ old('specialty', $barber->specialty) }}" maxlength="80" placeholder="Ej: Fades y diseños">
        </div>
        <button type="submit" class="btn-primary w-full justify-center">Guardar</button>
    </div>

    <div class="glass-card p-5 space-y-3">
        <div>
            <h2 class="text-white font-bold text-lg">¿Cuándo atiende?</h2>
            <p class="text-white/50 text-sm">Sus días libres o su almuerzo puntual se bloquean en <a href="{{ route('dashboard.barberia.horario.edit') }}" class="underline">Horario y reservas</a> eligiéndolo a él/ella.</p>
        </div>
        <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Horario">
            <label class="bb-choice" :class="{ 'is-on': !own }"><input type="radio" name="own_hours" value="0" class="sr-only" :checked="!own" @change="own = false"> Todo el horario del local</label>
            <label class="bb-choice" :class="{ 'is-on': own }"><input type="radio" name="own_hours" value="1" class="sr-only" :checked="own" @change="own = true"> Su propio horario</label>
        </div>
        <div x-show="own" x-cloak class="space-y-3">
            @include('dashboard.barberia._week', ['hours' => $hours->isNotEmpty() ? $hours : $shopHours])
        </div>
        <p x-show="!own" class="text-white/50 text-sm">Atiende cuando el local está abierto.</p>
    </div>
</form>
@endsection
