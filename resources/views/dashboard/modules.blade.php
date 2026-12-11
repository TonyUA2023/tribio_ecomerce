@extends('layouts.dashboard')
@section('title', 'Módulos del negocio')
@section('page_title', '⚙️ Módulos del negocio')
@section('content')
@php
    if ($barbershop) {
        // A barbershop: its booking page and agenda are the base; the rest is optional.
        $base = [
            'icon' => 'clock', 'title' => 'Barbería · Reservas y agenda',
            'text' => 'Tu página de reservas, la agenda del día y los avisos de cada cita. Es la base de tu barbería: siempre está encendido.',
            'gives' => ['Agenda', 'Servicios', 'Horario y reservas', 'Clientes', 'Club', 'Promociones', 'Reseñas', 'Fotos y videos', 'Cobros en línea', 'Avisos por WhatsApp'],
        ];
        $modules = [
            'products' => [
                'icon' => 'box', 'title' => 'Venta de productos', 'ask' => 'Vender productos',
                'text' => 'Vende ceras, shampoo y otros productos en tu página y lleva su stock.',
                'gives' => ['Productos', 'Inventario', 'Pedidos'],
                'off' => 'Tu página muestra solo tus servicios y reservas.',
            ],
            'pos' => [
                'icon' => 'pos', 'title' => 'Caja (punto de venta)', 'ask' => 'Usar la caja',
                'text' => 'Cobra en el local los cortes y los productos, con boletas y facturas electrónicas.',
                'gives' => ['Caja', 'Ventas', 'Por cobrar', 'Comprobantes y SUNAT'],
                'off' => 'Sin caja. Los anticipos en línea y la agenda siguen igual.',
            ],
            'crm' => [
                'icon' => 'chat', 'title' => 'WhatsApp Business (Meta) y seguimientos', 'ask' => 'Usar WhatsApp Business y seguimientos',
                'text' => 'Bandeja de WhatsApp con la API oficial de Meta, plantillas, seguimientos y oportunidades. No hace falta para los avisos desde tu propio WhatsApp.',
                'gives' => ['WhatsApp (Meta)', 'Plantillas', 'Seguimientos', 'Oportunidades'],
                'off' => 'Tus clientes y los avisos desde tu propio WhatsApp siguen funcionando.',
            ],
        ];
        $always = 'Página de reservas, agenda, servicios, horario, clientes, club, promociones, reseñas y fotos y videos.';
    } else {
        $base = null;
        $modules = [
            'store' => [
                'icon' => 'store', 'title' => 'Tienda virtual', 'ask' => 'Abrir tienda virtual',
                'text' => 'Tu catálogo en internet, con carrito, pedidos y una dirección para compartir.',
                'gives' => ['Pedidos', 'Reseñas', 'Mensajes', 'Zonas de envío', 'Pasarela de pago', 'Marketing', 'Galería', 'Plantillas', 'Mi tienda'],
                'off' => 'No tendrás página pública ni pedidos en línea.',
            ],
            'pos' => [
                'icon' => 'pos', 'title' => 'Punto de venta (POS)', 'ask' => 'Usar el punto de venta',
                'text' => 'Cobra en el mostrador: caja, ventas, comprobantes y fiado. Funciona solo, sin tienda virtual ni CRM.',
                'gives' => ['Caja / Vender', 'Ventas', 'Por cobrar', 'Comprobantes y SUNAT', 'Sedes y cajas'],
                'off' => 'Sin caja ni ventas de mostrador.',
            ],
            'crm' => [
                'icon' => 'users', 'title' => 'CRM · Seguimiento de clientes', 'ask' => 'Usar el CRM',
                'text' => 'Seguimientos, oportunidades, plantillas de mensajes y la bandeja de WhatsApp. Tu lista de clientes siempre está disponible.',
                'gives' => ['Seguimientos', 'Oportunidades', 'Plantillas', 'WhatsApp'],
                'off' => 'Sin seguimientos, oportunidades ni WhatsApp; tus clientes y el punto de venta siguen igual.',
            ],
        ];
        $always = 'Productos, Categorías, Inventario, Compras y Ganancias y pérdidas: los usan todos los módulos.';
    }
    $labels = collect($modules)->map(fn ($m) => mb_strtolower($m['title']))->all();
@endphp
<div class="mod-app w-full max-w-[1600px] mx-auto"
     x-data="{ ...@js($state), was: @js($state), keys: @js(array_keys($modules)), barbershop: @js($barbershop),
               get none() { return !this.barbershop && !this.store && !this.pos; },
               turnsOff() { return this.keys.filter(k => this.was[k] && !this[k]); },
               labels: @js($labels),
               confirmOff() { const off = this.turnsOff(); return !off.length || confirm('Vas a ocultar ' + off.map(k => this.labels[k]).join(' y ') + '. No se borra nada: si lo vuelves a encender, todo sigue donde estaba.'); } }">

    <p class="mod-lead">Elige qué usas en tu negocio. El menú se adapta: <strong>solo ves lo que enciendes</strong>. Cada módulo funciona por separado.</p>

    @if($errors->any())<div class="mod-flash is-bad" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @unless($ready)<div class="mod-flash" role="note">Falta una actualización en el servidor de Tribio para cambiar los módulos.</div>@endunless

    <form method="POST" action="{{ route('dashboard.modules.update') }}" @submit="if (none || !confirmOff()) $event.preventDefault()">
        @csrf @method('PUT')

        @if($base)
            <section class="mod-card is-on" aria-labelledby="mod-base">
                <div class="mod-head">
                    <span class="mod-icon" aria-hidden="true"><x-dashboard-icon name="{{ $base['icon'] }}"/></span>
                    <div class="mod-title">
                        <h2 id="mod-base">{{ $base['title'] }}</h2>
                        <p>{{ $base['text'] }}</p>
                    </div>
                    <label class="mod-switch" title="Siempre encendido">
                        <input type="checkbox" checked disabled role="switch" aria-label="{{ $base['title'] }}: siempre encendido">
                        <span aria-hidden="true"></span>
                    </label>
                </div>
                <div class="mod-gives">
                    <small>En tu menú:</small>
                    @foreach($base['gives'] as $item)<span class="mod-chip">{{ $item }}</span>@endforeach
                </div>
            </section>
            <p class="mod-lead">Opcional: enciende solo lo que tu barbería use.</p>
        @endif

        @foreach($modules as $key => $module)
            @php $locked = !$ready || ($key === 'crm' && !$crmReady); @endphp
            <section class="mod-card" :class="{ 'is-on': {{ $key }} }" aria-labelledby="mod-{{ $key }}">
                <div class="mod-head">
                    <span class="mod-icon" aria-hidden="true"><x-dashboard-icon name="{{ $module['icon'] }}"/></span>
                    <div class="mod-title">
                        <h2 id="mod-{{ $key }}">{{ $module['title'] }}</h2>
                        <p>{{ $module['text'] }}</p>
                    </div>
                    <label class="mod-switch" title="{{ $module['ask'] }}">
                        <input type="checkbox" name="{{ $key }}" value="1" x-model="{{ $key }}" @disabled($locked) role="switch" aria-label="{{ $module['ask'] }}">
                        <span aria-hidden="true"></span>
                    </label>
                </div>
                <div class="mod-gives" x-show="{{ $key }}" x-cloak>
                    <small>Se habilita en tu menú:</small>
                    @foreach($module['gives'] as $item)<span class="mod-chip">{{ $item }}</span>@endforeach
                </div>
                <p class="mod-off" x-show="!{{ $key }}" x-cloak>{{ $module['off'] }}</p>

                @if($key === 'pos' && !$barbershop)
                    <label class="mod-sub" x-show="pos && !store" x-cloak>
                        <input type="checkbox" name="simple" value="1" x-model="simple" @disabled($locked)>
                        <span><strong>Pantalla de venta rápida</strong> <small>(modo simple): botones grandes por producto, cobro en un toque con Efectivo, Yape o Plin. Ideal para celular.</small></span>
                    </label>
                @endif
                @if($key === 'crm' && !$crmReady)<p class="mod-off">Se activa con una actualización del servidor.</p>@endif
            </section>
        @endforeach

        <section class="mod-base" aria-label="Siempre incluido">
            <strong>Siempre incluido</strong>
            <p>{{ $always }}</p>
        </section>

        <p class="mod-warn" x-show="none" x-cloak role="alert">Deja encendido al menos la tienda virtual o el punto de venta.</p>

        <div class="mod-actions">
            <button type="submit" class="btn-primary" :disabled="none || {{ $ready ? 'false' : 'true' }}">Guardar módulos</button>
        </div>
    </form>
</div>
@endsection
