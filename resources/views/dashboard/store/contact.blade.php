@extends('layouts.dashboard')
@section('title', 'Contacto y redes')
@section('page_title', 'Contacto y redes')
@section('content')
<div class="settings-page">
    @if($errors->any())
        <div class="settings-errors" role="alert">
            @foreach($errors->all() as $e)<p>• {{ $e }}</p>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('dashboard.store.contact.update') }}" class="glass-card settings-card settings-narrow">
        @csrf
        <header class="settings-head">
            <h2>Cómo te encuentran</h2>
            <p>Aparece en tu página. Deja vacío lo que no uses.</p>
        </header>

        <div class="settings-fields">
            <div class="settings-span">
                <label class="input-label" for="c-wa">WhatsApp</label>
                <input id="c-wa" type="tel" name="whatsapp_phone" class="input-field" value="{{ old('whatsapp_phone', $store->whatsapp_phone) }}" inputmode="tel" autocomplete="tel" placeholder="51987654321">
                <p class="settings-hint">Con código de país, sin «+». {{ $store->isBarbershop() ? 'Aquí te escriben tus clientes para reservar.' : 'Aquí te llegan los pedidos.' }}</p>
            </div>
            <div class="settings-span">
                <label class="input-label" for="c-address">Dirección del local</label>
                <input id="c-address" type="text" name="address" class="input-field" value="{{ old('address', $store->address) }}" maxlength="255" autocomplete="street-address" placeholder="Av. Arequipa 1234, Miraflores">
                <p class="settings-hint">Se muestra con el mapa y el botón «Cómo llegar».</p>
            </div>
            <div>
                <label class="input-label" for="c-city">Ciudad</label>
                <input id="c-city" type="text" name="city" class="input-field" value="{{ old('city', $store->city) }}" maxlength="100" placeholder="Lima">
            </div>
            <div>
                <label class="input-label" for="c-phone">Otro teléfono <span class="settings-optional">opcional</span></label>
                <input id="c-phone" type="tel" name="contact_phone" class="input-field" value="{{ old('contact_phone', $store->contact_phone) }}" maxlength="20" inputmode="tel">
            </div>
            <div class="settings-span">
                <label class="input-label" for="c-email">Correo <span class="settings-optional">opcional</span></label>
                <input id="c-email" type="email" name="contact_email" class="input-field" value="{{ old('contact_email', $store->contact_email) }}" maxlength="255" autocomplete="email">
            </div>
        </div>

        <header class="settings-head settings-head--sub">
            <h2>Redes sociales</h2>
            <p>Pega el enlace o escribe tu usuario (por ejemplo @majesticbarber).</p>
        </header>
        <div class="settings-fields">
            @foreach(['instagram_url' => 'Instagram', 'facebook_url' => 'Facebook', 'tiktok_url' => 'TikTok'] as $field => $label)
                <div class="settings-span settings-inline">
                    <label class="input-label" for="c-{{ $field }}">{{ $label }}</label>
                    <input id="c-{{ $field }}" type="text" name="{{ $field }}" class="input-field" value="{{ old($field, $store->$field) }}" maxlength="255" autocapitalize="off" spellcheck="false">
                </div>
            @endforeach
        </div>

        <div class="settings-actions">
            <button type="submit" class="btn-primary">Guardar</button>
        </div>
    </form>
</div>
@endsection
