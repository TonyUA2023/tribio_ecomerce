{{-- The service a photo or reel shows: the page offers "Reservar este corte". Saves on change. --}}
<form method="POST" action="{{ route('dashboard.galeria.update', $item) }}" class="mt-2">@csrf @method('PATCH')
    <label class="sr-only" for="svc-{{ $item->id }}">Servicio que muestra</label>
    <select id="svc-{{ $item->id }}" name="barber_service_id" class="input-field !py-1.5 !text-xs" onchange="this.form.submit()">
        <option value="">Sin servicio vinculado</option>
        @foreach($services as $svc)
            <option value="{{ $svc->id }}" @selected((int) $item->barber_service_id === $svc->id)>✂ {{ $svc->name }}{{ $svc->is_active ? '' : ' (oculto)' }}</option>
        @endforeach
    </select>
    <noscript><button type="submit" class="btn-ghost text-xs mt-1">Guardar</button></noscript>
</form>
