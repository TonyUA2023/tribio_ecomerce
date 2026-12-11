<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') — Tribio</title>
    @php
        $dashboardStore = Auth::user()->currentStore();
        $dashboardStores = app(\App\Services\Team\TeamAccess::class)->workspaces(Auth::user())->pluck('store');
        $dashboardManages = !$dashboardStore || app(\App\Services\Team\TeamAccess::class)->manages(Auth::user(), $dashboardStore);
        $dashboardCanSearch = !$dashboardStore || (app(\App\Services\Team\TeamAccess::class)->allows(Auth::user(), $dashboardStore, 'dashboard.productos.index') && $dashboardStore->sellsProducts());
        // Barbershops get their own look (dark and brass), so the barber feels at home in their panel.
        $barberTheme = $dashboardStore && $dashboardStore->isBarbershop();
    @endphp
    <link rel="icon" href="{{ $dashboardStore && $dashboardStore->logo_path ? $dashboardStore->logo_url : asset('favicon.ico') }}">
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    @if($barberTheme)
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap">
    @endif
    @vite(array_values(array_filter(['resources/css/app.css', 'resources/css/dashboard.css', $barberTheme ? 'resources/css/barber-dashboard.css' : null, 'resources/js/app.js'])))
    @stack('head')
</head>
<body class="dashboard-body dashboard-workspace font-outfit antialiased {{ $barberTheme ? 'barber-theme' : '' }}">
<div class="dash-shell" x-data="{
    mobileOpen: false, collapsed: false, desktop: window.matchMedia('(min-width: 1024px)').matches,
    closeMenu() { this.mobileOpen = false; this.$nextTick(() => this.$refs.menuToggle.focus()); },
    toggleMenu() {
        if (window.matchMedia('(min-width: 1024px)').matches) { this.collapsed = !this.collapsed; }
        else { this.mobileOpen = !this.mobileOpen; if (this.mobileOpen) this.$nextTick(() => requestAnimationFrame(() => this.$refs.closeNavigation.focus())); }
    },
    trapNavigation(event) {
        if (!this.mobileOpen || window.matchMedia('(min-width: 1024px)').matches) return;
        const items = [...this.$refs.navigation.querySelectorAll('a[href], button')].filter(el => el.getClientRects().length);
        const first = items[0], last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }
}" :class="{ 'is-collapsed': collapsed, 'is-mobile-open': mobileOpen }"
     @keydown.escape.window="if (mobileOpen) closeMenu()"
     @resize.window.debounce.150ms="desktop = window.matchMedia('(min-width: 1024px)').matches; if (desktop) mobileOpen = false">
    <a href="#dashboard-content" class="dash-skip">Saltar al contenido</a>
    <div class="dash-scrim" @click="closeMenu()" aria-hidden="true"></div>
    <aside id="dashboard-navigation" class="dash-sidebar" x-ref="navigation" @keydown.tab="trapNavigation($event)" aria-label="Navegación de la tienda">
        {{-- The company comes first (logo and name); the Tribio mark lives in the header. --}}
        <div class="dash-brand-row">
            @if($dashboardStore && $dashboardStores->count() > 1)
            <div class="dash-company-wrap" x-data="{ storeMenuOpen: false }" @click.outside="storeMenuOpen = false">
                <button type="button" class="dash-company" @click="storeMenuOpen = !storeMenuOpen" :aria-expanded="storeMenuOpen" title="Cambiar de negocio">
                    <span class="dash-store-avatar">@if($dashboardStore->logo_path)<img src="{{ $dashboardStore->logo_url }}" alt="">@else<x-dashboard-icon name="store"/>@endif</span>
                    <span class="dash-nav-label dash-company-name"><strong>{{ $dashboardStore->name }}</strong><small>{{ $dashboardStores->count() }} negocios · cambiar</small></span>
                </button>
                <div x-show="storeMenuOpen" x-cloak x-transition class="dash-store-switch-menu">
                    @foreach($dashboardStores as $ownedStore)
                        @if($ownedStore->id === $dashboardStore->id)
                            <span class="dash-store-switch-item is-active">
                                <span class="dash-store-avatar">@if($ownedStore->logo_path)<img src="{{ $ownedStore->logo_url }}" alt="">@else<x-dashboard-icon name="store"/>@endif</span>
                                {{ $ownedStore->name }}
                            </span>
                        @else
                            <form method="POST" action="{{ route('dashboard.store.switch', $ownedStore) }}">
                                @csrf
                                <button type="submit" class="dash-store-switch-item">
                                    <span class="dash-store-avatar">@if($ownedStore->logo_path)<img src="{{ $ownedStore->logo_url }}" alt="">@else<x-dashboard-icon name="store"/>@endif</span>
                                    {{ $ownedStore->name }}
                                </button>
                            </form>
                        @endif
                    @endforeach
                    <a href="{{ route('home') }}#precios" class="dash-store-switch-item dash-store-switch-add">+ Abrir otra tienda</a>
                </div>
            </div>
            @elseif($dashboardStore)
            <a href="{{ route('dashboard.index') }}" class="dash-company" title="{{ $dashboardStore->name }}">
                <span class="dash-store-avatar">@if($dashboardStore->logo_path)<img src="{{ $dashboardStore->logo_url }}" alt="">@else<x-dashboard-icon name="store"/>@endif</span>
                <span class="dash-nav-label dash-company-name"><strong>{{ $dashboardStore->name }}</strong></span>
            </a>
            @else
            <a href="{{ route('dashboard.index') }}" class="dash-brand" aria-label="Tribio, inicio"><span class="dash-brand-mark">t<span>.</span></span></a>
            @endif
            <button type="button" class="dash-icon-button dash-close" x-ref="closeNavigation" @click="closeMenu()" aria-label="Cerrar navegación"><x-dashboard-icon name="close"/></button>
        </div>
        <nav class="dash-nav" aria-label="Secciones" data-keep-scroll="dashboard">
            @php
                $navItems = \App\Support\DashboardNav::items($dashboardStore);
                // "Modo caja" (ERP Fase 4d): a device handed to the staff only shows the register.
                if ($dashboardStore && app(\App\Services\Pos\PosAccess::class)->active($dashboardStore)) {
                    $navItems = array_values(array_filter($navItems, fn ($item) => in_array($item['route'], ['dashboard.pos.index', 'dashboard.receivables.index'], true)));
                    $navItems[0]['group'] = 'Modo caja';
                }
                $unreadMessages = $dashboardStore ? $dashboardStore->contactMessages()->where('is_read', false)->count() : 0;
                $unreadChats = $dashboardStore && app(\App\Services\Whatsapp\WhatsappSchema::class)->ready()
                    ? \App\Models\WhatsappConversation::where('store_id', $dashboardStore->id)->where('unread_count', '>', 0)->count() : 0;
            @endphp
            @foreach($navItems as $item)
                @php $route = $item['route']; $icon = $item['icon']; $label = $item['label']; $group = $item['group']; $active = \App\Support\DashboardNav::active($item); @endphp
                @if($group)<p class="dash-nav-group dash-nav-label">{{ $group }}</p>@endif
                <a href="{{ route($route) }}" class="sidebar-link {{ $active ? 'active' : '' }}" @if($active) aria-current="page" @endif title="{{ $label }}">
                    <x-dashboard-icon :name="$icon"/><span class="dash-nav-label">{{ $label }}</span>
                    @if($route === 'dashboard.whatsapp.index' && $unreadChats > 0)<span class="badge badge-gold dash-nav-label" style="margin-left: auto" aria-label="{{ $unreadChats }} chats sin leer">{{ $unreadChats }}</span>@endif
                    @if($route === 'dashboard.mensajes.index' && $unreadMessages > 0)<span class="badge badge-gold dash-nav-label" style="margin-left: auto" aria-label="{{ $unreadMessages }} sin leer">{{ $unreadMessages }}</span>@endif
                    @if($active)<span class="dash-active-dot dash-nav-label"></span>@endif
                </a>
            @endforeach
        </nav>
        @include('layouts._keep-nav-scroll')
        <div class="dash-sidebar-footer">
            @if($dashboardStore && $dashboardStore->hasStorefront() && $dashboardManages)
            <a href="{{ route('store.show', $dashboardStore->slug) }}" target="_blank" rel="noopener" class="sidebar-link" title="Ver mi tienda (nueva pestaña)"><x-dashboard-icon name="external"/><span class="dash-nav-label">Ver mi tienda</span></a>
            @endif
            <form method="POST" action="{{ route('logout') }}">@csrf
                <button type="submit" class="sidebar-link w-full" title="Cerrar sesión"><x-dashboard-icon name="logout"/><span class="dash-nav-label">Cerrar sesión</span></button>
            </form>
        </div>
    </aside>
    <div class="dash-main" :inert="mobileOpen">
        <header class="dash-topbar">
            <button type="button" class="dash-icon-button" x-ref="menuToggle" @click="toggleMenu()" aria-label="Alternar navegación" aria-controls="dashboard-navigation" :aria-expanded="desktop ? !collapsed : mobileOpen"><x-dashboard-icon name="menu"/></button>
            <a href="{{ route('dashboard.index') }}" class="dash-top-brand" aria-label="Tribio, inicio">tribio<span>.</span></a>
            @if($dashboardCanSearch)
            <form method="GET" action="{{ route('dashboard.productos.index') }}" class="dash-search" role="search">
                <label for="dashboard-search" class="sr-only">Buscar productos en mi tienda</label>
                <x-dashboard-icon name="search"/>
                <input id="dashboard-search" name="search" type="search" placeholder="Buscar en tus productos…" value="{{ request()->routeIs('dashboard.productos.index') ? request('search') : '' }}">
                <button type="submit" aria-label="Buscar productos"><x-dashboard-icon name="chevron"/></button>
            </form>
            @else<span class="flex-1"></span>
            @endif
            <div class="dash-account" x-data="{ open: false }" @keydown.escape.stop="open = false; $refs.accountToggle.focus()">
                <button type="button" x-ref="accountToggle" @click="open = !open" :aria-expanded="open" aria-controls="dashboard-account" class="dash-account-button" aria-label="Menú de mi cuenta">
                    <span class="dash-avatar">{{ mb_substr(Auth::user()->name, 0, 1) }}</span>
                    <span class="dash-account-name"><strong>{{ Auth::user()->name }}</strong><small>Mi cuenta</small></span>
                    <x-dashboard-icon name="chevron" class="dash-account-chevron"/>
                </button>
                <div id="dashboard-account" x-cloak x-show="open" @click.outside="open = false" class="dash-account-menu">
                    @if($dashboardManages)
                    <a href="{{ route('dashboard.modules.edit') }}">Módulos del negocio</a>
                    <a href="{{ route('dashboard.store.edit') }}">Configurar tienda</a>
                    @endif
                    <a href="{{ route('tribio-pass') }}">Mi Tribio Pass</a>
                    <a href="{{ route('dashboard.password.edit') }}">Correo y contraseña</a>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Cerrar sesión</button></form>
                </div>
            </div>
        </header>
        <main id="dashboard-content" class="dash-content" tabindex="-1">
            @unless(View::hasSection('compact'))
            <div class="dash-page-heading"><div><p>{{ $barberTheme ? $dashboardStore->name : 'Mi espacio' }} / @yield('title', 'Dashboard')</p><h1>@yield('page_title', 'Dashboard')</h1></div><span class="dash-date">{{ now()->locale('es')->translatedFormat('d M, Y') }}</span></div>
            @endunless
            @foreach(['success' => 'status', 'info' => 'status', 'error' => 'alert'] as $messageType => $messageRole)
                @if(session($messageType))
                <div class="dash-flash dash-flash-{{ $messageType }}" role="{{ $messageRole }}" x-data="{ show: true }" x-show="show">
                    <span>{{ session($messageType) }}</span><button type="button" @click="show = false" aria-label="Cerrar mensaje"><x-dashboard-icon name="close"/></button>
                </div>
                @endif
            @endforeach
            @yield('content')
        </main>
    </div>
</div>
@stack('scripts')
</body>
</html>
