<?php

namespace App\Support;

use App\Models\Store;
use App\Services\Pos\PosSchema;

/**
 * The dashboard's side menu for each account type. A POS-only business gets a short, task-ordered
 * menu (Inicio, Vender, Productos y stock, Mi negocio); the online store keeps its full one.
 * Items are hidden, never disabled, when they do not apply.
 */
class DashboardNav
{
    /**
     * @return list<array{route: string, icon: string, label: string, group: ?string, match: list<string>, except: list<string>}>
     */
    public static function items(?Store $store): array
    {
        $pos = app(PosSchema::class);
        $items = match (true) {
            $store && $store->isBarbershop() => self::barbershop($store, $pos),
            !$store || !Store::modesReady() => self::full($store, $pos),
            $store->isSimple()              => self::simple($pos),
            $store->isPosOnly()             => self::posSystem($pos),
            default                         => self::full($store, $pos),
        };

        // CRM switched off in Configuración → Módulos: WhatsApp disappears (customers stay) (the header moves to what follows).
        if ($store && !$store->hasCrm()) {
            $items = self::without($items, ['dashboard.whatsapp.index']);
        }
        $user = auth()->user();
        $team = app(\App\Services\Team\TeamAccess::class);
        $manages = !$store || !$user || $team->manages($user, $store);
        $settingsGroup = 'Configuración';
        if ($store && Store::modesReady() && $manages) {
            $items[] = self::item('dashboard.modules.edit', 'settings', 'Módulos del negocio', $settingsGroup);
            $settingsGroup = null;   // one "Configuración" header for both
        }
        if ($store && $manages && \App\Services\Team\TeamAccess::ready()) {
            $items[] = self::item('dashboard.team.index', 'users', 'Equipo', $settingsGroup, ['match' => ['dashboard.team.*']]);
        }
        // Team members only see what they may open (the group header moves on to the next item that stays).
        if ($store && $user && !$manages) {
            $hidden = array_column(array_filter($items, fn (array $item) => $item['route'] === 'dashboard.index' || !$team->allows($user, $store, $item['route'])), 'route');
            $items = self::without($items, $hidden);
        }

        return array_map(fn (array $item) => $item + ['match' => [], 'except' => []], $items);
    }

    /** Drops items by route; a group header that went with one is handed to the next item so the menu keeps its sections. */
    private static function without(array $items, array $routes): array
    {
        $kept = [];
        $carry = null;
        foreach ($items as $item) {
            if (in_array($item['route'], $routes, true)) {
                $carry ??= $item['group'];
                continue;
            }
            if ($carry && !$item['group']) {
                $item['group'] = $carry;
            }
            $carry = null;
            $kept[] = $item;
        }

        return $kept;
    }

    /** Is this item the page being shown? */
    public static function active(array $item): bool
    {
        if ($item['except'] && request()->routeIs(...$item['except'])) {
            return false;
        }
        $patterns = $item['match'] ?: [$item['route'] === 'dashboard.index' ? $item['route'] : substr($item['route'], 0, strrpos($item['route'], '.')) . '.*'];

        return request()->routeIs(...$patterns);
    }

    private static function item(string $route, string $icon, string $label, ?string $group = null, array $extra = []): array
    {
        return ['route' => $route, 'icon' => $icon, 'label' => $label, 'group' => $group] + $extra;
    }

    /**
     * Online store, alone or with the POS. With both, each system has its own group — Punto de venta
     * (Caja, Ventas) and Tienda virtual (Pedidos…) — while catalog, stock, customers and reports are shared.
     */
    private static function full(?Store $store, PosSchema $pos): array
    {
        $withPos = $pos->ready() && (!$store || $store->hasPos());

        $items = [self::item('dashboard.index', 'grid', 'Dashboard', 'Resumen')];

        if ($withPos) {
            $items[] = self::item('dashboard.pos.index', 'pos', 'Caja', 'Punto de venta', ['match' => ['dashboard.pos.*', 'dashboard.quotes.*', 'dashboard.returns.*', 'dashboard.price-lists.*'], 'except' => ['dashboard.pos.documents.*']]);
            $items[] = self::item('dashboard.ventas.index', 'receipt', 'Ventas');
            if ($pos->creditReady()) {
                $items[] = self::item('dashboard.receivables.index', 'coins', 'Por cobrar');
            }
        }

        $items = array_merge($items, [
            self::item('dashboard.pedidos.index', 'cart', 'Pedidos', $withPos ? 'Tienda virtual' : 'Operación'),
            self::item('dashboard.resenas.index', 'star', 'Reseñas'),
            self::item('dashboard.mensajes.index', 'mail', 'Mensajes'),
            self::item('dashboard.shipping.index', 'truck', 'Zonas de envío'),
            self::item('dashboard.gateway.edit', 'wallet', 'Pasarela de pago'),
            self::item('dashboard.marketing.index', 'megaphone', 'Marketing'),
            self::item('dashboard.galeria.index', 'image', 'Galería'),
            self::item('dashboard.plantillas.index', 'palette', 'Plantillas'),
            self::item('dashboard.store.edit', 'store', 'Mi tienda', null, ['match' => ['dashboard.store.edit', 'dashboard.store.advanced']]),
            self::item('dashboard.store.contact', 'phone', 'Contacto y redes', null, ['match' => ['dashboard.store.contact']]),

            self::item('dashboard.productos.index', 'box', 'Productos', 'Productos y stock'),
            self::item('dashboard.categorias.index', 'folder', 'Categorías'),
            self::item('dashboard.marcas.index', 'tag', 'Marcas'),
            self::item('dashboard.inventario.index', 'inventory', 'Inventario'),
            self::item('dashboard.compras.index', 'receipt', 'Compras'),

            self::item('dashboard.clientes.index', 'users', 'Clientes', 'Clientes y reportes'),
            self::item('dashboard.whatsapp.index', 'chat', 'WhatsApp'),
            self::item('dashboard.ganancias.index', 'trend', 'Ganancias y pérdidas'),
        ]);

        return $items;
    }

    /** Barbershop: the day's agenda first, then services and schedule, then the shop and its page. */
    private static function barbershop(Store $store, PosSchema $pos): array
    {
        // The agenda is the barbershop's home (dashboard.index redirects there).
        $items = [self::item('dashboard.barberia.agenda.index', 'clock', 'Agenda', 'Mi barbería', ['match' => ['dashboard.barberia.agenda.*', 'dashboard.barberia.citas.*']])];
        $items[] = self::item('dashboard.barberia.servicios.index', 'tag', 'Servicios');
        if (\App\Services\Barbershop\BarbershopSchema::barbersReady()) {
            $items[] = self::item('dashboard.barberia.barberos.index', 'scissors', 'Barberos', null, ['match' => ['dashboard.barberia.barberos.*']]);
        }
        $items[] = self::item('dashboard.barberia.horario.edit', 'settings', 'Horario y reservas', null, ['match' => ['dashboard.barberia.horario.*']]);
        $items[] = self::item('dashboard.clientes.index', 'users', 'Clientes');
        $items[] = self::item('dashboard.barberia.club.index', 'sparkles', 'Club', null, ['match' => ['dashboard.barberia.club.*']]);
        $items[] = self::item('dashboard.barberia.promociones.index', 'megaphone', 'Promociones', null, ['match' => ['dashboard.barberia.promociones.*']]);
        if ($pos->ready() && $store->hasPos()) {
            $items[] = self::item('dashboard.pos.index', 'pos', 'Caja', 'Ventas', ['match' => ['dashboard.pos.*'], 'except' => ['dashboard.pos.documents.*']]);
            $items[] = self::item('dashboard.ventas.index', 'receipt', 'Ventas');
        }
        // Selling products is optional for a barbershop (Configuración → Módulos).
        if ($store->sellsProducts()) {
            $items[] = self::item('dashboard.productos.index', 'box', 'Productos', 'Tienda');
            $items[] = self::item('dashboard.inventario.index', 'inventory', 'Inventario');
            $items[] = self::item('dashboard.pedidos.index', 'cart', 'Pedidos');
        }
        $items[] = self::item('dashboard.resenas.index', 'star', 'Reseñas', 'Mi página');
        $items[] = self::item('dashboard.galeria.index', 'image', 'Fotos y videos');
        $items[] = self::item('dashboard.gateway.edit', 'wallet', 'Cobros en línea');
        $items[] = self::item('dashboard.store.edit', 'store', 'Datos del negocio', null, ['match' => ['dashboard.store.edit', 'dashboard.store.advanced']]);
        $items[] = self::item('dashboard.store.contact', 'phone', 'Contacto y redes', null, ['match' => ['dashboard.store.contact']]);
        $items[] = self::item('dashboard.whatsapp.index', 'chat', 'WhatsApp');

        return $items;
    }

    /** The point-of-sale system on its own. */
    private static function posSystem(PosSchema $pos): array
    {
        $items = [self::item('dashboard.index', 'grid', 'Inicio', 'Hoy')];

        if ($pos->ready()) {
            $items[] = self::item('dashboard.pos.index', 'pos', 'Vender', 'Vender', ['match' => ['dashboard.pos.*', 'dashboard.quotes.*', 'dashboard.returns.*', 'dashboard.price-lists.*'], 'except' => ['dashboard.pos.documents.*']]);
            $items[] = self::item('dashboard.ventas.index', 'receipt', 'Ventas');
            if ($pos->creditReady()) {
                $items[] = self::item('dashboard.receivables.index', 'coins', 'Por cobrar');
            }
        }
        $items[] = self::item('dashboard.clientes.index', 'users', 'Clientes');
        $items[] = self::item('dashboard.productos.index', 'box', 'Productos', 'Productos y stock');
        $items[] = self::item('dashboard.categorias.index', 'folder', 'Categorías');
        $items[] = self::item('dashboard.marcas.index', 'tag', 'Marcas');
        $items[] = self::item('dashboard.inventario.index', 'inventory', 'Inventario');
        $items[] = self::item('dashboard.compras.index', 'truck', 'Compras');
        $items[] = self::item('dashboard.ganancias.index', 'trend', 'Ganancias y pérdidas', 'Mi negocio');
        if ($pos->ready()) {
            $items[] = self::item('dashboard.pos.documents.edit', 'store', 'Datos y comprobantes');
        }

        return $items;
    }

    /** Modo simple: sell, see the day, keep the product list. Nothing else to get lost in. */
    private static function simple(PosSchema $pos): array
    {
        $items = [];
        if ($pos->ready()) {
            $items[] = self::item('dashboard.simple.index', 'pos', 'Vender', 'Hoy', ['match' => ['dashboard.simple.index']]);
            $items[] = self::item('dashboard.simple.today', 'trend', 'Cómo voy hoy', null, ['match' => ['dashboard.simple.today']]);
            $items[] = self::item('dashboard.ventas.index', 'receipt', 'Mis ventas');
        }
        $items[] = self::item('dashboard.clientes.index', 'users', 'Mis clientes', 'Mis clientes', ['match' => ['dashboard.clientes.*']]);
        $items[] = self::item('dashboard.productos.rapido', 'plus', 'Agregar productos', 'Mis productos', ['match' => ['dashboard.productos.rapido*']]);
        $items[] = self::item('dashboard.productos.index', 'box', 'Lista de productos', null, ['except' => ['dashboard.productos.rapido*']]);
        $items[] = self::item('dashboard.inventario.index', 'inventory', 'Stock');
        $items[] = self::item('dashboard.ganancias.index', 'trend', 'Ganancias', 'Mi negocio');

        return $items;
    }
}
