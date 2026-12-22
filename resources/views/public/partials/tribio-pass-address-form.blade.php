{{-- One address form: new ($address null) or editing one. $bag holds its validation errors. --}}
@php
    $err = $errors->getBag($bag);
    $old = fn ($key, $value = null) => $err->any() ? old($key, $value) : $value;
    $phone = $address?->phone ? preg_replace('/^\+?51/', '', preg_replace('/\D/', '', $address->phone)) : null;
    $type = $old('type', $address?->type ?? 'casa');
    $uid = $address ? 'a' . $address->id : 'new';
@endphp
<form method="POST" action="{{ $action }}" class="tp-form" novalidate>
    @csrf
    @if($address) @method('PUT') @endif

    @if($err->any())
        <div class="tp-alert tp-alert-error" role="alert">{{ $err->first() }}</div>
    @endif

    <fieldset class="tp-types">
        <legend class="tp-label">Tipo</legend>
        @foreach(['casa' => '🏠 Casa', 'trabajo' => '💼 Trabajo', 'otro' => '📍 Otra'] as $value => $label)
            <label class="tp-chip">
                <input type="radio" name="type" value="{{ $value }}" @checked($type === $value)>
                <span>{{ $label }}</span>
            </label>
        @endforeach
    </fieldset>

    <div class="tp-field">
        <label class="tp-label" for="title-{{ $uid }}">Nombre de la dirección <span class="tp-opt">(opcional)</span></label>
        <input id="title-{{ $uid }}" name="title" maxlength="60" class="tp-input" placeholder="Ej.: Casa de mamá" value="{{ $old('title', $address?->title) }}">
    </div>
    <div class="tp-field">
        <label class="tp-label" for="address-{{ $uid }}">Dirección</label>
        <input id="address-{{ $uid }}" name="address" maxlength="255" required autocomplete="street-address" class="tp-input" placeholder="Av. / Jr. / Calle, número, dpto." value="{{ $old('address', $address?->address) }}">
    </div>
    <div class="tp-field">
        <label class="tp-label" for="reference-{{ $uid }}">Referencia <span class="tp-opt">(opcional)</span></label>
        <input id="reference-{{ $uid }}" name="reference" maxlength="255" class="tp-input" placeholder="Ej.: frente al parque, puerta negra" value="{{ $old('reference', $address?->reference) }}">
    </div>
    <div class="tp-grid">
        <div class="tp-field">
            <label class="tp-label" for="city-{{ $uid }}">Distrito / ciudad</label>
            <input id="city-{{ $uid }}" name="city" maxlength="100" autocomplete="address-level2" class="tp-input" placeholder="Ej.: Huancayo" value="{{ $old('city', $address?->city) }}">
        </div>
        <div class="tp-field">
            <label class="tp-label" for="state-{{ $uid }}">Región</label>
            <input id="state-{{ $uid }}" name="state" maxlength="100" autocomplete="address-level1" class="tp-input" placeholder="Ej.: Junín" value="{{ $old('state', $address?->state) }}">
        </div>
    </div>
    <div class="tp-field">
        <label class="tp-label" for="phone-{{ $uid }}">Celular de quien recibe <span class="tp-opt">(opcional)</span></label>
        <div class="tp-phone">
            <span aria-hidden="true">+51</span>
            <input id="phone-{{ $uid }}" name="phone" inputmode="numeric" pattern="9[0-9]{8}" maxlength="9" autocomplete="tel-national" class="tp-input" placeholder="9XXXXXXXX" value="{{ $old('phone', $phone) }}">
        </div>
    </div>
    @unless($address?->is_default)
        <label class="tp-check">
            <input type="checkbox" name="is_default" value="1" @checked($old('is_default'))>
            <span>Usar como dirección principal</span>
        </label>
    @endunless

    <div class="tp-actions">
        @if($cancel ?? false)
            <button type="button" class="tp-btn tp-btn-ghost" @click="{{ $cancel }}">Cancelar</button>
        @endif
        <button type="submit" class="tp-btn tp-btn-primary">{{ $address ? 'Guardar cambios' : 'Agregar dirección' }}</button>
    </div>
</form>
