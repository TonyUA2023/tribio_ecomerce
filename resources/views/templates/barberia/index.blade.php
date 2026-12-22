{{--
    PÁGINA DE BARBERÍA — nació como el diseño exclusivo de Majestic Barber (clientes_custom/majestic-barber)
    y es también el diseño por defecto de toda barbería sin diseño propio. Cada diseño exclusivo lo incluye
    con su $brand (logo, nombre del club, colores) o reemplaza la vista entera.

    En vivo (servicios cargados en Barbería → Servicios) todo sale del panel: servicios, horario,
    promoción vigente, Club, reseñas y galería (fotos y videos). Sin servicios cargados se muestra
    el contenido de ejemplo del bloque $mb y la reserva se avisa por WhatsApp.
--}}
@php
    $brand = array_merge([
        'club'   => 'Club ' . \Illuminate\Support\Str::of($store->name)->replaceMatches('/\b(barber[ií]a|barbershop|barber|shop)\b/i', '')->squish()->words(2, '')->title(),
        'logo'   => null,
        // Nombre en dos líneas: la primera grande y metálica, la segunda en serif.
        'name'   => str_contains(trim($store->name), ' ')
            ? [\Illuminate\Support\Str::beforeLast(trim($store->name), ' '), \Illuminate\Support\Str::afterLast(trim($store->name), ' ')]
            : [trim($store->name), 'Barbería'],
        // 'noir' (negro y blanco con detalles de barbería) es el diseño estándar; 'majestic' es el azul metálico de Majestic Barber.
        'theme'  => 'noir',
    ], $brand ?? []);
    $theme = $brand['theme'] === 'majestic' ? 'majestic' : 'noir';
    // The color the owner picked in Diseño; the column default (violeta) counts as "not picked".
    $storeAccent = $store->accent_color && preg_match('/^#[0-9a-f]{6}$/i', $store->accent_color)
        && strcasecmp($store->accent_color, '#8B5CF6') !== 0 ? $store->accent_color : null;
    $brand['accent'] ??= $storeAccent ?: ($theme === 'noir' ? '#b3261e' : '#2b6fa8');
    $accentRgb = implode(',', sscanf(ltrim($brand['accent'], '#'), '%02x%02x%02x'));
    // Nombre como lo escribió el dueño en el diseño estándar; en mayúsculas en el de Majestic.
    $nameA = $theme === 'noir' ? $brand['name'][0] : mb_strtoupper($brand['name'][0]);
    $mb = [
        'tagline'  => 'Tu estilo, a la altura de un rey',
        'intro'    => 'Cortes, degradados y barba con técnica de precisión. Reserva tu turno en un minuto y llega directo a tu silla.',
        'services' => [
            ['id' => 'clasico',     'name' => 'Corte clásico',       'desc' => 'Tijera y máquina, lavado y peinado con producto.',        'min' => 40, 'price' => 30, 'deposit' => 10, 'icon' => 'scissors'],
            ['id' => 'degradado',   'name' => 'Degradado / Fade',    'desc' => 'Low, mid o high fade con acabado a navaja.',              'min' => 45, 'price' => 35, 'deposit' => 10, 'icon' => 'clipper'],
            ['id' => 'corte_barba', 'name' => 'Corte + Barba',       'desc' => 'El combo completo: corte, perfilado y toalla caliente.',  'min' => 60, 'price' => 45, 'deposit' => 15, 'icon' => 'crown', 'popular' => true],
            ['id' => 'barba',       'name' => 'Perfilado de barba',  'desc' => 'Diseño, rebaje y aceite hidratante.',                     'min' => 30, 'price' => 25, 'deposit' => 10, 'icon' => 'beard'],
            ['id' => 'navaja',      'name' => 'Afeitado a navaja',   'desc' => 'Ritual con toalla caliente, espuma y bálsamo.',           'min' => 30, 'price' => 25, 'deposit' => 10, 'icon' => 'razor'],
            ['id' => 'nino',        'name' => 'Corte niño',          'desc' => 'Hasta 12 años, con paciencia y buen estilo.',             'min' => 30, 'price' => 20, 'deposit' => 5,  'icon' => 'scissors'],
        ],
        // Banner bajo la portada: solo se muestra si 'active' es true y no ha vencido.
        'promo' => [
            'active'  => true,
            'kicker'  => 'Promo de lanzamiento',
            'title'   => 'Corte + Barba',
            'text'    => 'Válido de lunes a jueves. Reserva en línea y asegura tu turno.',
            'old'     => 45,
            'price'   => 35,
            'service' => 'corte_barba',
            'until'   => '2027-01-31 23:59:59',
        ],
        // 0 = domingo … 6 = sábado. null = cerrado.
        'hours' => [
            1 => ['10:00', '21:00'], 2 => ['10:00', '21:00'], 3 => ['10:00', '21:00'],
            4 => ['10:00', '21:00'], 5 => ['10:00', '22:00'], 6 => ['09:00', '22:00'],
            0 => ['10:00', '16:00'],
        ],
        'club_stamps' => 10,
    ];

    // En vivo: servicios y horario reales del panel (Barbería → Servicios / Horario). Sin servicios cargados se
    // muestra el contenido de ejemplo de $mb y la reserva se avisa por WhatsApp.
    $liveServices = $store->exists && $store->isBarbershop() ? $store->barberServices()->active()->get() : collect();
    $live         = $liveServices->isNotEmpty();
    $bookServices = $live ? $liveServices->map->toPublicArray()->values()->all() : $mb['services'];
    // Sin un medio de cobro configurado la reserva se confirma sin anticipo: no se anuncia uno.
    if ($live && !app(\App\Services\Barbershop\DepositPayments::class)->canCollect($store)) {
        $bookServices = array_map(fn ($s) => ['deposit' => 0] + $s, $bookServices);
    }
    if ($live) {
        $displayHours = [];
        foreach ($store->barberHours()->whereNull('staff_user_id')->when(\App\Services\Barbershop\BarbershopSchema::barbersReady(), fn ($q) => $q->whereNull('barber_id'))->get() as $h) {
            $displayHours[$h->weekday][] = [$h->opens(), $h->closes()];
        }
    } else {
        $displayHours = array_map(fn ($h) => $h ? [$h] : null, $mb['hours']);
    }
    // The team: with two or more barbers the customer picks one (or "Cualquiera"); with one, the page says who attends.
    $bookTeam    = $live ? $store->bookingTeam()->map->publicCard()->values()->all() : [];
    $todayKey    = \App\Services\Barbershop\Availability::now()->format('Y-m-d');
    $bookingBase = rtrim($store->exists ? $store->url : url('/tienda/' . $store->slug), '/') . '/reservas';
    $bookingUrls = [
        'days'     => $bookingBase . '/dias',
        'slots'    => $bookingBase . '/horarios',
        'store'    => $bookingBase,
        'google'   => route('auth.google.redirect', ['store' => $store->slug]),
        'complete' => route('tribio-pass.complete'),
        'logout'   => route('customer.logout'),
    ];

    $storeBase   = rtrim($store->exists ? $store->url : url('/tienda/' . $store->slug), '/');
    $bookingUrls['club'] = $storeBase . '/club';
    $bookingUrls['work'] = $storeBase . '/trabajos';

    // Promoción: en vivo, la vigente del panel (Barbería → Promociones); en modo muestra, la de ejemplo.
    $promo = null;
    if ($live) {
        $p = $store->barberPromotions()->running()->whereHas('service', fn ($q) => $q->where('is_active', true))
            ->with('service')->orderBy('ends_at')->first();
        if ($p) {
            $promo = [
                'id' => $p->id, 'kicker' => $p->kicker ?: 'Promoción', 'title' => $p->title, 'text' => $p->description,
                'old' => (float) $p->service->price, 'price' => (float) $p->promo_price, 'service' => $p->barber_service_id,
                'until' => $p->ends_at->toIso8601String(), 'members_only' => $p->members_only, 'image' => $p->image_url,
                'deposit' => app(\App\Services\Barbershop\DepositPayments::class)->canCollect($store) ? $p->service->depositAmount((float) $p->promo_price) : 0,
            ];
        }
    } elseif ($mb['promo']['active'] && now()->lt(\Illuminate\Support\Carbon::parse($mb['promo']['until']))) {
        $promo = $mb['promo'] + ['id' => null, 'members_only' => false, 'image' => null];
    }
    $promoActive = $promo !== null;
    $fmtMoney    = fn ($n) => fmod((float) $n, 1) ? number_format((float) $n, 2) : number_format((float) $n, 0);
    $initial     = mb_strtoupper(mb_substr($store->name, 0, 1));
    $logo        = $store->logo_path ? $store->logo_url : ($brand['logo'] ?: 'data:image/svg+xml,' . rawurlencode($theme === 'noir'
        ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#0b0b0b"/><circle cx="32" cy="32" r="27" fill="none" stroke="#fff" stroke-width=".7"/><text x="32" y="43" font-family="Georgia,serif" font-style="italic" font-size="30" fill="#fff" text-anchor="middle">' . e($initial) . '</text></svg>'
        : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="' . $brand['accent'] . '"/><text x="32" y="44" font-family="Arial,sans-serif" font-size="34" font-weight="700" fill="#fff" text-anchor="middle">' . e($initial) . '</text></svg>'));
    $cover       = $store->cover_path ? $store->cover_url : null;
    // Portada con slides: las fotos marcadas «Usar en portada» en Galería (en su orden), hasta 6.
    $slides      = $store->galleryItems()->where('is_active', true)->where('type', 'hero')->orderBy('sort_order')->orderBy('id')->limit(6)->get()
        ->reject(fn ($item) => $item->isVideo())->values();
    $waDigits    = preg_replace('/[^0-9]/', '', $store->whatsapp_phone ?? '');
    $waBase      = $waDigits ? "https://wa.me/{$waDigits}" : null;
    $address     = trim(collect([$store->address, $store->city])->filter()->implode(', '));
    $dayNames    = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 0 => 'Domingo'];
    $today       = \App\Services\Barbershop\Availability::now()->dayOfWeek;
    $todayHours  = $displayHours[$today] ?? null;
    // $allProducts llega paginado: se toman sus productos, no el arreglo del paginador.
    $pageItems   = $allProducts instanceof \Illuminate\Pagination\AbstractPaginator ? $allProducts->getCollection() : collect($allProducts ?? []);
    $products    = collect($featuredProducts ?? [])->isNotEmpty() ? collect($featuredProducts) : $pageItems;
    $products    = $store->sellsProducts() ? $products->take(8) : collect();
    $media       = collect($galleryItems ?? []);
    // «Nuestro trabajo»: fotos y reels juntos, en el orden del panel (cuadrícula pequeña + visor vertical).
    $work        = $media->values();
    $fmtHour     = fn (string $h) => \Illuminate\Support\Carbon::createFromFormat('H:i', $h)->format('g:i a');

    // Tribio Pass del visitante: los términos se aceptan una sola vez al crear/completar la cuenta.
    $authUser    = auth()->user();
    $customer    = $authUser && $authUser->canUseCustomerPortal() ? [
        'name'             => $authUser->name,
        'phone'            => $authUser->phone,
        'terms_accepted'   => $authUser->hasAcceptedTerms(),
        'profile_complete' => $authUser->hasCompleteProfile(),
        'whatsapp'         => $authUser->whatsapp_opt_in_at !== null,
    ] : null;
    $googleReady = filled(config('services.google.client_id'));
    $workFeed    = $store->exists && $work->isNotEmpty()
        ? app(\App\Services\Barbershop\WorkFeed::class)->publicItems($store, $work, $customer ? $authUser : null)
        : [];
    // The owner (or their team) looking at a page still in example mode gets told why, and what to do.
    $ownerPreview = !$live && $store->exists && $store->isBarbershop() && $authUser
        && app(\App\Services\Team\TeamAccess::class)->manages($authUser, $store);

    // Club y reseñas: reales en vivo; en modo muestra, la tarjeta de ejemplo y sin reseñas.
    $club = $live ? app(\App\Services\Barbershop\Club::class)->publicCard($store, $customer ? $authUser : null)
        : ['enabled' => true, 'target' => $mb['club_stamps'], 'auto' => 0, 'status' => null, 'stamps' => 6, 'rewards' => 0];
    $reviewsApi    = app(\App\Services\Barbershop\BarberReviews::class);
    $reviews       = $live ? $reviewsApi->summary($store) : ['count' => 0, 'average' => null, 'latest' => []];
    $pendingAppt   = $live && $customer ? $reviewsApi->pendingFor($store, $authUser) : null;
    $pendingReview = $pendingAppt ? [
        'id' => $pendingAppt->id, 'service' => $pendingAppt->service_name,
        'date' => $pendingAppt->starts_at->setTimezone(\App\Services\Barbershop\Availability::tz())->locale('es')->isoFormat('dddd D [de] MMMM'),
    ] : null;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>{{ $store->name }} — Barbería · Reserva tu cita en línea</title>
    <meta name="description" content="{{ $store->description ?: $mb['intro'] }}">
    <meta name="theme-color" content="{{ $theme === 'noir' ? '#0b0b0b' : '#0f1115' }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta property="og:title" content="{{ $store->name }} — {{ $mb['tagline'] }}">
    <meta property="og:description" content="{{ $mb['intro'] }}">
    <meta property="og:image" content="{{ $logo }}">
    <link rel="icon" href="{{ $store->favicon_path ? asset('storage/' . $store->favicon_path) : $logo }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    @if($theme === 'noir')
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,500;0,600;1,400;1,500&family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @else
    <link href="https://fonts.googleapis.com/css2?family=Bebas+Neue&family=Inter:wght@400;500;600;700;800&family=Roboto+Slab:wght@400;600&display=swap" rel="stylesheet">
    @endif
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    <style>
        :root {
            --bg: #0f1115; --bg-2: #14171c; --card: #191d23; --card-2: #1f242b; --line: #2a3039;
            --text: #e9edf2; --muted: #9aa4b0; --silver: #c9d0d9;
            --blue: {{ $brand['accent'] }}; --blue-2: color-mix(in srgb, var(--blue) 72%, #fff); --blue-deep: color-mix(in srgb, var(--blue) 45%, #000);
            --radius: 18px;
            /* Valores del diseño azul metálico; el diseño estándar (noir) los cambia más abajo. */
            --glow: 74,149,214; --accent-rgb: 43,111,168; --deep-rgb: 12,60,96; --mid-rgb: 29,90,140; --bg-rgb: 15,17,21;
            --metal: linear-gradient(180deg, #8cc3f0 0%, #4a95d6 30%, #2b6fa8 60%, #0c3c60 100%);
            --promo-bg: linear-gradient(120deg, #0c3c60 0%, #1d5a8c 45%, #2b6fa8 100%);
            --pole-blue: #0c3c60; --hero-top: #1a1e25;
            --f-display: 'Bebas Neue', sans-serif; --f-alt: 'Roboto Slab', serif; --f-body: 'Inter', system-ui, sans-serif;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html { scroll-behavior: smooth; }
        body { font-family: var(--f-body); background: var(--bg); color: var(--text); line-height: 1.55; -webkit-font-smoothing: antialiased; }
        a { color: inherit; text-decoration: none; }
        img { max-width: 100%; display: block; }
        button { font: inherit; cursor: pointer; border: 0; background: none; color: inherit; }
        [x-cloak] { display: none !important; }

        .wrap { width: min(1180px, 100% - 40px); margin-inline: auto; }
        .display { font-family: var(--f-display); letter-spacing: .02em; line-height: .92; font-weight: 400; }
        .slab { font-family: var(--f-alt); }
        .metal { background: var(--metal); -webkit-background-clip: text; background-clip: text; color: transparent; }
        .silver { background: linear-gradient(180deg, #f2f5f8 0%, #aeb7c2 55%, #6b7480 100%); -webkit-background-clip: text; background-clip: text; color: transparent; }
        .kicker { display: inline-flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 700; letter-spacing: .18em; text-transform: uppercase; color: var(--blue-2); }
        .kicker svg { width: 16px; height: 16px; }
        .section { padding: 96px 0; }
        .section-head { text-align: center; max-width: 640px; margin: 0 auto 48px; }
        .section-head h2 { font-size: clamp(44px, 6vw, 68px); margin: 10px 0 12px; }
        .section-head p { color: var(--muted); }

        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 10px; height: 52px; padding: 0 26px; border-radius: 999px; font-weight: 700; font-size: 15px; transition: transform .15s ease, box-shadow .2s ease, background .2s ease; white-space: nowrap; }
        .btn svg { width: 18px; height: 18px; }
        .btn-blue { background: linear-gradient(180deg, var(--blue-2), var(--blue)); color: #fff; box-shadow: 0 10px 30px -10px rgba(var(--glow),.7), inset 0 1px 0 rgba(255,255,255,.25); }
        .btn-blue:hover { transform: translateY(-2px); box-shadow: 0 16px 36px -10px rgba(var(--glow),.85), inset 0 1px 0 rgba(255,255,255,.25); }
        .btn-ghost { border: 1px solid var(--line); background: rgba(255,255,255,.03); }
        .btn-ghost:hover { border-color: var(--blue-2); }
        .btn.is-off { opacity: .45; cursor: not-allowed; transform: none; }
        .btn-sm { height: 42px; padding: 0 18px; font-size: 14px; }

        /* Header */
        .header { position: sticky; top: 0; z-index: 40; backdrop-filter: blur(14px); background: rgba(var(--bg-rgb),.78); border-bottom: 1px solid rgba(255,255,255,.05); }
        .header .wrap { display: flex; align-items: center; justify-content: space-between; height: 72px; gap: 20px; }
        .brand { display: flex; align-items: center; gap: 12px; }
        .brand img { width: 46px; height: 46px; border-radius: 12px; object-fit: cover; box-shadow: 0 0 0 1px var(--line); }
        .brand b { font-family: var(--f-display); font-size: 26px; letter-spacing: .06em; line-height: 1; display: block; }
        .brand small { font-family: var(--f-alt); color: var(--muted); font-size: 12px; letter-spacing: .12em; }
        .nav { display: flex; gap: 28px; font-size: 14px; font-weight: 600; color: var(--muted); }
        .nav a:hover { color: var(--text); }
        @media (max-width: 900px) { .nav { display: none; } }

        /* Hero */
        .hero { position: relative; overflow: hidden; padding: 72px 0 120px; isolation: isolate; }
        .hero::before { content: ""; position: absolute; inset: 0; z-index: -2;
            background:
                radial-gradient(900px 500px at 78% 30%, rgba(var(--accent-rgb),.28), transparent 60%),
                radial-gradient(700px 500px at 10% 90%, rgba(var(--deep-rgb),.45), transparent 60%),
                linear-gradient(180deg, var(--hero-top) 0%, var(--bg) 100%);
            -webkit-mask-image: linear-gradient(180deg, #000 70%, transparent); mask-image: linear-gradient(180deg, #000 70%, transparent); }
        .hero::after { content: ""; position: absolute; inset: 0; z-index: -1; opacity: .07;
            background-image: repeating-linear-gradient(115deg, #fff 0 1px, transparent 1px 7px); mask-image: linear-gradient(180deg, #000, transparent 85%); }
        .hero.has-cover::before { background: linear-gradient(90deg, rgba(var(--bg-rgb),.96) 0%, rgba(var(--bg-rgb),.75) 50%, rgba(var(--bg-rgb),.45) 100%), var(--cover) center/cover no-repeat; }
        .hero-grid { display: grid; grid-template-columns: 1.1fr .9fr; gap: 48px; align-items: center; }
        .hero h1 { font-size: clamp(76px, 12vw, 156px); }
        .hero h1 .slab { display: block; font-size: .38em; letter-spacing: .1em; margin-top: 6px; font-weight: 400; }
        .hero .tagline { font-size: clamp(20px, 2.4vw, 26px); font-weight: 700; margin: 26px 0 12px; }
        .hero .intro { color: var(--muted); max-width: 520px; font-size: 17px; }
        .hero-ctas { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 34px; }
        .chips { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 30px; }
        .chip { display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px; background: rgba(255,255,255,.04); border: 1px solid var(--line); font-size: 13px; color: var(--silver); }
        .chip .dot { width: 8px; height: 8px; border-radius: 50%; background: #34d399; box-shadow: 0 0 0 4px rgba(52,211,153,.15); }
        .chip .dot.off { background: #f87171; box-shadow: 0 0 0 4px rgba(248,113,113,.15); }
        .hero-art { position: relative; justify-self: center; width: min(440px, 100%); aspect-ratio: 1; }
        .hero-art .ring { position: absolute; inset: -6%; border-radius: 50%; border: 1px dashed rgba(var(--glow),.35); animation: spin 60s linear infinite; }
        .hero-art .ring.r2 { inset: -14%; border-style: solid; border-color: rgba(255,255,255,.05); animation-duration: 90s; animation-direction: reverse; }
        .hero-art .glow { position: absolute; inset: 10%; border-radius: 50%; background: radial-gradient(circle, rgba(var(--glow),.45), transparent 70%); filter: blur(30px); }
        .hero-art img { position: relative; width: 100%; height: 100%; object-fit: cover; border-radius: 32px; box-shadow: 0 40px 80px -30px rgba(0,0,0,.9), 0 0 0 1px rgba(255,255,255,.06); }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (max-width: 900px) {
            .hero { padding: 40px 0 90px; text-align: center; }
            .hero-grid { grid-template-columns: 1fr; }
            .hero-art { order: -1; width: min(200px, 56%); }
            .hero .intro { margin-inline: auto; }
            .chips { justify-content: center; }
            /* En celular ya están el botón del header y la barra fija inferior: sin botones duplicados en la portada. */
            .hero-ctas { display: none; }
        }
        /* Celular: portada mínima (nombre, frase y si está abierto) para que los servicios se vean de inmediato.
           El logo ya está en el header; la descripción y los demás chips sobran aquí. */
        @media (max-width: 640px) {
            .hero { padding: 22px 0 78px; }
            .hero-art, .hero .intro, .chip:not(:first-child) { display: none; }
            .hero .kicker { font-size: 11px; }
            .hero h1 { font-size: clamp(50px, 15vw, 68px); }
            .hero h1 .slab { margin-top: 2px; }
            .hero .tagline { font-size: 16px; margin: 10px 0 0; }
            .chips { margin-top: 14px; }
        }

        /* ═══ Portada con slides: fotos de fondo a todo lo ancho que se funden con un zoom lento,
           barras de progreso, contador «01 / 03», flechas de vidrio y entrada escalonada del texto ═══ */
        .hero.has-slides { min-height: min(92vh, 880px); display: grid; align-content: center; padding: 120px 0 170px; }
        .hero.has-slides .hero-grid { grid-template-columns: minmax(0, 720px); }
        .hero.has-slides .hero-art { display: none; }
        .hero.has-slides::after { display: none; }
        .hero.has-slides::before { background:
            linear-gradient(90deg, rgba(var(--bg-rgb),.95) 0%, rgba(var(--bg-rgb),.8) 38%, rgba(var(--bg-rgb),.35) 72%, rgba(var(--bg-rgb),.15) 100%),
            linear-gradient(180deg, rgba(var(--bg-rgb),.6) 0%, transparent 24%, transparent 64%, rgb(var(--bg-rgb)) 100%); }
        .hero.has-slides .intro { color: var(--text); opacity: .8; }
        .hero.has-slides .chip { background: rgba(255,255,255,.06); border-color: rgba(255,255,255,.16); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
        .hero.has-slides .hero-grid > div > * { animation: hero-rise .9s cubic-bezier(.2,.7,.2,1) both; }
        .hero.has-slides .hero-grid > div > :nth-child(2) { animation-delay: .08s; }
        .hero.has-slides .hero-grid > div > :nth-child(3) { animation-delay: .18s; }
        .hero.has-slides .hero-grid > div > :nth-child(4) { animation-delay: .26s; }
        .hero.has-slides .hero-grid > div > :nth-child(n+5) { animation-delay: .34s; }
        @keyframes hero-rise { from { opacity: 0; transform: translateY(26px); filter: blur(6px); } to { opacity: 1; transform: none; filter: none; } }
        .hero-slides { position: absolute; inset: 0; z-index: -3; overflow: hidden; background: rgb(var(--bg-rgb)); }
        .hero-slide { position: absolute; inset: 0; opacity: 0; transition: opacity 1.6s cubic-bezier(.4,0,.2,1); }
        .hero-slide.on { opacity: 1; }
        .hero-slide img { width: 100%; height: 100%; object-fit: cover; transform: scale(1.12) translateX(1.5%); transition: transform 8s cubic-bezier(.2,.6,.3,1); }
        .hero-slide.on img { transform: scale(1.02) translateX(0); }
        /* Navegación: contador + barras + flechas, alineadas con el contenido. */
        .hero-nav { position: absolute; z-index: 1; left: 0; right: 0; bottom: 44px; display: flex; align-items: center; gap: 22px; }
        .hero.has-promo .hero-nav { bottom: 96px; }
        .hero-count { display: inline-flex; align-items: center; gap: 10px; font: 600 12px/1 var(--f-alt, inherit); letter-spacing: .2em; color: rgba(255,255,255,.55); font-variant-numeric: tabular-nums; }
        .hero-count b { color: #fff; font-weight: 700; }
        .hero-count i { width: 26px; height: 1px; background: rgba(255,255,255,.35); }
        .hero-bars { display: flex; gap: 6px; flex: 0 1 260px; }
        .hero-bars button { flex: 1; height: 30px; display: flex; align-items: center; border: 0; background: none; cursor: pointer; padding: 0; }
        .hero-bars i { position: relative; display: block; width: 100%; height: 2px; border-radius: 2px; background: rgba(255,255,255,.22); overflow: hidden; }
        .hero-bars i::after { content: ""; position: absolute; inset: 0; background: #fff; transform: scaleX(0); transform-origin: left; }
        .hero-bars button.done i::after { transform: scaleX(1); }
        .hero-bars button.on i::after { animation: hero-fill var(--slide-ms, 6000ms) linear forwards; }
        .hero.is-paused .hero-bars button.on i::after { animation: none; transform: scaleX(1); }
        @keyframes hero-fill { to { transform: scaleX(1); } }
        .hero-bars button:focus-visible { outline: 2px solid #fff; outline-offset: 2px; border-radius: 2px; }
        .hero-arrows { margin-left: auto; display: flex; gap: 10px; }
        .hero-arrows button { width: 48px; height: 48px; display: grid; place-items: center; border-radius: 50%; color: #fff; cursor: pointer;
            background: rgba(255,255,255,.06); border: 1px solid rgba(255,255,255,.2); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); transition: background .25s ease, transform .25s ease; }
        .hero-arrows button:hover { background: rgba(255,255,255,.16); transform: translateY(-2px); }
        .hero-arrows button:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }
        @media (max-width: 900px) {
            .hero.has-slides { min-height: 76vh; min-height: 76svh; padding: 96px 0 150px; align-content: end; }
            .hero.has-slides .hero-grid { grid-template-columns: 1fr; }
            .hero.has-slides::before { background: linear-gradient(180deg, rgba(var(--bg-rgb),.3) 0%, rgba(var(--bg-rgb),.4) 38%, rgba(var(--bg-rgb),.88) 76%, rgb(var(--bg-rgb)) 100%); }
            .hero.has-slides.has-promo { padding-bottom: 190px; }
            .hero-nav { justify-content: center; }
            .hero-arrows { display: none; }
        }
        @media (max-width: 640px) {
            .hero.has-slides { min-height: 66vh; min-height: 66svh; padding: 76px 0 120px; }
            .hero.has-slides.has-promo { padding-bottom: 150px; }
            .hero-nav { bottom: 30px; gap: 16px; }
            .hero.has-promo .hero-nav { bottom: 80px; }
            .hero-bars { flex-basis: 150px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .hero-slide, .hero-slide img { transition: none; } .hero-slide img { transform: none; }
            .hero.has-slides .hero-grid > div > * { animation: none; }
        }

        /* Promo banner (bajo la portada) */
        .promo-wrap { position: relative; z-index: 2; margin-top: -64px; }
        .promo { position: relative; overflow: hidden; border-radius: 26px; padding: 34px 40px; display: grid; grid-template-columns: auto 1fr auto; gap: 32px; align-items: center;
            background: var(--promo-bg); box-shadow: 0 30px 60px -25px rgba(var(--accent-rgb),.75), inset 0 1px 0 rgba(255,255,255,.18); }
        .promo::before { content: ""; position: absolute; right: -40px; top: -60%; width: 220px; height: 220%; transform: rotate(18deg); opacity: .16;
            background: repeating-linear-gradient(180deg, #fff 0 22px, #c0392b 22px 44px, #fff 44px 66px, var(--pole-blue) 66px 88px); }
        .promo::after { content: ""; position: absolute; inset: 0; background: radial-gradient(500px 200px at 20% 0%, rgba(255,255,255,.18), transparent 70%); pointer-events: none; }
        .promo > * { position: relative; z-index: 1; }
        .promo-badge { width: 112px; height: 112px; border-radius: 50%; display: grid; place-items: center; text-align: center; background: #fff; color: var(--blue-deep); box-shadow: 0 10px 30px rgba(0,0,0,.35); transform: rotate(-8deg); }
        .promo-badge b { font-family: var(--f-display); font-size: 40px; line-height: .9; display: block; }
        .promo-badge span { font-size: 11px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
        .promo h3 { font-size: clamp(38px, 5vw, 56px); }
        .promo .kicker { color: #cfe6fb; }
        .promo p { color: #dbe9f6; margin-top: 6px; }
        .promo .prices { display: flex; align-items: baseline; gap: 14px; margin-top: 10px; }
        .promo .prices s { color: #a9c6e0; font-size: 18px; }
        .promo .prices strong { font-family: var(--f-display); font-size: 44px; line-height: 1; }
        .countdown { display: flex; gap: 8px; margin-bottom: 14px; justify-content: center; }
        .countdown div { min-width: 58px; padding: 8px 6px; border-radius: 12px; background: rgba(0,0,0,.25); text-align: center; border: 1px solid rgba(255,255,255,.15); }
        .countdown b { font-family: var(--f-display); font-size: 28px; line-height: 1; display: block; }
        .countdown span { font-size: 10px; letter-spacing: .12em; text-transform: uppercase; color: #cfe6fb; }
        .promo .btn-white { background: #fff; color: var(--blue-deep); box-shadow: 0 12px 30px -10px rgba(0,0,0,.5); }
        .promo .btn-white:hover { transform: translateY(-2px); }
        @media (max-width: 900px) {
            .promo { grid-template-columns: 1fr; text-align: center; padding: 30px 22px; gap: 20px; }
            .promo-badge { margin: 0 auto; width: 96px; height: 96px; }
            .promo .prices { justify-content: center; }
        }

        /* Team: pick a barber (booking) and "Nuestro equipo" */
        .barbers { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 6px; margin-bottom: 4px; scrollbar-width: none; }
        .barber { flex: 0 0 auto; width: 104px; display: flex; flex-direction: column; align-items: center; gap: 3px; padding: 12px 8px; border-radius: 14px; border: 1px solid var(--line); background: var(--card); text-align: center; }
        .barber.sel { border-color: var(--blue-2); background: rgba(var(--glow),.14); }
        .barber .av { width: 46px; height: 46px; border-radius: 50%; object-fit: cover; display: grid; place-items: center; background: rgba(var(--glow),.16); color: var(--blue-2); font-weight: 800; margin-bottom: 4px; }
        .barber b { font-size: 13px; line-height: 1.2; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .barber small { font-size: 11px; color: var(--muted); max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .team { display: flex; flex-wrap: wrap; justify-content: center; gap: 18px; }
        .team .member { flex: 0 1 220px; }
        .member { padding: 22px; border-radius: var(--radius); border: 1px solid var(--line); background: linear-gradient(180deg, var(--card-2), var(--card)); text-align: center; display: flex; flex-direction: column; align-items: center; gap: 6px; }
        .member .av { width: 96px; height: 96px; border-radius: 50%; object-fit: cover; display: grid; place-items: center; font-family: var(--f-display); font-size: 36px; background: rgba(var(--glow),.14); color: var(--blue-2); margin-bottom: 8px; }
        .member h3 { font-size: 18px; font-weight: 800; }
        .member p { color: var(--muted); font-size: 13px; min-height: 18px; }
        .member .btn { margin-top: 10px; }

        /* Services */
        .services { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; }
        @media (max-width: 1000px) { .services { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 640px) { .services { grid-template-columns: 1fr; } }
        .svc { position: relative; padding: 26px; border-radius: var(--radius); background: linear-gradient(180deg, var(--card-2), var(--card)); border: 1px solid var(--line); display: flex; flex-direction: column; transition: transform .2s ease, border-color .2s ease; }
        .svc:hover { transform: translateY(-4px); border-color: rgba(var(--glow),.55); }
        .svc.popular { border-color: rgba(var(--glow),.6); box-shadow: 0 20px 50px -30px rgba(var(--glow),.8); }
        .svc .tag { position: absolute; top: 18px; right: 18px; font-size: 11px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; padding: 5px 10px; border-radius: 999px; background: var(--blue); color: #fff; }
        .svc .ico { width: 54px; height: 54px; border-radius: 14px; display: grid; place-items: center; background: rgba(var(--glow),.12); color: var(--blue-2); margin-bottom: 18px; }
        .svc .ico svg { width: 28px; height: 28px; }
        .svc h3 { font-size: 19px; font-weight: 800; }
        .svc p { color: var(--muted); font-size: 14px; margin: 6px 0 18px; flex: 1; }
        .svc .meta { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; padding-top: 16px; border-top: 1px solid var(--line); }
        .svc .price { font-family: var(--f-display); font-size: 38px; line-height: 1; }
        .svc .sub { font-size: 12px; color: var(--muted); display: flex; gap: 10px; margin-top: 4px; }

        /* Steps */
        .steps { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; counter-reset: step; }
        @media (max-width: 800px) { .steps { grid-template-columns: 1fr; } }
        .step { padding: 28px; border-radius: var(--radius); border: 1px solid var(--line); background: var(--bg-2); position: relative; }
        .step::before { counter-increment: step; content: "0" counter(step); font-family: var(--f-display); font-size: 64px; line-height: 1; position: absolute; right: 22px; top: 14px; color: rgba(var(--glow),.18); }
        .step h4 { font-size: 18px; margin-bottom: 6px; }
        .step p { color: var(--muted); font-size: 14px; }

        /* Club */
        .club { display: grid; grid-template-columns: 1fr 1fr; gap: 48px; align-items: center; padding: 48px; border-radius: 28px; border: 1px solid var(--line);
            background: radial-gradient(600px 300px at 100% 0%, rgba(var(--accent-rgb),.25), transparent 60%), var(--bg-2); }
        @media (max-width: 900px) { .club { grid-template-columns: 1fr; padding: 30px 22px; text-align: center; } }
        .club h2 { font-size: clamp(44px, 6vw, 64px); margin: 10px 0 14px; }
        .club p { color: var(--muted); }
        .club ul { list-style: none; margin: 20px 0 28px; display: grid; gap: 10px; }
        .club li { display: flex; gap: 10px; align-items: flex-start; font-size: 15px; }
        .club li svg { flex: none; width: 20px; height: 20px; color: var(--blue-2); margin-top: 2px; }
        @media (max-width: 900px) { .club ul { max-width: 440px; margin-inline: auto; } .club li { justify-content: flex-start; text-align: left; } }
        .card-club { aspect-ratio: 1.6; border-radius: 22px; padding: 26px; display: flex; flex-direction: column; justify-content: space-between;
            background: linear-gradient(135deg, #1b2129 0%, #0f1318 60%), #111; border: 1px solid rgba(255,255,255,.08); box-shadow: 0 40px 70px -35px rgba(0,0,0,.9), inset 0 1px 0 rgba(255,255,255,.08); position: relative; overflow: hidden; }
        .card-club::after { content: ""; position: absolute; inset: 0; background: linear-gradient(115deg, transparent 30%, rgba(255,255,255,.07) 45%, transparent 60%); }
        .card-club .top { display: flex; justify-content: space-between; align-items: center; }
        .card-club .top img { width: 44px; height: 44px; border-radius: 10px; }
        .stamps { display: grid; grid-template-columns: repeat(5, 1fr); gap: 10px; }
        .stamp { aspect-ratio: 1; border-radius: 50%; border: 1.5px dashed rgba(201,208,217,.3); display: grid; place-items: center; color: rgba(201,208,217,.25); }
        .stamp.on { border: 0; background: linear-gradient(180deg, var(--blue-2), var(--blue-deep)); color: #fff; box-shadow: 0 6px 14px -6px rgba(var(--glow),.9); }
        .stamp.gift { border-color: #e7c46a; color: #e7c46a; }
        .stamp svg { width: 55%; height: 55%; }
        @media (max-width: 600px) { .card-club { aspect-ratio: auto; gap: 22px; padding: 22px; } .card-club .top b { font-size: 24px !important; } }
        .club-state p { color: var(--text); margin-bottom: 8px; }
        .club-state .err, .review-ask .err { color: #ff8a80; font-size: 13px; margin-top: 8px; }
        .promo.has-img { background: linear-gradient(120deg, rgba(var(--deep-rgb),.96) 0%, rgba(var(--mid-rgb),.88) 55%, rgba(var(--accent-rgb),.55) 100%), var(--promo-img) center/cover; }
        .members-tag { display: inline-flex; align-items: center; gap: 6px; margin-top: 10px; padding: 5px 12px; border-radius: 999px; background: rgba(231,196,106,.16); color: #f1d58a; font-size: 12px; font-weight: 700; }
        .members-tag svg { width: 14px; height: 14px; }

        /* Reseñas */
        .reviews { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; }
        @media (max-width: 1000px) { .reviews { grid-template-columns: 1fr; } }
        .review { background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); padding: 22px; display: flex; flex-direction: column; gap: 12px; }
        .review p { color: var(--silver); font-size: 15px; }
        .review .rv-who { display: flex; flex-direction: column; font-size: 13px; margin-top: auto; }
        .review .rv-who span { color: var(--muted); }
        .review .reply { font-size: 13px; color: var(--muted); border-left: 2px solid var(--blue); padding-left: 10px; }
        .stars { display: flex; gap: 3px; }
        .stars svg { width: 16px; height: 16px; color: #39414c; }
        .stars svg.on { color: #e7c46a; }
        .rating-big { font-family: var(--f-display); font-size: 30px; color: #e7c46a; vertical-align: -3px; }
        .review-ask { display: flex; flex-wrap: wrap; align-items: center; gap: 16px 24px; padding: 22px 26px; border-radius: 20px; background: var(--card); border: 1px solid rgba(231,196,106,.35); }
        .review-ask > div:first-child { flex: 1 1 320px; }
        .review-ask p { color: var(--muted); font-size: 13px; margin-top: 4px; }
        .stars-input { display: flex; gap: 6px; }
        .stars-input button { width: 38px; height: 38px; color: #39414c; transition: transform .15s, color .15s; }
        .stars-input button.on { color: #e7c46a; }
        .stars-input button:hover { transform: scale(1.12); }
        .stars-input svg { width: 100%; height: 100%; }
        .review-form { flex: 1 1 100%; display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .review-form textarea { flex: 1 1 260px; background: var(--bg-2); border: 1px solid var(--line); border-radius: 12px; color: var(--text); padding: 10px 12px; font: inherit; resize: vertical; }

        /* Products */
        .products { display: grid; grid-template-columns: repeat(4, 1fr); gap: 18px; }
        @media (max-width: 1000px) { .products { grid-template-columns: repeat(2, 1fr); } }
        .prod { border-radius: var(--radius); overflow: hidden; background: var(--card); border: 1px solid var(--line); transition: border-color .2s; }
        .prod:hover { border-color: rgba(var(--glow),.55); }
        .prod .img { aspect-ratio: 1; background: #fff; }
        .prod .img img { width: 100%; height: 100%; object-fit: cover; }
        .prod .body { padding: 14px 16px 18px; }
        .prod h4 { font-size: 14px; font-weight: 700; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; min-height: 2.9em; }
        .prod .p { font-weight: 800; color: var(--blue-2); margin-top: 6px; }
        .prod .p s { color: var(--muted); font-weight: 500; font-size: 13px; margin-left: 6px; }

        /* Gallery */
        /* Reels: vertical videos, previews play muted while visible; tap opens them with sound */
        /* «Nuestro trabajo»: cuadrícula pequeña al estilo TikTok */
        .work-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 3px; max-width: 980px; margin: 0 auto; border-radius: 14px; overflow: hidden; }
        @media (min-width: 640px) { .work-grid { grid-template-columns: repeat(4, 1fr); } }
        @media (min-width: 1000px) { .work-grid { grid-template-columns: repeat(5, 1fr); } }
        .work-tile { position: relative; aspect-ratio: 3 / 4; background: var(--card); overflow: hidden; padding: 0; color: #fff; -webkit-tap-highlight-color: transparent; }
        .work-tile img, .work-tile video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; transition: transform .35s ease, filter .15s ease; }
        .work-tile:hover img, .work-tile:hover video { transform: scale(1.05); }
        .work-tile:active img, .work-tile:active video { filter: brightness(.8); }
        .work-tile::after { content: ''; position: absolute; inset: 0; background: linear-gradient(180deg, transparent 62%, rgba(0,0,0,.62)); pointer-events: none; }
        .work-tile:focus-visible { outline: 2px solid var(--blue-2); outline-offset: -2px; }
        .work-stat { position: absolute; z-index: 1; left: 6px; bottom: 5px; display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 700; text-shadow: 0 1px 4px rgba(0,0,0,.7); }
        .work-stat svg { width: 13px; height: 13px; }
        .work-kind { position: absolute; z-index: 1; top: 6px; right: 6px; width: 18px; height: 18px; filter: drop-shadow(0 1px 3px rgba(0,0,0,.8)); }
        .work-kind svg { width: 100%; height: 100%; }
        .work-svc { position: absolute; z-index: 1; top: 6px; left: 6px; width: 22px; height: 22px; border-radius: 50%; display: grid; place-items: center; background: rgba(0,0,0,.55); backdrop-filter: blur(4px); }
        .work-svc svg { width: 12px; height: 12px; }
        .work-more { display: flex; margin: 18px auto 0; }
        .reel-viewer { position: fixed; inset: 0; z-index: 90; background: #050608; animation: workIn .18s ease-out; }
        @keyframes workIn { from { opacity: 0; transform: scale(.97); } }
        .reel-track { height: 100%; overflow-y: auto; scroll-snap-type: y mandatory; scrollbar-width: none; overscroll-behavior: contain; }
        .reel-track::-webkit-scrollbar { display: none; }
        .reel-slide { position: relative; height: 100%; scroll-snap-align: start; scroll-snap-stop: always; display: grid; place-items: center; }
        .reel-frame { position: relative; height: 100%; max-height: 100dvh; aspect-ratio: 9 / 16; max-width: 100vw; background: #000; overflow: hidden; }
        @media (min-width: 801px) { .reel-frame { height: calc(100% - 40px); border-radius: 22px; } }
        .reel-frame video { width: 100%; height: 100%; object-fit: cover; display: block; }
        .reel-frame.is-wide video { object-fit: contain; }
        .reel-bar { position: absolute; z-index: 2; top: 10px; left: 12px; right: 12px; height: 3px; border-radius: 3px; background: rgba(255,255,255,.25); overflow: hidden; }
        .reel-bar i { display: block; height: 100%; width: 0; background: #fff; }
        .reel-info { position: absolute; z-index: 2; left: 16px; right: 84px; bottom: calc(80px + env(safe-area-inset-bottom)); color: #fff; text-shadow: 0 1px 8px rgba(0,0,0,.7); }
        .reel-info b { display: block; font-size: 16px; }
        .reel-info p { margin-top: 4px; font-size: 14px; line-height: 1.35; color: rgba(255,255,255,.92); }
        .work-chip { display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; padding: 5px 10px; border-radius: 8px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); font-size: 13px; font-weight: 700; text-shadow: none; }
        .work-chip svg { width: 14px; height: 14px; }
        .work-cta { position: absolute; z-index: 3; left: 14px; right: 14px; bottom: calc(14px + env(safe-area-inset-bottom)); height: 50px; }
        .reel-frame.is-photo > img { position: relative; z-index: 1; width: 100%; height: 100%; object-fit: contain; }
        .work-blur { position: absolute; inset: -30px; background: center / cover no-repeat; filter: blur(26px) brightness(.5); }
        .work-rail { position: absolute; z-index: 3; right: 8px; bottom: calc(92px + env(safe-area-inset-bottom)); display: flex; flex-direction: column; align-items: center; gap: 16px; }
        .work-avatar { width: 46px; height: 46px; border-radius: 50%; border: 2px solid #fff; object-fit: cover; background: #fff; margin-bottom: 4px; }
        .work-act { display: flex; flex-direction: column; align-items: center; gap: 3px; min-width: 48px; color: #fff; font-size: 12px; font-weight: 700; text-shadow: 0 1px 4px rgba(0,0,0,.6); -webkit-tap-highlight-color: transparent; }
        .work-act svg { width: 34px; height: 34px; filter: drop-shadow(0 2px 4px rgba(0,0,0,.45)); transition: transform .15s ease, color .15s ease; }
        .work-act:active svg { transform: scale(.85); }
        .work-act.is-on svg { color: #fe2c55; animation: workPop .35s ease; }
        @keyframes workPop { 50% { transform: scale(1.25); } }
        .work-burst { position: absolute; z-index: 3; top: 50%; left: 50%; width: 110px; height: 110px; margin: -55px 0 0 -55px; color: #fe2c55; pointer-events: none; animation: workBurst .8s ease forwards; }
        .work-burst svg { width: 100%; height: 100%; filter: drop-shadow(0 6px 18px rgba(0,0,0,.4)); }
        @keyframes workBurst { 0% { transform: scale(.3) rotate(-12deg); opacity: 0; } 25% { transform: scale(1.15) rotate(-12deg); opacity: 1; } 60% { transform: scale(1) rotate(-12deg); opacity: 1; } 100% { transform: scale(1.35) translateY(-60px) rotate(-12deg); opacity: 0; } }
        .work-sheet { position: fixed; inset: 0; z-index: 95; background: rgba(0,0,0,.35); display: flex; align-items: flex-end; justify-content: center; }
        .work-sheet-panel { width: min(560px, 100%); height: 70dvh; display: flex; flex-direction: column; background: #fff; color: #161823; border-radius: 16px 16px 0 0; padding-bottom: env(safe-area-inset-bottom); animation: workUp .22s ease-out; }
        .work-sheet-panel.is-small { height: auto; gap: 12px; padding: 24px 20px calc(20px + env(safe-area-inset-bottom)); text-align: center; }
        .work-sheet-panel.is-small b { font-size: 17px; }
        .work-sheet-panel.is-small p { color: #6b7280; font-size: 14px; }
        @keyframes workUp { from { transform: translateY(100%); } }
        .work-sheet header { position: relative; display: flex; align-items: center; justify-content: center; padding: 14px 48px; font-size: 14px; border-bottom: 1px solid #eee; }
        .work-sheet header button { position: absolute; right: 8px; top: 6px; width: 38px; height: 38px; font-size: 18px; color: #333; }
        .work-comments { flex: 1; overflow-y: auto; padding: 6px 16px; overscroll-behavior: contain; }
        .work-c { display: flex; gap: 10px; padding: 10px 0; }
        .work-c-av { flex: none; width: 34px; height: 34px; border-radius: 50%; display: grid; place-items: center; overflow: hidden; background: #e8edf3; color: #2b3440; font-weight: 800; }
        .work-c-av img { width: 100%; height: 100%; object-fit: cover; }
        .work-c small { color: #8a9099; font-size: 12px; }
        .work-c small b { color: #4b5563; }
        .work-c p { margin-top: 2px; font-size: 14px; line-height: 1.4; word-break: break-word; }
        .work-c button { margin-top: 4px; font-size: 12px; color: #8a9099; }
        .work-empty { padding: 40px 0; text-align: center; color: #8a9099; font-size: 14px; }
        .work-c-form { display: flex; gap: 8px; padding: 10px 12px 6px; border-top: 1px solid #eee; }
        .work-c-form > div { display: flex; gap: 8px; width: 100%; }
        .work-c-form input { flex: 1; min-width: 0; height: 44px; padding: 0 16px; border-radius: 999px; border: 1px solid #e3e3e3; background: #f4f5f7; color: #161823; font: inherit; font-size: 16px; }
        .work-c-form input:focus { outline: 2px solid color-mix(in srgb, var(--blue) 45%, transparent); }
        .work-c-form .send { padding: 0 10px; color: #fe2c55; font-weight: 800; }
        .work-c-form .send:disabled { opacity: .35; cursor: default; }
        .work-c-note { padding: 0 16px 8px; color: #8a9099; font-size: 11px; }
        .work-c-error { padding: 0 16px 6px; color: #d4183d; font-size: 13px; }
        .work-toast { position: fixed; z-index: 96; left: 50%; top: 42%; transform: translateX(-50%); max-width: 86vw; padding: 10px 18px; border-radius: 10px; background: rgba(0,0,0,.78); color: #fff; font-size: 14px; font-weight: 600; text-align: center; }
        .reel-frame::after { content: ''; position: absolute; inset: auto 0 0 0; height: 40%; background: linear-gradient(transparent, rgba(0,0,0,.75)); pointer-events: none; }
        .reel-tap { position: absolute; z-index: 2; inset: 0 0 90px 0; display: grid; place-items: center; background: transparent; }
        .reel-tap span { width: 74px; height: 74px; border-radius: 50%; display: grid; place-items: center; background: rgba(0,0,0,.45); backdrop-filter: blur(6px); }
        .reel-tap svg { width: 30px; height: 30px; margin-left: 4px; color: #fff; }
        .reel-ctrl { position: fixed; z-index: 91; width: 46px; height: 46px; border-radius: 50%; display: grid; place-items: center; background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.2); color: #fff; font-size: 18px; backdrop-filter: blur(8px); }
        .reel-ctrl.close { top: calc(14px + env(safe-area-inset-top)); right: 14px; }
        .reel-ctrl.sound { top: calc(14px + env(safe-area-inset-top)); right: 70px; font-size: 16px; }
        .reel-ctrl.prev, .reel-ctrl.next { right: max(16px, calc(50vw - 330px)); }
        .reel-ctrl.prev { top: calc(50% - 54px); } .reel-ctrl.next { top: calc(50% + 8px); }
        @media (max-width: 800px) { .reel-ctrl.prev, .reel-ctrl.next { display: none; } }

        /* Visit */
        .visit { display: grid; grid-template-columns: 1fr 1.2fr; gap: 24px; }
        @media (max-width: 900px) { .visit { grid-template-columns: 1fr; } }
        .panel { padding: 30px; border-radius: var(--radius); border: 1px solid var(--line); background: var(--bg-2); }
        .hours-row { display: flex; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid var(--line); font-size: 15px; }
        .hours-row:last-child { border-bottom: 0; }
        .hours-row.today { color: var(--blue-2); font-weight: 700; }
        .map { border-radius: var(--radius); overflow: hidden; border: 1px solid var(--line); min-height: 340px; background: var(--card); }
        .map iframe { width: 100%; height: 100%; min-height: 340px; border: 0; filter: grayscale(.6) invert(.9) hue-rotate(180deg) contrast(.9); }

        /* Footer */
        footer { border-top: 1px solid var(--line); padding: 40px 0 110px; color: var(--muted); font-size: 14px; }
        footer .wrap { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 20px; align-items: center; }
        footer nav { display: flex; gap: 20px; flex-wrap: wrap; }
        footer nav a:hover { color: var(--text); }
        @media (min-width: 901px) { footer { padding-bottom: 40px; } }

        /* Floating / mobile bar */
        .mobile-bar { position: fixed; left: 0; right: 0; bottom: 0; z-index: 45; padding: 12px 16px calc(12px + env(safe-area-inset-bottom)); background: rgba(var(--bg-rgb),.92); backdrop-filter: blur(12px); border-top: 1px solid var(--line); display: flex; gap: 10px; }
        .mobile-bar .btn { flex: 1; height: 50px; }
        .mobile-bar .wa { flex: none; width: 50px; padding: 0; border-radius: 50%; background: #25d366; color: #fff; }
        @media (min-width: 901px) { .mobile-bar { display: none; } }
        .wa-float { position: fixed; right: 24px; bottom: 24px; z-index: 45; width: 60px; height: 60px; border-radius: 50%; background: #25d366; color: #fff; display: grid; place-items: center; box-shadow: 0 14px 30px -8px rgba(37,211,102,.6); }
        .wa-float svg { width: 30px; height: 30px; }
        @media (max-width: 900px) { .wa-float { display: none; } }

        /* Booking sheet */
        .overlay { position: fixed; inset: 0; z-index: 60; background: rgba(5,7,10,.7); backdrop-filter: blur(4px); display: flex; align-items: center; justify-content: center; padding: 20px; }
        .sheet { width: min(560px, 100%); max-height: 92vh; display: flex; flex-direction: column; border-radius: 24px; background: var(--bg-2); border: 1px solid var(--line); box-shadow: 0 40px 100px -20px rgba(0,0,0,.9); overflow: hidden; }
        @media (max-width: 640px) { .overlay { padding: 0; align-items: flex-end; } .sheet { border-radius: 24px 24px 0 0; max-height: 94vh; } }
        .sheet-head { padding: 20px 22px 16px; border-bottom: 1px solid var(--line); }
        .sheet-head .row { display: flex; justify-content: space-between; align-items: center; }
        .sheet-head h3 { font-size: 30px; }
        .close { width: 38px; height: 38px; border-radius: 50%; display: grid; place-items: center; background: rgba(255,255,255,.05); }
        .progress { display: flex; gap: 6px; margin-top: 14px; }
        .progress i { flex: 1; height: 4px; border-radius: 4px; background: var(--line); transition: background .3s; }
        .progress i.on { background: var(--blue-2); }
        .sheet-body { padding: 20px 22px; overflow-y: auto; flex: 1; }
        .sheet-foot { padding: 16px 22px calc(16px + env(safe-area-inset-bottom)); border-top: 1px solid var(--line); display: flex; gap: 10px; }
        .sheet-foot .btn { flex: 1; }
        .label { font-size: 12px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: var(--muted); margin: 4px 0 12px; }
        .opt { width: 100%; text-align: left; display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 14px 16px; border-radius: 14px; border: 1px solid var(--line); background: var(--card); margin-bottom: 10px; transition: border-color .15s, background .15s; }
        .opt:hover { border-color: rgba(var(--glow),.5); }
        .opt.sel { border-color: var(--blue-2); background: rgba(var(--glow),.1); }
        .opt b { display: block; font-size: 15px; }
        .opt small { color: var(--muted); font-size: 13px; }
        .opt .pr { font-family: var(--f-display); font-size: 26px; }
        .days { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 6px; margin-bottom: 18px; scrollbar-width: none; }
        .day { flex: none; width: 64px; padding: 10px 0; border-radius: 14px; text-align: center; border: 1px solid var(--line); background: var(--card); }
        .day span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .1em; color: var(--muted); }
        .day b { font-family: var(--f-display); font-size: 28px; line-height: 1.1; }
        .day.sel { border-color: var(--blue-2); background: rgba(var(--glow),.14); }
        .day:disabled { opacity: .35; cursor: not-allowed; }
        .slots { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
        @media (max-width: 420px) { .slots { grid-template-columns: repeat(3, 1fr); } }
        .slot { padding: 11px 0; border-radius: 12px; border: 1px solid var(--line); background: var(--card); font-weight: 600; font-size: 14px; }
        .slot.sel { border-color: var(--blue-2); background: var(--blue); color: #fff; }
        .field { margin-bottom: 14px; }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: var(--silver); }
        .field input { width: 100%; height: 50px; border-radius: 12px; border: 1px solid var(--line); background: var(--card); color: var(--text); padding: 0 14px; font: inherit; outline: none; }
        .field input:focus { border-color: var(--blue-2); box-shadow: 0 0 0 4px rgba(var(--glow),.15); }
        .phone { display: flex; }
        .phone span { display: grid; place-items: center; padding: 0 14px; border: 1px solid var(--line); border-right: 0; border-radius: 12px 0 0 12px; background: var(--card-2); color: var(--muted); font-weight: 600; }
        .phone input { border-radius: 0 12px 12px 0; }
        .err { color: #f87171; font-size: 12px; margin-top: 6px; }
        .check { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; color: var(--silver); margin-bottom: 12px; cursor: pointer; }
        .check input { margin-top: 3px; width: 18px; height: 18px; accent-color: var(--blue-2); flex: none; }
        .check a { color: var(--blue-2); text-decoration: underline; }
        .summary { border-radius: 14px; background: var(--card); border: 1px solid var(--line); padding: 16px; margin: 6px 0 16px; font-size: 14px; }
        .summary div { display: flex; justify-content: space-between; padding: 5px 0; }
        .summary div span:first-child { color: var(--muted); }
        .summary .total { border-top: 1px dashed var(--line); margin-top: 6px; padding-top: 10px; font-weight: 800; color: var(--blue-2); }
        .privacy-note { display: flex; gap: 8px; font-size: 12px; color: var(--muted); margin-top: 4px; }
        .privacy-note svg { flex: none; width: 16px; height: 16px; margin-top: 1px; }
        .pay { display: grid; gap: 10px; margin-bottom: 8px; }
        .pay-timer { display: flex; align-items: center; justify-content: center; gap: 8px; font-size: 13px; color: var(--silver); margin: -4px 0 12px; }
        .pay-timer b { font-variant-numeric: tabular-nums; color: #fbbf24; }
        .pay-opt { border-radius: 14px; border: 1px solid var(--line); background: var(--card); overflow: hidden; }
        .pay-opt > button { width: 100%; display: flex; align-items: center; gap: 12px; padding: 14px 16px; background: none; border: 0; color: var(--text); font: inherit; font-weight: 700; text-align: left; cursor: pointer; }
        .pay-opt > button small { display: block; font-weight: 500; color: var(--muted); font-size: 12px; }
        .pay-opt > button .rad { width: 20px; height: 20px; border-radius: 50%; border: 2px solid var(--line); flex: none; }
        .pay-opt.on { border-color: var(--blue-2); }
        .pay-opt.on > button .rad { border: 6px solid var(--blue-2); }
        .pay-body { padding: 0 16px 16px; font-size: 14px; color: var(--silver); }
        .pay-body .num { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 14px; border-radius: 12px; background: var(--bg-2); border: 1px dashed var(--line); margin: 4px 0 12px; }
        .pay-body .num b { font-size: 18px; letter-spacing: .04em; color: var(--text); }
        .pay-body .num button { border: 0; background: rgba(var(--glow),.15); color: var(--blue-2); border-radius: 8px; padding: 6px 10px; font: inherit; font-size: 12px; font-weight: 700; cursor: pointer; }
        .pay-body img { display: block; width: 180px; height: 180px; object-fit: contain; margin: 0 auto 12px; border-radius: 12px; background: #fff; padding: 8px; }
        .pay-body .field { margin: 0 0 4px; }
        .proof { margin: 12px 0 4px; }
        .proof-pick { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 12px; border: 1px dashed var(--line); background: var(--bg-2); cursor: pointer; transition: border-color .15s; }
        .proof-pick:hover { border-color: var(--blue-2); }
        .proof-pick input { position: absolute; width: 1px; height: 1px; opacity: 0; }
        .proof-pick:focus-within { outline: 2px solid var(--blue-2); outline-offset: 2px; }
        .proof-pick svg { flex: none; width: 24px; height: 24px; color: var(--blue-2); }
        .proof-pick b, .proof-chip b { display: block; font-size: 14px; color: var(--text); }
        .proof-pick small, .proof-chip small { display: block; font-size: 12px; color: var(--muted); }
        .proof-chip { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border-radius: 12px; border: 1px solid var(--line); background: var(--bg-2); }
        .proof-chip img { width: 40px; height: 54px; object-fit: cover; border-radius: 6px; margin: 0; padding: 0; background: #fff; }
        .proof-chip span { flex: 1; min-width: 0; }
        .proof-chip button { width: 34px; height: 34px; border-radius: 50%; color: var(--muted); background: rgba(255,255,255,.05); }
        .note-ok { border-radius: 14px; padding: 14px 16px; background: rgba(52,211,153,.08); border: 1px solid rgba(52,211,153,.3); font-size: 14px; color: var(--silver); margin-bottom: 12px; }
        .note-warn { border-radius: 14px; padding: 14px 16px; background: rgba(251,191,36,.08); border: 1px solid rgba(251,191,36,.35); font-size: 14px; color: var(--silver); margin-bottom: 12px; }
        .pass { border-radius: 14px; padding: 16px; margin-bottom: 16px; background: rgba(var(--glow),.08); border: 1px solid rgba(var(--glow),.3); }
        .pass b { display: block; font-size: 15px; }
        .pass p { color: var(--muted); font-size: 13px; margin: 4px 0 14px; }
        .pass p:last-child { margin-bottom: 0; }
        .btn-google { width: 100%; background: #fff; color: #1f2937; border: 1px solid #e5e7eb; }
        .btn-google:hover { transform: translateY(-1px); box-shadow: 0 10px 24px -12px rgba(0,0,0,.6); }
        .btn-google svg { width: 20px; height: 20px; }
        .who { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 14px 16px; border-radius: 14px; background: rgba(52,211,153,.08); border: 1px solid rgba(52,211,153,.3); font-size: 14px; }
        .who svg { width: 18px; height: 18px; color: #34d399; flex: none; }
        .who > span { flex: 1; min-width: 0; }
        .who-edit { margin: 8px 2px 0; font-size: 12.5px; opacity: .75; }
        .who-edit a { color: inherit; font-weight: 700; text-decoration: underline; text-underline-offset: 2px; }
        .who > span span { white-space: nowrap; }
        .who button { margin-left: auto; color: var(--muted); font-size: 12px; text-decoration: underline; }
        .done { text-align: center; margin-bottom: 16px; color: var(--silver); font-size: 15px; }
        .done-ico { width: 64px; height: 64px; margin: 0 auto 12px; border-radius: 50%; display: grid; place-items: center; background: rgba(52,211,153,.12); color: #34d399; }
        .done-ico svg { width: 32px; height: 32px; }
        .empty { text-align: center; color: var(--muted); padding: 20px; border: 1px dashed var(--line); border-radius: 14px; font-size: 14px; }

        .reveal { opacity: 0; transform: translateY(18px); transition: opacity .7s ease, transform .7s ease; }
        .reveal.in { opacity: 1; transform: none; }
        @media (prefers-reduced-motion: reduce) { .reveal { opacity: 1; transform: none; } .hero-art .ring { animation: none; } html { scroll-behavior: auto; } }

        @if($theme === 'noir')
        /* ═══ Diseño estándar «Noir»: negro, blanco y los colores del poste de barbero, sin adornos. ═══ */
        :root {
            --bg: #0b0b0b; --bg-2: #111111; --card: #141414; --card-2: #181818; --line: #262626;
            --text: #f5f5f4; --muted: #a3a3a3; --silver: #d4d4d4;
            --blue-2: #fafafa; --blue-deep: #0b0b0b;
            --radius: 4px;
            --glow: 255,255,255; --accent-rgb: {{ $accentRgb }}; --deep-rgb: 0,0,0; --mid-rgb: 20,20,20; --bg-rgb: 11,11,11;
            --metal: none; --hero-top: #111111; --pole-blue: #1e3a8a;
            --pole: repeating-linear-gradient(135deg, var(--blue) 0 12px, #fff 12px 24px, var(--pole-blue) 24px 36px, #fff 36px 48px);
            --f-display: 'Playfair Display', Georgia, serif; --f-alt: 'Inter', system-ui, sans-serif; --f-body: 'Inter', system-ui, sans-serif;
        }
        body { font-feature-settings: "lnum" 1; }
        ::selection { background: #fff; color: #0b0b0b; }
        .display { letter-spacing: -.01em; line-height: 1.02; }
        .metal { background: none; color: var(--text); font-style: italic; }
        .silver { background: none; color: var(--muted); }
        .kicker { color: var(--silver); font-size: 11px; letter-spacing: .3em; font-weight: 600; }
        .kicker svg { display: none; }
        .kicker::before { content: ""; width: 28px; height: 1px; background: var(--blue); }
        .section-head .kicker::after { content: ""; width: 28px; height: 1px; background: var(--blue); }
        .section { padding: 104px 0; }
        .section-head h2 { font-size: clamp(36px, 4.8vw, 58px); margin: 16px 0 14px; }

        .btn { border-radius: 2px; text-transform: uppercase; letter-spacing: .14em; font-size: 12px; font-weight: 700; height: 50px; }
        .btn-sm { height: 40px; font-size: 11px; padding: 0 16px; }
        .btn-blue { background: #fafafa; color: #0b0b0b; box-shadow: none; }
        .btn-blue:hover { background: #fff; transform: translateY(-1px); box-shadow: 0 10px 30px -12px rgba(255,255,255,.35); }
        .btn-ghost { background: transparent; border-color: rgba(255,255,255,.28); }
        .btn-ghost:hover { border-color: #fff; background: rgba(255,255,255,.04); }

        /* Header con la franja del poste de barbero, que avanza despacio */
        .header { border-bottom-color: var(--line); }
        .header::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 3px; background: var(--pole); background-size: 68px 3px; animation: pole 6s linear infinite; }
        @keyframes pole { to { background-position: 68px 0; } }
        .brand img { border-radius: 50%; box-shadow: 0 0 0 1px rgba(255,255,255,.18); }
        .brand b { font-family: var(--f-display); font-size: 22px; letter-spacing: 0; font-style: normal; line-height: 1.1; }
        .brand small { font-family: var(--f-alt); font-size: 10px; letter-spacing: .32em; font-weight: 600; }
        .nav { gap: 30px; font-size: 12px; font-weight: 600; letter-spacing: .16em; text-transform: uppercase; }

        /* Portada */
        .hero { padding: 96px 0 140px; }
        .hero::before { background: radial-gradient(800px 520px at 82% 20%, rgba(255,255,255,.07), transparent 62%), radial-gradient(600px 400px at 0% 100%, rgba(var(--accent-rgb),.10), transparent 60%), #0b0b0b; }
        .hero::after { opacity: .035; }
        .hero.has-cover::before { background: linear-gradient(90deg, rgba(11,11,11,.97) 0%, rgba(11,11,11,.82) 48%, rgba(11,11,11,.5) 100%), var(--cover) center/cover no-repeat; filter: grayscale(1) contrast(1.05); }
        .hero.has-slides::before { background:
            linear-gradient(90deg, rgba(11,11,11,.95) 0%, rgba(11,11,11,.74) 44%, rgba(11,11,11,.2) 100%),
            linear-gradient(180deg, rgba(11,11,11,.5) 0%, transparent 22%, transparent 70%, #0b0b0b 100%); }
        .hero-slide img { filter: grayscale(1) contrast(1.08); }
        @media (max-width: 900px) { .hero.has-slides::before { background: linear-gradient(180deg, rgba(11,11,11,.3) 0%, rgba(11,11,11,.45) 40%, rgba(11,11,11,.9) 78%, #0b0b0b 100%); } }
        .hero h1 { font-size: clamp(64px, 8.6vw, 124px); font-weight: 400; }
        .hero h1 .metal { font-style: normal; }
        .hero h1 .slab { display: flex; align-items: center; gap: 16px; font-family: var(--f-alt); font-size: max(13px, .15em); font-weight: 600; letter-spacing: .5em; text-transform: uppercase; margin-top: 18px; color: var(--silver); }
        .hero h1 .slab::before { content: ""; width: 48px; height: 1px; background: var(--blue); flex: none; }
        .hero .tagline { font-family: var(--f-display); font-style: italic; font-weight: 400; font-size: clamp(22px, 2.4vw, 30px); color: var(--text); margin: 30px 0 12px; }
        .hero .intro { font-size: 16px; }
        .chip { border-radius: 2px; background: transparent; border-color: rgba(255,255,255,.14); font-size: 12px; letter-spacing: .04em; }
        .hero-art { width: min(400px, 100%); }
        .hero-art .emblem { position: absolute; inset: 0; width: 100%; height: 100%; animation: spin 50s linear infinite; overflow: visible; }
        .hero-art .emblem text { fill: var(--muted); font: 500 8.5px var(--f-alt); letter-spacing: .3em; }
        .hero-art img { width: 70%; height: 70%; margin: 15%; border-radius: 50%; padding: 18px; background: #0b0b0b; box-shadow: 0 0 0 1px rgba(255,255,255,.16), 0 0 0 10px #0b0b0b, 0 0 0 11px rgba(255,255,255,.08), 0 50px 90px -40px rgba(0,0,0,.95); }
        @media (max-width: 900px) {
            .hero { padding: 48px 0 100px; }
            .hero h1 .slab { justify-content: center; }
            .hero h1 .slab::after { content: ""; width: 48px; height: 1px; background: var(--blue); flex: none; }
            .hero-art { width: min(220px, 60%); margin-bottom: 12px; }
        }
        @media (max-width: 640px) {
            .hero { padding: 34px 0 84px; }
            .hero h1 { font-size: clamp(46px, 13vw, 62px); }
            .hero h1 .slab { font-size: 11px; letter-spacing: .4em; gap: 12px; margin-top: 12px; }
            .hero h1 .slab::before, .hero h1 .slab::after { width: 28px; }
            .hero .tagline { font-size: 19px; margin: 14px 0 0; }
        }

        /* Promoción: tarjeta blanca, la única pieza clara de la página */
        .promo { --p-fg: #0b0b0b; --p-muted: #525252; border-radius: 4px; background: #f5f5f4; color: var(--p-fg); box-shadow: 0 40px 80px -40px rgba(0,0,0,.95); padding: 34px 40px 34px 52px; }
        .promo::before { left: 0; right: auto; top: 0; width: 10px; height: 100%; transform: none; opacity: 1; background: var(--pole); background-size: 10px 68px; animation: poleY 6s linear infinite; }
        @keyframes poleY { to { background-position: 0 68px; } }
        .promo::after { display: none; }
        .promo .kicker, .promo p, .countdown span { color: var(--p-muted); }
        .promo .prices s { color: var(--p-muted); }
        .promo-badge { background: #0b0b0b; color: #fff; box-shadow: none; transform: rotate(-6deg); }
        .promo-badge b { font-size: 34px; }
        .promo h3 { font-size: clamp(32px, 4vw, 48px); }
        .promo .prices strong { font-family: var(--f-display); font-size: 38px; }
        .countdown div { background: transparent; border: 1px solid rgba(0,0,0,.16); border-radius: 2px; }
        .countdown b { font-size: 26px; }
        .promo .btn-white { background: #0b0b0b; color: #fff; box-shadow: none; }
        .promo.has-img { --p-fg: #fff; --p-muted: #d4d4d4; background: linear-gradient(100deg, rgba(11,11,11,.96) 0%, rgba(11,11,11,.85) 55%, rgba(11,11,11,.55) 100%), var(--promo-img) center/cover; }
        .promo.has-img .promo-badge, .promo.has-img .btn-white { background: #fff; color: #0b0b0b; }
        .promo.has-img .countdown div { border-color: rgba(255,255,255,.2); }
        .members-tag { background: rgba(0,0,0,.06); color: #8a6a1c; }
        .promo.has-img .members-tag { background: rgba(231,196,106,.16); color: #f1d58a; }
        @media (max-width: 900px) { .promo { padding: 34px 22px 28px; } .promo::before { width: 100%; height: 6px; background-size: 68px 6px; animation-name: pole; } }

        /* Servicios: carta de precios, numerada y separada por líneas finas */
        .services { grid-template-columns: repeat(2, 1fr); gap: 0 64px; counter-reset: svc; }
        .svc { display: grid; grid-template-columns: auto 1fr auto; grid-template-areas: "num name price" "num desc desc" "num sub btn"; column-gap: 20px; align-items: baseline;
            padding: 28px 0 26px; background: none; border: 0; border-bottom: 1px solid var(--line); border-radius: 0; transition: border-color .2s ease; }
        .svc:nth-child(-n+2) { border-top: 1px solid var(--line); }
        .svc::before { counter-increment: svc; content: counter(svc, decimal-leading-zero); grid-area: num; font: italic 400 16px var(--f-display); color: var(--muted); }
        .svc:hover { transform: none; border-bottom-color: rgba(255,255,255,.55); }
        .svc.popular { border-color: var(--line); box-shadow: none; border-bottom-color: rgba(255,255,255,.55); }
        .svc .tag { top: 0; right: 0; transform: translateY(-50%); border-radius: 2px; font-size: 10px; letter-spacing: .18em; padding: 4px 9px; }
        .svc .ico { display: none; }
        .svc h3 { grid-area: name; font-family: var(--f-display); font-size: 25px; font-weight: 400; line-height: 1.15; }
        .svc p { grid-area: desc; margin: 6px 0 16px; font-size: 14px; }
        .svc .meta, .svc .meta > div { display: contents; }
        .svc .price { grid-area: price; font-size: 26px; text-align: right; white-space: nowrap; }
        .svc .sub { grid-area: sub; align-self: center; margin: 0; font-size: 11px; letter-spacing: .14em; text-transform: uppercase; }
        .svc .meta .btn { grid-area: btn; justify-self: end; }
        @media (max-width: 1000px) { .services { grid-template-columns: repeat(2, 1fr); gap: 0 36px; } }
        @media (max-width: 640px) {
            .services { grid-template-columns: 1fr; }
            .svc:nth-child(2) { border-top: 0; }
            .svc { column-gap: 14px; padding: 24px 0 22px; }
            .svc h3 { font-size: 22px; }
            .svc .price { font-size: 22px; }
        }

        /* Equipo */
        .barber, .member, .opt, .day, .slot, .summary, .pay-opt, .proof-pick, .proof-chip, .note-ok, .note-warn, .pass, .who, .review-ask, .card-club, .club, .work-grid, .empty, .pay-body .num, .field input, .countdown div { border-radius: 4px; }
        .phone span { border-radius: 4px 0 0 4px; } .phone input { border-radius: 0 4px 4px 0; }
        .member { background: var(--card); }
        .member img.av { filter: grayscale(1); transition: filter .3s ease; }
        .member:hover img.av { filter: none; }
        .member .av, .barber .av { background: rgba(255,255,255,.06); color: var(--text); font-family: var(--f-display); font-style: italic; }
        .member h3 { font-family: var(--f-display); font-weight: 400; font-size: 22px; }
        .barber.sel { background: rgba(255,255,255,.06); }

        /* Club */
        .club { background: radial-gradient(520px 260px at 100% 0%, rgba(255,255,255,.05), transparent 60%), var(--bg-2); }
        .club h2 { font-size: clamp(36px, 4.6vw, 54px); }
        .club li svg { color: var(--blue); }
        .card-club { background: linear-gradient(135deg, #1a1a1a 0%, #0d0d0d 60%), #0d0d0d; border-color: rgba(255,255,255,.1); }
        .card-club .top b { font-size: 24px !important; font-style: normal; }
        .card-club .top img { border-radius: 50%; }
        .stamp { border-color: rgba(255,255,255,.22); color: rgba(255,255,255,.2); }
        .stamp.on { background: #fafafa; color: #0b0b0b; box-shadow: none; }

        /* Reseñas, productos, pasos, horario */
        .stars svg { color: #333; }
        .stars svg.on, .stars-input button.on, .rating-big { color: #fafafa; }
        .rating-big { font-size: 28px; }
        .review p { font-family: var(--f-display); font-style: italic; font-size: 17px; line-height: 1.5; }
        .review .reply { border-left-color: var(--line); }
        .prod .img { background: #f5f5f4; }
        .prod .p { color: var(--text); }
        .step { background: transparent; }
        .step::before { font-style: italic; font-size: 52px; color: rgba(255,255,255,.12); }
        .step h4 { font-family: var(--f-display); font-weight: 400; font-size: 22px; }
        .hours-row { font-size: 14px; }
        .hours-row.today { color: var(--text); }
        .hours-row.today span:first-child::before { content: ""; display: inline-block; width: 6px; height: 6px; border-radius: 50%; background: var(--blue); margin-right: 10px; vertical-align: 2px; }
        footer { position: relative; }
        footer::before { content: ""; position: absolute; left: 0; right: 0; top: -1px; height: 3px; background: var(--pole); background-size: 68px 3px; opacity: .9; }

        /* Reserva */
        .sheet { border-radius: 8px; }
        @media (max-width: 640px) { .sheet { border-radius: 14px 14px 0 0; } }
        .sheet-head h3 { font-size: 26px; font-weight: 400; }
        .opt.sel, .day.sel { background: rgba(255,255,255,.06); }
        .opt .pr { font-size: 22px; }
        .day b { font-size: 24px; }
        .slot.sel { background: #fafafa; border-color: #fafafa; color: #0b0b0b; }
        .summary .total { color: var(--text); }
        .pay-body .num button { background: rgba(255,255,255,.1); color: var(--text); }
        .check input { accent-color: #fafafa; }
        @media (prefers-reduced-motion: reduce) { .header::before, .promo::before, .hero-art .emblem { animation: none; } }
        @endif
    </style>
</head>
<body data-theme="{{ $theme }}" x-data="barberPage()" x-init="init()" @keydown.escape.window="open = false">
@if($ownerPreview)
<div role="status" style="position:sticky;top:0;z-index:60;padding:10px 16px;background:#c9a35b;color:#16120e;font:600 13px/1.4 system-ui,sans-serif;text-align:center">
    Tu página está en modo de ejemplo: los servicios y precios que ves no son los tuyos y aún no se puede reservar.
    <a href="{{ route('dashboard.barberia.servicios.index') }}" style="text-decoration:underline;color:inherit">Agrega tus servicios en el panel</a> y la reserva en línea se activa sola.
</div>
@endif

{{-- Íconos reutilizables --}}
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
    <symbol id="i-crown" viewBox="0 0 24 24" fill="currentColor"><path d="M3 7.5l4.5 4 4.5-7 4.5 7 4.5-4-2 11H5l-2-11zM5 20h14v1.5H5z"/></symbol>
    <symbol id="i-scissors" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4L8.1 15.9M14.5 14.5L20 20M8.1 8.1L12 12"/></symbol>
    <symbol id="i-clipper" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><rect x="7" y="7" width="10" height="15" rx="3"/><path d="M6 3h12v4H6zM9 3V1.5M12 3V1.5M15 3V1.5M10 12h4"/></symbol>
    <symbol id="i-beard" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6c0 9 3.5 15 8 15s8-6 8-15"/><path d="M8 11c1.2-1 2.6-1.5 4-1.5s2.8.5 4 1.5M10 15h4"/></symbol>
    <symbol id="i-razor" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 14l9-9 4 4-9 9H3z"/><path d="M14 11l6 6a2 2 0 01-3 3l-6-6"/></symbol>
    <symbol id="i-clock" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
    <symbol id="i-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></symbol>
    <symbol id="i-cal" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/></symbol>
    <symbol id="i-pin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M12 21s-7-6.2-7-12a7 7 0 0114 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/></symbol>
    <symbol id="i-gift" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><rect x="3" y="9" width="18" height="12" rx="2"/><path d="M3 13h18M12 9v12M12 9S10.5 4 8 4.5 7 9 12 9zm0 0s1.5-5 4-4.5S17 9 12 9z"/></symbol>
    <symbol id="i-star" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.8l2.8 5.8 6.3.9-4.6 4.4 1.1 6.3L12 17.2l-5.6 3 1.1-6.3L2.9 9.5l6.3-.9z"/></symbol>
    <symbol id="i-play" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5z"/></symbol>
    <symbol id="i-heart" viewBox="0 0 24 24" fill="currentColor"><path d="M12 21.2l-1.4-1.3C5.4 15.3 2 12.2 2 8.4 2 5.3 4.4 3 7.5 3c1.7 0 3.4.8 4.5 2.1C13.1 3.8 14.8 3 16.5 3 19.6 3 22 5.3 22 8.4c0 3.8-3.4 6.9-8.6 11.5z"/></symbol>
    <symbol id="i-comment" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.5c5.8 0 10.3 3.9 10.3 8.9 0 5-4.5 8.9-10.3 8.9-1.1 0-2.2-.1-3.2-.4L4 22l1.2-4.2C3 16.2 1.7 14 1.7 11.4c0-5 4.5-8.9 10.3-8.9zM7.5 10.2a1.3 1.3 0 100 2.6 1.3 1.3 0 000-2.6zm4.5 0a1.3 1.3 0 100 2.6 1.3 1.3 0 000-2.6zm4.5 0a1.3 1.3 0 100 2.6 1.3 1.3 0 000-2.6z"/></symbol>
    <symbol id="i-share" viewBox="0 0 24 24" fill="currentColor"><path d="M13.5 3.5l9 8.2-9 8.3v-4.8c-5.6-.2-9.3 1.6-11.5 5.6.6-6.4 4.1-11 11.5-11.8z"/></symbol>
    <symbol id="i-shield" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"/><path d="M8.5 12l2.5 2.5 4.5-5"/></symbol>
    <symbol id="i-wa" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 00-8.6 15.1L2 22l5-1.3A10 10 0 1012 2zm0 18.2c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1112 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 01-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 00-.7.3 3 3 0 00-.9 2.2 5.2 5.2 0 001.1 2.7 11.8 11.8 0 004.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.3-.2-.5-.3z"/></symbol>
</svg>

{{-- ═══ Header ═══ --}}
<header class="header">
    <div class="wrap">
        <a href="#inicio" class="brand" aria-label="{{ $store->name }}">
            <img src="{{ $logo }}" alt="Logo {{ $store->name }}">
            <span><b class="metal">{{ $nameA }}</b><small>{{ mb_strtoupper($brand['name'][1]) }}</small></span>
        </a>
        <nav class="nav" aria-label="Secciones">
            <a href="#servicios">Servicios</a>
            @if($club['enabled'])<a href="#club">{{ $brand['club'] }}</a>@endif
            @if($reviews['count'] > 0)<a href="#resenas">Reseñas</a>@endif
            @if($products->isNotEmpty())<a href="#productos">Productos</a>@endif
            @if($work->isNotEmpty())<a href="#trabajo">Trabajos</a>@endif
            <a href="#visitanos">Visítanos</a>
        </nav>
        <button class="btn btn-blue btn-sm" @click="book()">
            <svg><use href="#i-cal"/></svg> Reservar
        </button>
    </div>
</header>

{{-- ═══ Portada ═══ --}}
<section id="inicio" class="hero {{ $slides->isNotEmpty() ? 'has-slides' : ($cover ? 'has-cover' : '') }} {{ $promoActive ? 'has-promo' : '' }}" @if($cover && $slides->isEmpty()) style="--cover:url('{{ $cover }}')" @endif>
    @if($slides->isNotEmpty())
        <div class="hero-slides" aria-hidden="true">
            @foreach($slides as $i => $slide)
                <div class="hero-slide {{ $i === 0 ? 'on' : '' }}"><img src="{{ $slide->image_url }}" alt="" decoding="async" @if($i === 0) fetchpriority="high" @else loading="lazy" @endif></div>
            @endforeach
        </div>
        @if($slides->count() > 1)
            <div class="hero-nav wrap">
                <span class="hero-count" aria-hidden="true"><b data-current>01</b><i></i>{{ str_pad($slides->count(), 2, '0', STR_PAD_LEFT) }}</span>
                <div class="hero-bars" role="group" aria-label="Fotos de la portada">
                    @foreach($slides as $i => $slide)
                        <button type="button" class="{{ $i === 0 ? 'on' : '' }}" data-slide="{{ $i }}" aria-label="Ver foto {{ $i + 1 }} de {{ $slides->count() }}" @if($i === 0) aria-current="true" @endif><i></i></button>
                    @endforeach
                </div>
                <div class="hero-arrows">
                    <button type="button" data-step="-1" aria-label="Foto anterior"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M15 5l-7 7 7 7"/></svg></button>
                    <button type="button" data-step="1" aria-label="Foto siguiente"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M9 5l7 7-7 7"/></svg></button>
                </div>
            </div>
        @endif
    @endif
    <div class="wrap hero-grid">
        <div>
            <span class="kicker"><svg><use href="#i-crown"/></svg> Barbería{{ $store->city ? ' · ' . $store->city : '' }}</span>
            <h1 class="display">
                <span class="metal">{{ $nameA }}</span>
                <span class="slab silver">{{ $brand['name'][1] }}</span>
            </h1>
            <p class="tagline">{{ $mb['tagline'] }}</p>
            <p class="intro">{{ $store->description ?: $mb['intro'] }}</p>
            <div class="hero-ctas">
                <button class="btn btn-blue" @click="book()"><svg><use href="#i-cal"/></svg> Reservar mi cita</button>
                <a href="#servicios" class="btn btn-ghost">Ver servicios y precios</a>
            </div>
            <div class="chips">
                @if($todayHours)
                    <span class="chip"><i class="dot"></i> Hoy abierto · {{ $fmtHour($todayHours[0][0]) }} – {{ $fmtHour(end($todayHours)[1]) }}</span>
                @else
                    <span class="chip"><i class="dot off"></i> Hoy cerrado</span>
                @endif
                <span class="chip"><svg width="16" height="16"><use href="#i-clock"/></svg> Reserva en 1 minuto</span>
                <span class="chip"><svg width="16" height="16"><use href="#i-shield"/></svg> Asegura tu turno con un pequeño anticipo</span>
            </div>
        </div>
        <div class="hero-art" aria-hidden="true">
            @if($theme === 'noir')
                {{-- Emblema: el logo dentro de un sello con el nombre girando lentamente alrededor. --}}
                <svg class="emblem" viewBox="0 0 200 200">
                    <defs><path id="emblem-ring" d="M100,100 m-86,0 a86,86 0 1,1 172,0 a86,86 0 1,1 -172,0"/></defs>
                    <text><textPath href="#emblem-ring" textLength="536" lengthAdjust="spacing">{{ mb_strtoupper($store->name) }}{{ preg_match('/barber/i', $store->name) ? '' : ' ✦ BARBERÍA' }}{{ $store->city ? ' ✦ ' . mb_strtoupper($store->city) : '' }} ✦ </textPath></text>
                </svg>
            @else
                <span class="ring r2"></span><span class="ring"></span><span class="glow"></span>
            @endif
            <img src="{{ $logo }}" alt="">
        </div>
    </div>
</section>

@if($slides->count() > 1)
<script>
// Portada: las fotos se funden cada 6 s (la barra de la foto actual se va llenando); barras, flechas y
// deslizar el dedo eligen otra. Quieta si la persona pidió menos movimiento o la pestaña no se ve.
(() => {
    const hero = document.getElementById('inicio');
    const slides = hero.querySelectorAll('.hero-slide');
    const bars = hero.querySelectorAll('.hero-bars button');
    const count = hero.querySelector('[data-current]');
    const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const DELAY = 6000;
    let current = 0, timer = null;
    hero.style.setProperty('--slide-ms', DELAY + 'ms');
    const show = (n) => {
        current = (n + slides.length) % slides.length;
        slides.forEach((el, i) => el.classList.toggle('on', i === current));
        bars.forEach((el, i) => {
            el.classList.remove('on'); void el.offsetWidth;   // restarts the fill
            el.classList.toggle('on', i === current);
            el.classList.toggle('done', i < current);
            i === current ? el.setAttribute('aria-current', 'true') : el.removeAttribute('aria-current');
        });
        count.textContent = String(current + 1).padStart(2, '0');
    };
    const play = () => {
        clearInterval(timer);
        hero.classList.toggle('is-paused', still || document.hidden);
        if (!still && !document.hidden) timer = setInterval(() => show(current + 1), DELAY);
    };
    bars.forEach((el, i) => el.addEventListener('click', () => { show(i); play(); }));
    hero.querySelectorAll('[data-step]').forEach((el) => el.addEventListener('click', () => { show(current + Number(el.dataset.step)); play(); }));
    let x0 = null;
    hero.addEventListener('touchstart', (e) => { x0 = e.touches[0].clientX; }, { passive: true });
    hero.addEventListener('touchend', (e) => {
        if (x0 === null) return;
        const dx = e.changedTouches[0].clientX - x0; x0 = null;
        if (Math.abs(dx) > 50) { show(current + (dx < 0 ? 1 : -1)); play(); }
    }, { passive: true });
    document.addEventListener('visibilitychange', play);
    show(0); play();
})();
</script>
@endif

{{-- ═══ Banner de promoción (justo debajo de la portada) ═══ --}}
@if($promoActive)
<div class="wrap promo-wrap reveal">
    <div class="promo {{ $promo['image'] ? 'has-img' : '' }}" @if($promo['image']) style="--promo-img:url('{{ $promo['image'] }}')" @endif>
        <div class="promo-badge">
            <div><b>-{{ $promo['old'] > 0 ? round((1 - $promo['price'] / $promo['old']) * 100) : 0 }}%</b><span>Promo</span></div>
        </div>
        <div>
            <span class="kicker"><svg><use href="#i-crown"/></svg> {{ $promo['kicker'] }}</span>
            <h3 class="display">{{ $promo['title'] }}</h3>
            @if($promo['text'])<p>{{ $promo['text'] }}</p>@endif
            <div class="prices"><s>S/ {{ $fmtMoney($promo['old']) }}</s><strong>S/ {{ $fmtMoney($promo['price']) }}</strong></div>
            @if($promo['members_only'])<span class="members-tag"><svg><use href="#i-crown"/></svg> Solo miembros del Club</span>@endif
        </div>
        <div>
            <div class="countdown" x-show="left.d !== null" x-cloak>
                <div><b x-text="left.d"></b><span>Días</span></div>
                <div><b x-text="left.h"></b><span>Horas</span></div>
                <div><b x-text="left.m"></b><span>Min</span></div>
            </div>
            <button class="btn btn-white" @click="book(@js($promo['service']), true)">Reservar con esta promo</button>
        </div>
    </div>
</div>
@endif

{{-- ═══ Reseña pendiente del cliente (solo él la ve, tras una cita atendida) ═══ --}}
@if($pendingReview)
<div class="wrap" style="margin-top:28px" x-show="!reviewDone" x-cloak x-transition>
    <div class="review-ask">
        <div>
            <b>¿Qué tal tu {{ $pendingReview['service'] }} del {{ $pendingReview['date'] }}?</b>
            <p>Tu opinión ayuda a otros clientes y a tu barbero. Se publica con tu nombre y la inicial de tu apellido.</p>
        </div>
        <div class="stars-input" role="radiogroup" aria-label="Calificación">
            <template x-for="n in 5" :key="n">
                <button type="button" :class="n <= stars && 'on'" @click="stars = n" :aria-label="n + ' estrellas'" :aria-checked="n === stars" role="radio"><svg><use href="#i-star"/></svg></button>
            </template>
        </div>
        <div class="review-form" x-show="stars" x-cloak>
            <textarea x-model="comment" maxlength="1000" rows="2" placeholder="Cuéntanos cómo te fue (opcional)"></textarea>
            <button class="btn btn-blue btn-sm" @click="sendReview(@js($pendingReview['id']))" :disabled="saving" x-text="saving ? 'Enviando…' : 'Publicar reseña'"></button>
        </div>
        <p class="err" x-show="reviewError" x-text="reviewError"></p>
    </div>
</div>
<div class="wrap" style="margin-top:28px" x-show="reviewDone" x-cloak><div class="review-ask"><b>¡Gracias por tu reseña! 👑</b></div></div>
@endif

{{-- ═══ Servicios ═══ --}}
<section id="servicios" class="section">
    <div class="wrap">
        <div class="section-head reveal">
            <span class="kicker"><svg><use href="#i-scissors"/></svg> Servicios</span>
            <h2 class="display">Elige tu <span class="metal">servicio</span></h2>
            <p>Precios claros, sin sorpresas. Reservas con un anticipo y el resto lo pagas en la barbería.</p>
        </div>
        <div class="services">
            @foreach($bookServices as $svc)
                <article class="svc reveal {{ !empty($svc['popular']) ? 'popular' : '' }}">
                    @if(!empty($svc['popular']))<span class="tag">Más pedido</span>@endif
                    <div class="ico"><svg><use href="#i-{{ $svc['icon'] }}"/></svg></div>
                    <h3>{{ $svc['name'] }}</h3>
                    <p>{{ $svc['desc'] }}</p>
                    <div class="meta">
                        <div>
                            <div class="price">S/ {{ $svc['price'] }}</div>
                            <div class="sub"><span>{{ $svc['min'] }} min</span>@if($svc['deposit'] > 0)<span>Anticipo S/ {{ $svc['deposit'] }}</span>@endif</div>
                        </div>
                        <button class="btn btn-blue btn-sm" @click="book(@js($svc['id']))">Reservar</button>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>

{{-- ═══ Nuestro equipo (solo con dos o más barberos) ═══ --}}
@if(count($bookTeam) > 1)
<section id="equipo" class="section" style="padding-top:0">
    <div class="wrap">
        <div class="section-head reveal">
            <span class="kicker"><svg><use href="#i-scissors"/></svg> Equipo</span>
            <h2 class="display">Elige a tu <span class="metal">barbero</span></h2>
            <p>Reserva con quien ya conoces o deja que te atienda el primero libre.</p>
        </div>
        <div class="team">
            @foreach($bookTeam as $member)
                <article class="member reveal">
                    @if($member['photo'])<img class="av" src="{{ $member['photo'] }}" alt="{{ $member['name'] }}" loading="lazy">@else<span class="av" aria-hidden="true">{{ $member['initials'] }}</span>@endif
                    <h3>{{ $member['name'] }}</h3>
                    <p>{{ $member['specialty'] }}</p>
                    <button class="btn btn-ghost btn-sm" @click="bookWith(@js($member['id']))">Reservar con {{ $member['name'] }}</button>
                </article>
            @endforeach
        </div>
    </div>
</section>
@endif

{{-- ═══ Club de fidelidad (exclusivo) ═══ --}}
@if($club['enabled'])
<section id="club" class="section" style="padding-top:0">
    <div class="wrap">
        <div class="club reveal">
            <div>
                <span class="kicker"><svg><use href="#i-crown"/></svg> Exclusivo</span>
                @php [$clubA, $clubB] = array_pad(explode(' ', $brand['club'], 2), 2, ''); @endphp
                <h2 class="display">{{ $clubA }} <span class="metal">{{ $clubB }}</span></h2>
                <p>Nuestro club para clientes frecuentes. Entras por invitación de tu barbero o solicitándolo; cada visita suma a tu tarjeta.</p>
                <ul>
                    <li><svg><use href="#i-check"/></svg> Cada corte suma un sello a tu tarjeta digital.</li>
                    <li><svg><use href="#i-check"/></svg> Al completar {{ $club['target'] }} sellos, tu siguiente corte va por la casa.</li>
                    @if($club['auto'] > 0)<li><svg><use href="#i-check"/></svg> Entras solo al cumplir {{ $club['auto'] }} visitas.</li>@endif
                    <li><svg><use href="#i-check"/></svg> Beneficios y promociones solo para miembros.</li>
                </ul>
                @if($live)
                    <div class="club-state">
                        <template x-if="club.status === 'active'">
                            <p><b x-text="club.rewards > 0 ? '🎁 Tienes ' + club.rewards + (club.rewards > 1 ? ' cortes gratis' : ' corte gratis') + '. Avísale a tu barbero al llegar.' : 'Eres miembro 👑 Te faltan ' + (club.target - club.stamps) + ' sellos para tu corte gratis.'"></b></p>
                        </template>
                        <template x-if="club.status === 'requested'">
                            <p><b>Solicitud enviada.</b> Tu barbero la revisará y te avisaremos.</p>
                        </template>
                        <template x-if="club.status === 'declined'">
                            <p>Por ahora tu ingreso no fue aprobado. Pregúntale a tu barbero en tu próxima visita.</p>
                        </template>
                        <template x-if="!club.status || club.status === 'cancelled'">
                            <button class="btn btn-ghost" @click="joinClub()" :disabled="saving"><svg><use href="#i-gift"/></svg> <span x-text="customer ? 'Solicitar unirme' : 'Quiero ser parte del club'"></span></button>
                        </template>
                        <p class="err" x-show="clubError" x-text="clubError"></p>
                    </div>
                @elseif($waBase)
                    <a class="btn btn-ghost" target="_blank" rel="noopener" href="{{ $waBase }}?text={{ rawurlencode('Hola ' . $store->name . ' 👑, quiero solicitar mi ingreso al Club.') }}">
                        <svg><use href="#i-gift"/></svg> Quiero ser parte del club
                    </a>
                @endif
            </div>
            <div class="card-club" aria-hidden="true">
                <div class="top">
                    <div><b class="display metal" style="font-size:30px">{{ mb_strtoupper($brand['club']) }}</b><div class="slab" style="font-size:12px;color:var(--muted);letter-spacing:.14em">TARJETA DE MIEMBRO</div></div>
                    <img src="{{ $logo }}" alt="">
                </div>
                <div class="stamps" :style="`grid-template-columns:repeat(${Math.min(5, club.target)},1fr)`">
                    <template x-for="i in club.target" :key="i">
                        <span class="stamp" :class="{ on: i <= shownStamps(), gift: i === club.target }">
                            <svg x-show="i !== club.target"><use href="#i-crown"/></svg><svg x-show="i === club.target"><use href="#i-gift"/></svg>
                        </span>
                    </template>
                </div>
            </div>
        </div>
    </div>
</section>
@endif

{{-- ═══ Reseñas (solo de clientes con cita atendida) ═══ --}}
@if($reviews['count'] > 0)
<section id="resenas" class="section" style="padding-top:0">
    <div class="wrap">
        <div class="section-head reveal">
            <span class="kicker"><svg><use href="#i-star"/></svg> Reseñas</span>
            <h2 class="display">Lo que dicen <span class="metal">nuestros clientes</span></h2>
            <p><b class="rating-big">{{ number_format($reviews['average'], 1) }}</b> de 5 · {{ $reviews['count'] }} {{ $reviews['count'] === 1 ? 'reseña' : 'reseñas' }} de clientes que vinieron a su cita.</p>
        </div>
        <div class="reviews">
            @foreach($reviews['latest'] as $r)
                <article class="review reveal">
                    <div class="stars" aria-label="{{ $r['rating'] }} de 5">@for($i = 1; $i <= 5; $i++)<svg class="{{ $i <= $r['rating'] ? 'on' : '' }}"><use href="#i-star"/></svg>@endfor</div>
                    @if($r['comment'])<p>“{{ $r['comment'] }}”</p>@endif
                    <div class="rv-who"><b>{{ $r['name'] }}</b><span>{{ $r['service'] }} · {{ $r['date'] }}</span></div>
                    @if($r['reply'])<div class="reply"><b>Respuesta de {{ $store->name }}:</b> {{ $r['reply'] }}</div>@endif
                </article>
            @endforeach
        </div>
    </div>
</section>
@endif

{{-- ═══ Productos (ecommerce existente) ═══ --}}
@if($products->isNotEmpty())
<section id="productos" class="section" style="padding-top:0">
    <div class="wrap">
        <div class="section-head reveal">
            <span class="kicker"><svg><use href="#i-crown"/></svg> Tienda</span>
            <h2 class="display">Lleva el estilo <span class="metal">a casa</span></h2>
            <p>Los productos que usamos en la silla, para mantener tu corte impecable.</p>
        </div>
        <div class="products">
            @foreach($products as $product)
                <a class="prod reveal" href="{{ route('store.product', [$store->slug, $product->slug]) }}">
                    <div class="img"><img src="{{ $product->image_url }}" alt="{{ $product->name }}" loading="lazy"></div>
                    <div class="body">
                        <h4>{{ $product->name }}</h4>
                        <div class="p">S/ {{ number_format((float) $product->price, 2) }}
                            @if($product->compare_price && $product->compare_price > $product->price)<s>S/ {{ number_format((float) $product->compare_price, 2) }}</s>@endif
                        </div>
                    </div>
                </a>
            @endforeach
        </div>
    </div>
</section>
@endif

{{-- ═══ Nuestro trabajo: cuadrícula pequeña (como un perfil de TikTok) y visor vertical con me gusta y comentarios ═══ --}}
@if($work->isNotEmpty())
<section id="trabajo" class="section" style="padding-top:0">
    <div class="wrap">
        <div class="section-head reveal">
            <span class="kicker"><svg><use href="#i-scissors"/></svg> Nuestro trabajo</span>
            <h2 class="display">Mira cómo <span class="metal">trabajamos</span></h2>
            <p>Toca una foto o un video para verlo en grande. ¿Te gustó un corte? Resérvalo desde ahí.</p>
        </div>
        <div class="work-grid reveal" role="list">
            @foreach($work as $i => $item)
                @php $w = $workFeed[$i] ?? null; @endphp
                @continue(!$w)
                <button type="button" class="work-tile" role="listitem" @if($i >= 15) x-show="workAll" x-cloak @endif
                        @click="openWork({{ $i }})" @pointerdown="warmWork({{ $i }})"
                        aria-label="Ver {{ $w['video'] ? 'video' : 'foto' }}{{ $w['title'] ? ': ' . $w['title'] : '' }}{{ $w['service'] ? ' · ' . $w['service']['name'] : '' }}">
                    @if($w['poster'])
                        <img src="{{ $w['poster'] }}" alt="{{ $w['alt'] }}" loading="lazy" decoding="async">
                    @else
                        <video src="{{ $w['src'] }}#t=0.5" muted playsinline preload="metadata" aria-hidden="true"></video>
                    @endif
                    @if($w['service'])<span class="work-svc" aria-hidden="true"><svg><use href="#i-scissors"/></svg></span>@endif
                    @if($w['video'])<span class="work-kind" aria-hidden="true"><svg><use href="#i-play"/></svg></span>@endif
                    <span class="work-stat" aria-hidden="true"><svg><use href="#i-heart"/></svg> <b x-text="fmtCount(work[{{ $i }}].likes)">{{ $w['likes'] }}</b></span>
                </button>
            @endforeach
        </div>
        @if(count($workFeed) > 15)
            <button type="button" class="btn btn-ghost btn-sm work-more" x-show="!workAll" @click="workAll = true">Ver más trabajos ({{ count($workFeed) - 15 }})</button>
        @endif
    </div>
</section>

<div class="reel-viewer" x-show="reel !== null" x-cloak role="dialog" aria-modal="true" aria-label="Trabajos de {{ $store->name }}"
     @keydown.escape.window="if (reel === null) return; if (commentsOpen) commentsOpen = false; else if (workLogin) workLogin = null; else closeWork()"
     @keydown.arrow-down.window="if (reel !== null && !commentsOpen) { $event.preventDefault(); stepReel(1) }"
     @keydown.arrow-up.window="if (reel !== null && !commentsOpen) { $event.preventDefault(); stepReel(-1) }">
    <div class="reel-track" x-ref="reelTrack" @scroll.debounce.100ms="reelScrolled()">
        @foreach($work as $i => $item)
            @php $w = $workFeed[$i] ?? null; @endphp
            @continue(!$w)
            <div class="reel-slide">
                <div class="reel-frame{{ $w['video'] ? '' : ' is-photo' }}">
                    @if($w['video'])
                        <video data-src="{{ $w['src'] }}" @if($w['poster']) poster="{{ $w['poster'] }}" @endif loop playsinline preload="none"
                               @timeupdate="reelTime($event)" @loadedmetadata="$event.target.parentElement.classList.toggle('is-wide', $event.target.videoWidth > $event.target.videoHeight)"></video>
                        <span class="reel-bar" aria-hidden="true"><i></i></span>
                    @else
                        <span class="work-blur" aria-hidden="true"></span>
                        <img data-src="{{ $w['src'] }}" alt="{{ $w['alt'] }}">
                    @endif
                    <button type="button" class="reel-tap" @click="tapWork({{ $i }})" aria-label="{{ $w['video'] ? 'Pausar o reproducir (doble toque: me gusta)' : 'Doble toque: me gusta' }}">
                        @if($w['video'])<span x-show="reelPaused && reel === {{ $i }}"><svg><use href="#i-play"/></svg></span>@endif
                    </button>
                    <span class="work-burst" x-show="burst === {{ $i }}" x-cloak aria-hidden="true"><svg><use href="#i-heart"/></svg></span>
                    <div class="work-rail">
                        <img class="work-avatar" src="{{ $logo }}" alt="">
                        <button type="button" class="work-act" :class="work[{{ $i }}].liked && 'is-on'" @click="likeWork({{ $i }})" :aria-pressed="work[{{ $i }}].liked ? 'true' : 'false'" aria-label="Me gusta">
                            <svg><use href="#i-heart"/></svg><b x-text="fmtCount(work[{{ $i }}].likes)"></b>
                        </button>
                        <button type="button" class="work-act" @click="openComments()" aria-label="Comentarios">
                            <svg><use href="#i-comment"/></svg><b x-text="fmtCount(work[{{ $i }}].comments)"></b>
                        </button>
                        <button type="button" class="work-act" @click="shareWork({{ $i }})" aria-label="Compartir">
                            <svg><use href="#i-share"/></svg><b>Compartir</b>
                        </button>
                    </div>
                    <div class="reel-info">
                        <b>{{ $store->name }}</b>
                        @if($w['title'])<p>{{ $w['title'] }}</p>@endif
                        @if($w['service'])<span class="work-chip"><svg><use href="#i-scissors"/></svg> {{ $w['service']['name'] }} · S/ {{ $fmtMoney($w['service']['price']) }}</span>@endif
                    </div>
                    <button type="button" class="btn btn-blue work-cta" @click="bookWork({{ $i }})"><svg><use href="#i-cal"/></svg> {{ $w['service'] ? 'Reservar este corte' : 'Reservar mi cita' }}</button>
                </div>
            </div>
        @endforeach
    </div>
    <button type="button" class="reel-ctrl close" @click="closeWork()" aria-label="Cerrar">✕</button>
    <button type="button" class="reel-ctrl sound" x-show="work[reel]?.video" @click="reelMuted = !reelMuted; syncReelSound()" :aria-label="reelMuted ? 'Activar sonido' : 'Silenciar'" x-text="reelMuted ? '🔇' : '🔊'"></button>
    @if(count($workFeed) > 1)
    <button type="button" class="reel-ctrl prev" @click="stepReel(-1)" aria-label="Anterior">↑</button>
    <button type="button" class="reel-ctrl next" @click="stepReel(1)" aria-label="Siguiente">↓</button>
    @endif

    {{-- Comentarios: como en TikTok, una hoja que sube sobre el video --}}
    <div class="work-sheet" x-show="commentsOpen" x-cloak @click.self="commentsOpen = false">
        <div class="work-sheet-panel" role="dialog" aria-modal="true" aria-label="Comentarios">
            <header><b x-text="(work[reel]?.comments || 0) === 1 ? '1 comentario' : `${fmtCount(work[reel]?.comments || 0)} comentarios`"></b><button type="button" @click="commentsOpen = false" aria-label="Cerrar comentarios">✕</button></header>
            <div class="work-comments">
                <p class="work-empty" x-show="commentsLoading">Cargando comentarios…</p>
                <p class="work-empty" x-show="!commentsLoading && !commentList.length">Aún no hay comentarios. ¡Sé el primero!</p>
                <template x-for="c in commentList" :key="c.id">
                    <div class="work-c">
                        <span class="work-c-av"><template x-if="c.avatar"><img :src="c.avatar" alt="" referrerpolicy="no-referrer"></template><span x-show="!c.avatar" x-text="c.name.charAt(0)"></span></span>
                        <div>
                            <small><b x-text="c.name"></b> · <span x-text="c.ago"></span></small>
                            <p x-text="c.body"></p>
                            <button type="button" x-show="c.mine" @click="deleteComment(c)">Eliminar</button>
                        </div>
                    </div>
                </template>
            </div>
            <p class="work-c-error" x-show="commentError" x-text="commentError" role="alert"></p>
            <form class="work-c-form" @submit.prevent="sendComment()">
                <div x-show="customer">
                    <input type="text" x-model="commentText" maxlength="300" placeholder="Añade un comentario…" aria-label="Tu comentario" enterkeyhint="send">
                    <button type="submit" class="send" :disabled="!commentText.trim() || saving" x-text="saving ? '…' : 'Enviar'"></button>
                </div>
                <div x-show="!customer">
                    @if($googleReady)
                        <button type="button" class="btn btn-google" @click="loginForWork('comment')"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M23.5 12.3c0-.8-.1-1.6-.2-2.3H12v4.4h6.5a5.6 5.6 0 01-2.4 3.6v3h3.9c2.3-2.1 3.5-5.2 3.5-8.7z"/><path fill="#34A853" d="M12 24c3.2 0 6-1.1 8-2.9l-3.9-3c-1.1.7-2.5 1.2-4.1 1.2-3.1 0-5.8-2.1-6.7-5H1.3v3.1A12 12 0 0012 24z"/><path fill="#FBBC05" d="M5.3 14.3a7.2 7.2 0 010-4.6V6.6h-4a12 12 0 000 10.8l4-3.1z"/><path fill="#EA4335" d="M12 4.8c1.8 0 3.3.6 4.6 1.8l3.4-3.4A12 12 0 001.3 6.6l4 3.1c.9-2.8 3.6-4.9 6.7-4.9z"/></svg> Inicia sesión para comentar</button>
                    @else
                        <p class="work-c-note" style="padding:6px 4px">Pronto podrás comentar con tu Tribio Pass.</p>
                    @endif
                </div>
            </form>
            <small class="work-c-note" x-show="customer">Tu comentario es público y se ve con tu nombre corto (ej. «Juan P.»).</small>
        </div>
    </div>

    {{-- Me gusta sin sesión: se pide entrar con Google y se vuelve al mismo trabajo --}}
    <div class="work-sheet" x-show="workLogin" x-cloak @click.self="workLogin = null">
        <div class="work-sheet-panel is-small" role="dialog" aria-modal="true" aria-label="Inicia sesión">
            <b>Inicia sesión para dar me gusta</b>
            <p>Con tu Tribio Pass también reservas en un toque y sumas sellos del {{ $brand['club'] }}.</p>
            @if($googleReady)
                <button type="button" class="btn btn-google" @click="loginForWork('like')"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M23.5 12.3c0-.8-.1-1.6-.2-2.3H12v4.4h6.5a5.6 5.6 0 01-2.4 3.6v3h3.9c2.3-2.1 3.5-5.2 3.5-8.7z"/><path fill="#34A853" d="M12 24c3.2 0 6-1.1 8-2.9l-3.9-3c-1.1.7-2.5 1.2-4.1 1.2-3.1 0-5.8-2.1-6.7-5H1.3v3.1A12 12 0 0012 24z"/><path fill="#FBBC05" d="M5.3 14.3a7.2 7.2 0 010-4.6V6.6h-4a12 12 0 000 10.8l4-3.1z"/><path fill="#EA4335" d="M12 4.8c1.8 0 3.3.6 4.6 1.8l3.4-3.4A12 12 0 001.3 6.6l4 3.1c.9-2.8 3.6-4.9 6.7-4.9z"/></svg> Continuar con Google</button>
            @else
                <p>El acceso con Google aún no está disponible.</p>
            @endif
            <button type="button" class="btn btn-ghost" style="color:#161823;border-color:#e5e7eb" @click="workLogin = null">Ahora no</button>
        </div>
    </div>
    <div class="work-toast" x-show="workToast" x-cloak x-text="workToast" role="status"></div>
</div>
@endif

{{-- ═══ Horario y ubicación ═══ --}}
<section id="visitanos" class="section" style="padding-top:0">
    <div class="wrap">
        <div class="section-head reveal">
            <span class="kicker"><svg><use href="#i-pin"/></svg> Visítanos</span>
            <h2 class="display">Horario y <span class="metal">ubicación</span></h2>
        </div>
        <div class="visit">
            <div class="panel reveal">
                @foreach($dayNames as $num => $name)
                    @php $h = $displayHours[$num] ?? null; @endphp
                    <div class="hours-row {{ $num === $today ? 'today' : '' }}">
                        <span>{{ $name }}{{ $num === $today ? ' (hoy)' : '' }}</span>
                        <span>{{ $h ? collect($h)->map(fn ($w) => $fmtHour($w[0]) . ' – ' . $fmtHour($w[1]))->implode(' · ') : 'Cerrado' }}</span>
                    </div>
                @endforeach
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:22px">
                    <button class="btn btn-blue btn-sm" @click="book()"><svg><use href="#i-cal"/></svg> Reservar</button>
                    @if($address)
                        <a class="btn btn-ghost btn-sm" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ urlencode($store->name . ' ' . $address) }}"><svg><use href="#i-pin"/></svg> Cómo llegar</a>
                    @endif
                </div>
            </div>
            <div class="map reveal">
                @if($address)
                    <iframe title="Mapa de {{ $store->name }}" loading="lazy" referrerpolicy="no-referrer-when-downgrade"
                            src="https://www.google.com/maps?q={{ urlencode($store->name . ' ' . $address) }}&output=embed"></iframe>
                @else
                    <div class="empty" style="height:100%;display:grid;place-items:center;border:0">La dirección se mostrará aquí en cuanto la registres en tu panel.</div>
                @endif
            </div>
        </div>
    </div>
</section>

{{-- ═══ Cómo funciona (al final: es informativo) ═══ --}}
<section class="section" style="padding-top:0">
    <div class="wrap">
        <div class="steps">
            <div class="step reveal"><h4>Elige servicio y hora</h4><p>Ves en tiempo real los turnos libres y escoges el que te acomoda.</p></div>
            <div class="step reveal"><h4>Asegura tu turno</h4><p>Un pequeño anticipo reserva tu silla. El resto lo pagas al terminar.</p></div>
            <div class="step reveal"><h4>Llega y luce {{ $theme === 'majestic' ? 'majestuoso' : 'impecable' }}</h4><p>Te confirmamos por WhatsApp y te recordamos cuándo te toca volver.</p></div>
        </div>
    </div>
</section>

<footer>
    <div class="wrap">
        <div>© {{ now()->year }} {{ $store->name }}{{ $address ? ' · ' . $address : '' }}</div>
        <nav aria-label="Legal">
            <a href="{{ route('legal.privacy') }}">Política de privacidad</a>
            <a href="{{ route('legal.terms') }}">Términos y condiciones</a>
            <a href="{{ route('legal.refunds') }}">Reembolsos</a>
        </nav>
    </div>
</footer>

@if($waBase)
<a class="wa-float" href="{{ $waBase }}" target="_blank" rel="noopener" aria-label="Escríbenos por WhatsApp"><svg><use href="#i-wa"/></svg></a>
@endif
<div class="mobile-bar">
    <button class="btn btn-blue" @click="book()"><svg><use href="#i-cal"/></svg> Reservar mi cita</button>
    @if($waBase)<a class="btn wa" href="{{ $waBase }}" target="_blank" rel="noopener" aria-label="WhatsApp"><svg><use href="#i-wa"/></svg></a>@endif
</div>

{{-- ═══ Reserva (interfaz final; mientras no exista el módulo de citas se envía por WhatsApp) ═══ --}}
<div class="overlay" x-show="open" x-cloak x-transition.opacity @click.self="open = false" role="dialog" aria-modal="true" aria-labelledby="book-title">
    <div class="sheet" x-show="open" x-transition>
        <div class="sheet-head">
            <div class="row">
                <h3 id="book-title" class="display" x-text="title()"></h3>
                <button class="close" @click="open = false" aria-label="Cerrar">✕</button>
            </div>
            <div class="progress"><i :class="step >= 1 && 'on'"></i><i :class="step >= 2 && 'on'"></i><i :class="step >= 3 && 'on'"></i></div>
        </div>

        <div class="sheet-body">
            {{-- Paso 1: servicio --}}
            <div x-show="step === 1">
                <template x-for="s in services" :key="s.id">
                    <button class="opt" :class="sel === s.id && 'sel'" @click="sel = s.id; usePromo = usePromo && s.id === promo.service">
                        <span><b x-text="s.name"></b><small x-text="s.min + ' min' + (s.deposit > 0 ? ' · Anticipo S/ ' + s.deposit : '')"></small></span>
                        <span class="pr" x-text="'S/ ' + priceOf(s)"></span>
                    </button>
                </template>
            </div>

            {{-- Paso 2: día y hora --}}
            <div x-show="step === 2">
                <template x-if="team.length > 1">
                    <div>
                        <p class="label">¿Con quién?</p>
                        <div class="barbers" role="radiogroup" aria-label="Barbero">
                            <button type="button" class="barber" :class="!barber && 'sel'" role="radio" :aria-checked="!barber" @click="barber = null">
                                <span class="av any" aria-hidden="true">✂</span><b>Cualquiera</b><small>El primero libre</small>
                            </button>
                            <template x-for="b in team" :key="b.id">
                                <button type="button" class="barber" :class="barber === b.id && 'sel'" role="radio" :aria-checked="barber === b.id" @click="barber = b.id">
                                    <template x-if="b.photo"><img class="av" :src="b.photo" alt=""></template>
                                    <template x-if="!b.photo"><span class="av" x-text="b.initials" aria-hidden="true"></span></template>
                                    <b x-text="b.name"></b><small x-text="b.specialty || 'Barbero'"></small>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>
                <p class="label">Día</p>
                <div class="days">
                    <template x-for="d in days" :key="d.key">
                        <button class="day" :class="date === d.key && 'sel'" :disabled="!dayOpen(d)" @click="date = d.key; time = null">
                            <span x-text="d.dow"></span><b x-text="d.num"></b><span x-text="d.mon"></span>
                        </button>
                    </template>
                </div>
                <p class="label">Hora</p>
                <div class="slots" x-show="slots.length">
                    <template x-for="t in slots" :key="t">
                        <button class="slot" :class="time === t && 'sel'" @click="time = t" x-text="fmt(t)"></button>
                    </template>
                </div>
                <div class="empty" x-show="loading">Buscando turnos libres…</div>
                <div class="empty" x-show="!loading && date && !slots.length">No quedan turnos este día. Prueba con otro.</div>
                <div class="empty" x-show="!loading && !date">No hay turnos libres en los próximos días. Escríbenos por WhatsApp.</div>
            </div>

            {{-- Paso 3: resumen + cuenta. Los términos se aceptan UNA vez, al crear/completar el Tribio Pass; nunca por reserva. --}}
            <div x-show="step === 3">
                <div class="summary">
                    <div><span>Servicio</span><span x-text="service()?.name"></span></div>
                    <div x-show="team.length"><span>Te atiende</span><span x-text="barberLabel()"></span></div>
                    <div><span>Fecha</span><span x-text="dateLabel()"></span></div>
                    <div><span>Hora</span><span x-text="time ? fmt(time) : ''"></span></div>
                    <div><span>Precio</span><span x-text="'S/ ' + priceOf(service())"></span></div>
                    <div class="total"><span>Anticipo para reservar</span><span x-text="'S/ ' + depositOf(service())"></span></div>
                    <div><span>Pagas en la barbería</span><span x-text="'S/ ' + (priceOf(service()) - depositOf(service()))"></span></div>
                </div>
                {{-- A) Cliente nuevo (sin sesión): crea su Tribio Pass con Google --}}
                <div x-show="mode() === 'guest'">
                    <div class="pass">
                        <b>Crea tu Tribio Pass para confirmar</b>
                        <p>Entra con tu cuenta de Google. Es una sola vez: tus próximas reservas serán en un toque.</p>
                        @if($googleReady)
                            <button type="button" class="btn btn-google" @click="goGoogle()">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M23.5 12.3c0-.8-.1-1.6-.2-2.3H12v4.4h6.5a5.6 5.6 0 01-2.4 3.6v3h3.9c2.3-2.1 3.5-5.2 3.5-8.7z"/><path fill="#34A853" d="M12 24c3.2 0 6-1.1 8-2.9l-3.9-3c-1.1.7-2.5 1.2-4.1 1.2-3.1 0-5.8-2.1-6.7-5H1.3v3.1A12 12 0 0012 24z"/><path fill="#FBBC05" d="M5.3 14.3a7.2 7.2 0 010-4.6V6.6h-4a12 12 0 000 10.8l4-3.1z"/><path fill="#EA4335" d="M12 4.8c1.8 0 3.3.6 4.6 1.8l3.4-3.4A12 12 0 001.3 6.6l4 3.1c.9-2.8 3.6-4.9 6.7-4.9z"/></svg>
                                Continuar con Google
                            </button>
                        @else
                            <p class="err">El acceso con Google aún no está disponible. Envía tu reserva por WhatsApp.</p>
                        @endif
                    </div>
                </div>

                {{-- B) Primera vez con la cuenta: celular + consentimientos (solo esta vez) --}}
                <div x-show="mode() === 'complete'">
                    <div class="pass">
                        <b>Completa tu Tribio Pass</b>
                        <p>Solo esta vez. Después no volveremos a pedirte estos datos.</p>
                    </div>
                    <div class="field">
                        <label for="bk-name">Nombre y apellido</label>
                        <input id="bk-name" type="text" x-model.trim="name" autocomplete="name" maxlength="80">
                    </div>
                    <div class="field">
                        <label for="bk-phone">Celular (WhatsApp)</label>
                        <div class="phone"><span>+51</span><input id="bk-phone" type="tel" inputmode="numeric" maxlength="9" x-model="phone" @input="phone = phone.replace(/\D/g, '')" autocomplete="tel-national" placeholder="9XX XXX XXX"></div>
                        <p class="err" x-show="phone.length && !phoneOk()">Ingresa un celular válido de 9 dígitos que empiece con 9.</p>
                    </div>
                    <template x-if="!customer?.terms_accepted">
                        <label class="check"><input type="checkbox" x-model="acceptPrivacy">
                            <span>He leído y acepto la <a href="{{ route('legal.privacy') }}" target="_blank">Política de privacidad</a> y los <a href="{{ route('legal.terms') }}" target="_blank">Términos y condiciones</a> de Tribio Pass. <b>(Obligatorio)</b></span>
                        </label>
                    </template>
                    <label class="check"><input type="checkbox" x-model="acceptWa">
                        <span>Quiero recibir por WhatsApp la confirmación de mis citas y recordatorios. Puedo darme de baja cuando quiera.</span>
                    </label>
                    <label class="check"><input type="checkbox" x-model="acceptPromos">
                        <span>Quiero recibir promociones (opcional).</span>
                    </label>
                    <p class="err" x-show="error" x-text="error"></p>
                    <p class="privacy-note"><svg><use href="#i-shield"/></svg> Solo usamos tu nombre y celular para gestionar tus citas. No los compartimos con terceros.</p>
                </div>

                {{-- C) Cliente con su Tribio Pass completo: sin formularios ni casillas --}}
                <div x-show="mode() === 'ready'">
                    <div class="who">
                        <svg><use href="#i-check"/></svg>
                        <span>Reservando como <b x-text="customer?.name"></b> · <span x-text="prettyPhone(customer?.phone)"></span></span>
                        <button type="button" @click="logout()">¿No eres tú?</button>
                    </div>
                    <p class="who-edit">¿Cambiaste de número? <a href="{{ route('tribio-pass.account') }}" target="_blank" rel="noopener">Actualízalo en Mis datos</a></p>
                    {{-- Quien no aceptó avisos al crear su Tribio Pass puede aceptarlos aquí (sin marcar por defecto). --}}
                    <label class="check" x-show="!customer?.whatsapp"><input type="checkbox" x-model="acceptWa">
                        <span>Avísame por WhatsApp: la confirmación de mi cita y un recordatorio. Puedo darme de baja cuando quiera en mi Tribio Pass.</span>
                    </label>
                </div>
            </div>

            {{-- Paso 4: reserva registrada en la agenda de la barbería --}}
            <div x-show="step === 4" x-cloak>
                <div class="done" x-show="phase() !== 'pay' && phase() !== 'expired'">
                    <span class="done-ico"><svg><use href="#i-check"/></svg></span>
                    <p x-show="phase() === 'confirmed'" x-text="booked?.whatsapp ? 'Te esperamos. Te llegará la confirmación por WhatsApp y un recordatorio antes de tu cita.' : 'Te esperamos. Guarda la fecha y la hora de tu cita.'"></p>
                    <p x-show="phase() === 'reported'" x-text="'Recibimos tu aviso de pago y tu turno queda apartado. La barbería lo revisará' + (booked?.whatsapp ? ' y te llegará la confirmación por WhatsApp.' : ' y confirmará tu cita.')"></p>
                    <p x-show="phase() === 'cancelled'">Esta reserva ya no está activa.</p>
                </div>
                <p class="note-warn" x-show="phase() === 'expired'">Se acabó el tiempo para apartar el turno.
                    <span x-show="payment.manual.length">¿Ya hiciste el Yape o Plin? Escribe el número de operación: si el horario sigue libre, lo guardamos para ti.</span>
                    <span x-show="!payment.manual.length">Vuelve a elegir tu horario.</span></p>
                <p class="note-warn" x-show="payState === 'verificando' && phase() === 'pay'">Estamos esperando la confirmación de Mercado Pago. Esto puede tardar unos segundos…</p>
                <p class="note-warn" x-show="payState === 'rechazado' && phase() === 'pay'">El pago no se completó. Puedes intentarlo de nuevo o elegir otro medio.</p>

                {{-- Anticipo: Mercado Pago (tarjeta, Yape dentro de MP) o Yape/Plin/transferencia que revisa la barbería --}}
                <div x-show="phase() === 'pay' || (phase() === 'expired' && payment.manual.length)">
                    <p class="pay-timer" x-show="phase() === 'pay'"><svg width="16" height="16"><use href="#i-clock"/></svg> Tu turno está apartado por <b x-text="holdLeft"></b></p>
                    <div class="pay">
                        <template x-if="payment.mercadopago && phase() === 'pay'">
                            <div class="pay-opt" :class="payWith === 'mp' && 'on'">
                                <button type="button" @click="payWith = 'mp'"><span class="rad"></span><span>Pagar en línea<small>Tarjeta o Yape · con Mercado Pago</small></span></button>
                            </div>
                        </template>
                        <template x-for="m in payment.manual" :key="m.method">
                            <div class="pay-opt" :class="payWith === m.method && 'on'">
                                <button type="button" @click="payWith = m.method"><span class="rad"></span><span x-text="m.label"></span></button>
                                <div class="pay-body" x-show="payWith === m.method">
                                    <img x-show="m.qr_url" :src="m.qr_url" alt="Código QR para pagar">
                                    <template x-if="m.phone || m.account">
                                        <div class="num">
                                            <span><small x-text="m.holder || m.bank || ''" style="display:block;color:var(--muted);font-size:12px"></small><b x-text="m.phone || m.account"></b></span>
                                            <button type="button" @click="copy(m.phone || m.account)" x-text="copied ? '¡Copiado!' : 'Copiar'"></button>
                                        </div>
                                    </template>
                                    <p x-show="m.cci" style="font-size:12px;margin:-6px 0 10px">CCI: <span x-text="m.cci"></span></p>
                                    <p x-show="m.instructions" x-text="m.instructions" style="font-size:13px;margin-bottom:10px"></p>
                                    <p style="margin-bottom:10px">Paga <b x-text="'S/ ' + booked?.deposit"></b> y escribe el número de operación que te muestra tu app.</p>
                                    <div class="field">
                                        <label :for="'op-' + m.method">N.º de operación</label>
                                        <input :id="'op-' + m.method" type="text" inputmode="numeric" maxlength="40" x-model.trim="operation" autocomplete="off">
                                    </div>
                                    {{-- Opcional: la captura ayuda a la barbería a ubicar el pago más rápido. --}}
                                    <div class="proof">
                                        <label class="proof-pick" x-show="!proof">
                                            <input type="file" accept="image/*" @change="pickProof($event)">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="15" rx="2"/><circle cx="12" cy="12.5" r="3.5"/><path d="M8 5l1.5-2h5L16 5"/></svg>
                                            <span><b>Adjuntar captura del pago</b><small>Opcional · ayuda a confirmar tu pago más rápido</small></span>
                                        </label>
                                        <div class="proof-chip" x-show="proof" x-cloak>
                                            <img :src="proofPreview" alt="Captura adjunta">
                                            <span><b>Captura adjunta</b><small x-text="proofLabel"></small></span>
                                            <button type="button" @click="clearProof()" aria-label="Quitar captura">✕</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                <div class="summary">
                    <div><span>Servicio</span><span x-text="booked?.service"></span></div>
                    <div><span>Fecha</span><span x-text="booked ? dateLabel(booked.date) : ''"></span></div>
                    <div><span>Hora</span><span x-text="booked ? fmt(booked.time) : ''"></span></div>
                    <div class="total" x-show="booked?.deposit > 0"><span>Anticipo</span><span x-text="'S/ ' + booked?.deposit"></span></div>
                    <div><span>Pagas en la barbería</span><span x-text="booked ? 'S/ ' + +(booked.price - booked.deposit).toFixed(2) : ''"></span></div>
                </div>
            </div>

            <p class="err" x-show="error && mode() !== 'complete'" x-text="error" style="margin-top:12px"></p>
        </div>

        <div class="sheet-foot">
            <button class="btn btn-ghost" x-show="step > 1 && step < 4" @click="step--; error = ''">Atrás</button>
            <button class="btn btn-blue" x-show="step < 3" :disabled="!canNext()" :class="!canNext() && 'is-off'" @click="canNext() && step++">Continuar</button>
            <button class="btn btn-blue" x-show="step === 3 && mode() === 'complete'" :disabled="!canComplete() || saving" :class="(!canComplete() || saving) && 'is-off'" @click="complete()">
                <span x-text="saving ? 'Guardando…' : 'Guardar y continuar'"></span>
            </button>
            <button class="btn btn-blue" x-show="step === 3 && mode() === 'ready'" :disabled="saving" :class="saving && 'is-off'" @click="confirm()">
                <svg><use href="#i-check"/></svg> <span x-text="saving ? 'Reservando…' : 'Confirmar reserva'"></span>
            </button>
            <button class="btn btn-blue" x-show="step === 4 && phase() === 'pay' && payWith === 'mp'" :disabled="saving" :class="saving && 'is-off'" @click="payOnline()">
                <span x-text="saving ? 'Abriendo Mercado Pago…' : 'Pagar S/ ' + booked?.deposit"></span>
            </button>
            <button class="btn btn-blue" x-show="step === 4 && (phase() === 'pay' || phase() === 'expired') && payWith && payWith !== 'mp'" :disabled="saving || operation.length < 4" :class="(saving || operation.length < 4) && 'is-off'" @click="reportPaid()">
                <span x-text="saving ? 'Enviando…' : 'Ya pagué'"></span>
            </button>
            <button class="btn btn-blue" x-show="step === 4 && phase() === 'expired'" @click="book(sel || booked?.service_id)">Elegir otro horario</button>
            <button class="btn btn-blue" x-show="step === 4 && ['confirmed', 'reported', 'cancelled'].includes(phase())" @click="open = false">Listo</button>
            @unless($googleReady)
                <button class="btn btn-blue" x-show="step === 3 && mode() === 'guest'" @click="sendWhatsapp(service())">
                    <svg><use href="#i-wa"/></svg> Enviar por WhatsApp
                </button>
            @endunless
        </div>
    </div>
</div>

<script>
    function barberPage() {
        const services = @json($bookServices);
        const team = @json($bookTeam);
        const sampleHours = @json($mb['hours']);
        const live = @json($live);
        const today = @json($todayKey);
        const promo = @json($promo) || {};
        const PENDING_CLUB = 'mb_pending_club';
        const wa = @json($waDigits);
        const storeName = @json($store->name);
        const urls = @json($bookingUrls);
        const PENDING = 'mb_pending_booking';
        const PENDING_WORK = 'mb_pending_work';
        const DOW = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
        const MON = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Set', 'Oct', 'Nov', 'Dic'];
        const pad = n => String(n).padStart(2, '0');
        const toMin = s => { const [h, m] = s.split(':').map(Number); return h * 60 + m; };
        const csrf = () => document.querySelector('meta[name=csrf-token]').content;
        const getJson = async url => { const r = await fetch(url, { headers: { Accept: 'application/json' } }); if (!r.ok) throw new Error(r.status); return r.json(); };

        return {
            open: false, step: 1, sel: null, usePromo: false, date: null, time: null, barber: null, team,
            customer: @json($customer),
            name: '', phone: '', acceptPrivacy: false, acceptWa: false, acceptPromos: false,
            saving: false, error: '', loading: false, slotList: [], dayCounts: {}, dayTimes: {}, daysOf: null, daysAt: 0, daysReq: null, booked: null,
            payment: { mercadopago: false, manual: [] }, payWith: null, operation: '', proof: null, proofPreview: '', proofLabel: '', payState: null, holdLeft: '', copied: false, now: Date.now(),
            services, promo, days: [], left: { d: null, h: null, m: null },
            club: @json($club), clubError: '', stars: 0, comment: '', reviewDone: false, reviewError: '',

            init() {
                // Días desde "hoy" en la hora de la barbería (no la del teléfono del cliente).
                const [y, mo, da] = today.split('-').map(Number);
                for (let i = 0; i < 14; i++) {
                    const d = new Date(y, mo - 1, da + i);
                    this.days.push({ key: `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`, dow: i === 0 ? 'Hoy' : DOW[d.getDay()], num: d.getDate(), mon: MON[d.getMonth()], day: d.getDay(), date: d });
                }
                if (promo.until) { this.tick(); setInterval(() => this.tick(), 30000); }
                if (this.customer) {
                    this.name = this.customer.name || '';
                    this.phone = (this.customer.phone || '').replace(/\D/g, '').replace(/^51(?=9\d{8}$)/, '');
                }
                this.$watch('date', () => this.loadSlots());
                this.$watch('sel', () => this.loadDays());
                this.$watch('barber', () => { this.time = null; this.loadDays(); });
                this.resumePending();
                this.resumePayment();
                if (this.customer && live && sessionStorage.getItem(PENDING_CLUB)) { sessionStorage.removeItem(PENDING_CLUB); this.joinClub(); }
                this.resumeWork();
                setInterval(() => this.clock(), 1000);
                const io = new IntersectionObserver(es => es.forEach(e => { if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); } }), { threshold: .12 });
                document.querySelectorAll('.reveal').forEach(el => io.observe(el));
            },
            tick() {
                const ms = new Date(promo.until.replace(' ', 'T')) - new Date();
                if (ms <= 0) { this.left = { d: null }; return; }
                this.left = { d: Math.floor(ms / 864e5), h: pad(Math.floor(ms / 36e5) % 24), m: pad(Math.floor(ms / 6e4) % 60) };
            },
            book(id = null, withPromo = false) {
                if (withPromo && promo.members_only && this.club.status !== 'active') {
                    this.clubError = 'Esa promoción es solo para miembros del Club. Solicita tu ingreso aquí.';
                    document.getElementById('club')?.scrollIntoView({ behavior: 'smooth' });
                    return;
                }
                this.booked = null; this.error = '';
                this.sel = id; this.usePromo = withPromo && id === promo.service;
                this.step = id ? 2 : 1; this.time = null;
                this.open = true;
                if (id) this.loadDays();   // the "sel" watcher shares this same request
            },
            bookWith(barberId) { this.barber = barberId; this.book(); },

            // ── Nuestro trabajo: visor vertical a pantalla completa (desliza para pasar), con me gusta y comentarios ──
            work: @json($workFeed), workAll: false, reel: null, reelPaused: false, reelMuted: false, burst: null,
            commentsOpen: false, commentList: [], commentsLoading: false, commentText: '', commentError: '', workLogin: null, workToast: '',
            fmtCount(n) {
                n = Number(n) || 0;
                if (n >= 1e6) return `${(n / 1e6).toFixed(1).replace(/\.0$/, '')} M`;
                if (n >= 1e3) return `${(n / 1e3).toFixed(1).replace(/\.0$/, '')} mil`;
                return String(n);
            },
            slides() { return [...(this.$refs.reelTrack?.querySelectorAll('.reel-slide') || [])]; },
            // Photos load when they are near; videos only start downloading when they are about to be seen.
            loadSlide(el, preload) {
                const img = el.querySelector('img[data-src]');
                if (img && !img.getAttribute('src')) {
                    img.src = img.dataset.src;
                    const blur = el.querySelector('.work-blur'); if (blur) blur.style.backgroundImage = `url(${JSON.stringify(img.dataset.src)})`;
                }
                const v = el.querySelector('video[data-src]');
                if (v && preload && !v.getAttribute('src')) { v.preload = preload; v.src = v.dataset.src; }
            },
            // Touching a tile starts loading it, so the viewer opens already playing.
            warmWork(i) { const el = this.slides()[i]; if (el) this.loadSlide(el, 'auto'); },
            openWork(i) {
                if (!this.work[i]) return;
                this.reel = i; this.reelPaused = false; this.commentsOpen = false;
                document.documentElement.style.overflow = 'hidden';
                history.replaceState(null, '', `${location.pathname}${location.search}#trabajo-${this.work[i].id}`);
                this.$nextTick(() => {
                    const track = this.$refs.reelTrack;
                    track.scrollTop = i * track.clientHeight;
                    this.activate(i);
                });
            },
            closeWork() {
                if (this.reel === null) return;
                this.slides().forEach(el => el.querySelector('video')?.pause());
                this.reel = null; this.commentsOpen = false; this.workLogin = null;
                document.documentElement.style.overflow = '';
                if (location.hash.startsWith('#trabajo-')) history.replaceState(null, '', `${location.pathname}${location.search}`);
            },
            activate(i) {
                this.slides().forEach((el, n) => {
                    const v = el.querySelector('video');
                    if (n !== i) { v?.pause(); if (Math.abs(n - i) === 1) this.loadSlide(el, 'metadata'); return; }
                    this.loadSlide(el, 'auto');
                    if (!v) { this.reelPaused = false; return; }
                    v.muted = this.reelMuted;
                    v.play().then(() => { this.reelPaused = false; }).catch(() => {
                        // Some phones refuse sound without a fresh tap: start muted instead.
                        v.muted = this.reelMuted = true;
                        v.play().then(() => { this.reelPaused = false; }).catch(() => { this.reelPaused = true; });
                    });
                });
                if (this.commentsOpen) this.loadComments();
            },
            reelScrolled() {
                if (this.reel === null) return;
                const track = this.$refs.reelTrack;
                const i = Math.round(track.scrollTop / track.clientHeight);
                if (i !== this.reel && this.work[i]) {
                    this.reel = i; this.activate(i);
                    history.replaceState(null, '', `${location.pathname}${location.search}#trabajo-${this.work[i].id}`);
                }
            },
            stepReel(d) {
                const i = Math.min(this.work.length - 1, Math.max(0, this.reel + d));
                this.$refs.reelTrack.scrollTo({ top: i * this.$refs.reelTrack.clientHeight, behavior: 'smooth' });
            },
            // One tap pauses the video; two quick taps give a like (with the heart), like on TikTok.
            tapWork(i) {
                const now = Date.now();
                if (now - (this._lastTap || 0) < 300) { clearTimeout(this._tapTimer); this._lastTap = 0; this.likeWork(i, true); return; }
                this._lastTap = now;
                this._tapTimer = setTimeout(() => {
                    const v = this.slides()[i]?.querySelector('video');
                    if (!v) return;
                    if (v.paused) { v.play(); this.reelPaused = false; } else { v.pause(); this.reelPaused = true; }
                }, 300);
            },
            syncReelSound() { this.slides().forEach(el => { const v = el.querySelector('video'); if (v) v.muted = this.reelMuted; }); },
            reelTime(e) {
                const v = e.target, bar = v.parentElement.querySelector('.reel-bar i');
                if (bar && v.duration) bar.style.width = `${(v.currentTime / v.duration) * 100}%`;
            },
            async likeWork(i, doubleTap = false) {
                const w = this.work[i];
                if (!w) return;
                if (!this.customer) { this.workLogin = true; return; }
                if (doubleTap) {
                    this.burst = null; this.$nextTick(() => { this.burst = i; });
                    clearTimeout(this._burstT); this._burstT = setTimeout(() => { this.burst = null; }, 800);
                    if (w.liked) return;
                }
                if (w.busy) return;
                const undo = () => { w.liked = !w.liked; w.likes = Math.max(0, w.likes + (w.liked ? 1 : -1)); };
                w.busy = true; undo();
                try {
                    const { res, data } = await this.post(`${urls.work}/${w.id}/me-gusta`);
                    if (res.ok) { w.liked = data.liked; w.likes = data.likes; return; }
                    undo();
                    if (res.status === 401) { this.customer = null; this.workLogin = true; return; }
                    this.toast(data.message || 'No pudimos guardar tu me gusta. Intenta de nuevo.');
                } catch (e) { undo(); this.toast('Sin conexión. Revisa tu internet.'); }
                finally { w.busy = false; }
            },
            openComments() { this.commentsOpen = true; this.commentError = ''; this.loadComments(); },
            async loadComments() {
                const w = this.work[this.reel];
                if (!w) return;
                this.commentsLoading = true; this.commentList = []; this.commentError = '';
                try {
                    const data = await getJson(`${urls.work}/${w.id}/comentarios`);
                    if (this.work[this.reel]?.id !== w.id) return;
                    this.commentList = data.comments; w.comments = data.count;
                } catch (e) { this.commentError = 'No pudimos cargar los comentarios. Intenta de nuevo.'; }
                finally { this.commentsLoading = false; }
            },
            async sendComment() {
                const w = this.work[this.reel], text = this.commentText.trim();
                if (!w || !text || this.saving) return;
                this.saving = true; this.commentError = '';
                try {
                    const { res, data } = await this.post(`${urls.work}/${w.id}/comentarios`, { comentario: text });
                    if (res.ok) { this.commentList.unshift(data.comment); w.comments = data.count; this.commentText = ''; return; }
                    if (res.status === 401) { this.customer = null; return; }
                    this.commentError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'No pudimos publicar tu comentario. Intenta de nuevo.');
                } catch (e) { this.commentError = 'Sin conexión. Revisa tu internet e intenta de nuevo.'; }
                finally { this.saving = false; }
            },
            async deleteComment(c) {
                const w = this.work[this.reel];
                if (!w || !confirm('¿Eliminar tu comentario?')) return;
                try {
                    const res = await fetch(`${urls.work}/${w.id}/comentarios/${c.id}`, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() } });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok) { this.commentList = this.commentList.filter(x => x.id !== c.id); w.comments = data.count; }
                    else this.commentError = data.message || 'No pudimos eliminar tu comentario.';
                } catch (e) { this.commentError = 'Sin conexión. Revisa tu internet e intenta de nuevo.'; }
            },
            // Sign in with Google and come back to the same photo or video, with the like or the comments open.
            loginForWork(action) {
                sessionStorage.setItem(PENDING_WORK, JSON.stringify({ id: this.work[this.reel]?.id, action }));
                window.location.href = urls.google;
            },
            resumeWork() {
                let p = null;
                try { p = JSON.parse(sessionStorage.getItem(PENDING_WORK) || 'null'); } catch (e) {}
                if (p) sessionStorage.removeItem(PENDING_WORK);
                const linked = location.hash.match(/^#trabajo-(\d+)$/);
                const id = p && this.customer ? p.id : (linked ? Number(linked[1]) : null);
                const i = this.work.findIndex(w => w.id === id);
                if (i < 0) return;
                if (new URLSearchParams(location.search).has('tribio_pass_login')) history.replaceState(null, '', location.pathname + location.hash);
                this.openWork(i);
                if (p && this.customer) {
                    if (p.action === 'like' && !this.work[i].liked) this.likeWork(i);
                    if (p.action === 'comment') this.openComments();
                }
            },
            async shareWork(i) {
                const w = this.work[i];
                const url = `${location.origin}${location.pathname}#trabajo-${w.id}`;
                const title = w.service ? `${w.service.name} · ${storeName}` : storeName;
                if (navigator.share) { try { await navigator.share({ title, url }); } catch (e) {} return; }
                try { await navigator.clipboard.writeText(url); this.toast('Enlace copiado'); } catch (e) { this.toast(url); }
            },
            toast(message) { this.workToast = message; clearTimeout(this._toastT); this._toastT = setTimeout(() => { this.workToast = ''; }, 2200); },
            // "Reservar este corte": the booking opens with that service chosen, on the day-and-time step.
            bookWork(i) {
                const s = this.work[i]?.service;
                this.closeWork();
                this.book(s && this.services.some(x => x.id === s.id) ? s.id : null);
            },
            service() { return this.services.find(s => s.id === this.sel); },
            priceOf(s) { if (!s) return 0; return (this.usePromo && s.id === promo.service) ? promo.price : s.price; },
            depositOf(s) { if (!s) return 0; return (this.usePromo && s.id === promo.service && promo.deposit !== undefined) ? promo.deposit : s.deposit; },

            // ── Disponibilidad: en vivo desde la agenda real; en modo muestra, calculada con el horario de ejemplo ──
            dayOpen(d) { return live ? (this.dayCounts[d.key] ?? 0) > 0 : !!sampleHours[d.day]; },
            // One request brings the 14 days with their free times (cached for a minute per service): it starts as
            // soon as the service is chosen and changing day needs no other request.
            async loadDays(force = false) {
                if (!this.sel) return;
                if (!live) { this.pickDay(); return; }
                const sel = this.agendaKey();
                const fresh = this.daysOf === sel && Date.now() - this.daysAt < 60000;
                if (!force && (fresh || (this.daysOf === sel && this.daysReq))) {
                    if (this.daysReq) await this.daysReq;
                    if (this.agendaKey() === sel) this.pickDay();
                    return;
                }
                this.daysOf = sel; this.daysAt = Date.now(); this.loading = true;
                const req = this.daysReq = getJson(`${urls.days}?servicio=${this.sel}${this.barberQuery()}`).then(data => {
                    if (this.daysOf !== sel) return;
                    this.dayCounts = Object.fromEntries(data.days.map(d => [d.date, d.slots]));
                    this.dayTimes = Object.fromEntries(data.days.map(d => [d.date, d.times ?? null]));
                }).catch(() => {
                    if (this.daysOf !== sel) return;
                    this.daysOf = null; this.error = 'No pudimos cargar los horarios. Revisa tu conexión.';
                });
                await req;
                if (this.daysReq === req) this.daysReq = null;
                if (this.agendaKey() !== sel) return;
                this.loading = false;
                this.pickDay();
            },
            pickDay() {
                if (this.date && this.days.find(d => d.key === this.date && this.dayOpen(d))) { this.loadSlots(); return; }
                this.date = (this.days.find(d => this.dayOpen(d)) || {}).key || null;
            },
            async loadSlots() {
                this.slotList = [];
                if (!this.sel || !this.date) return;
                if (!live) { this.slotList = this.sampleSlots(); return; }
                if (this.daysOf === this.agendaKey() && Array.isArray(this.dayTimes[this.date])) { this.slotList = this.dayTimes[this.date]; return; }
                this.loading = true;
                try {
                    const data = await getJson(`${urls.slots}?servicio=${this.sel}&fecha=${this.date}${this.barberQuery()}`);
                    if (data.date === this.date) this.slotList = data.slots;
                } catch (e) { this.error = 'No pudimos cargar los horarios. Revisa tu conexión.'; }
                this.loading = false;
            },
            sampleSlots() {
                const d = this.days.find(x => x.key === this.date); const h = d && sampleHours[d.day]; const s = this.service();
                if (!h || !s) return [];
                const out = [], now = new Date(), isToday = d.key === today, nowMin = now.getHours() * 60 + now.getMinutes() + 60;
                for (let m = toMin(h[0]); m + s.min <= toMin(h[1]); m += 30) {
                    if (isToday && m < nowMin) continue;
                    out.push(`${pad(Math.floor(m / 60))}:${pad(m % 60)}`);
                }
                return out;
            },
            get slots() { return this.slotList; },
            // Days and times depend on the service and on who cuts (or "Cualquiera").
            agendaKey() { return `${this.sel}|${this.barber || ''}`; },
            barberQuery() { return this.barber ? `&barbero=${this.barber}` : ''; },
            barberLabel() {
                if (this.team.length === 1) return this.team[0].name;
                return this.team.find(b => b.id === this.barber)?.name || 'El primero libre';
            },

            fmt(t) { let [h, m] = t.split(':').map(Number); const ap = h >= 12 ? 'pm' : 'am'; h = h % 12 || 12; return `${h}:${pad(m)} ${ap}`; },
            dateLabel(key = this.date) { const d = this.days.find(x => x.key === key); return d ? d.date.toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' }) : key; },
            phoneOk() { return /^9\d{8}$/.test(this.phone); },
            prettyPhone(p) { const d = (p || '').replace(/\D/g, '').replace(/^51(?=9\d{8}$)/, ''); return d.length === 9 ? `+51 ${d.slice(0, 3)} ${d.slice(3, 6)} ${d.slice(6)}` : (p || ''); },
            canNext() { return this.step === 1 ? !!this.sel : !!(this.date && this.time); },

            // guest → nuevo cliente (crea su Tribio Pass con Google) · complete → primera vez (celular + términos, una sola vez) · ready → reserva directa
            mode() { return !this.customer ? 'guest' : (this.customer.profile_complete ? 'ready' : 'complete'); },
            title() {
                if (this.step === 4) return ({ confirmed: '¡Cita confirmada!', reported: '¡Aviso recibido!', pay: 'Paga tu anticipo', expired: 'Turno liberado', cancelled: 'Reserva cancelada' })[this.phase()];
                return this.step === 1 ? 'Elige tu servicio' : this.step === 2 ? (this.team.length > 1 ? '¿Con quién y cuándo?' : 'Elige día y hora') : ({ guest: 'Crea tu cuenta', complete: 'Completa tu cuenta', ready: 'Confirma tu reserva' })[this.mode()];
            },
            canComplete() { return this.name.length >= 3 && this.phoneOk() && (this.customer?.terms_accepted || this.acceptPrivacy); },

            // La reserva elegida sobrevive al ida y vuelta con Google.
            goGoogle() {
                sessionStorage.setItem(PENDING, JSON.stringify({ sel: this.sel, usePromo: this.usePromo, date: this.date, time: this.time, barber: this.barber }));
                window.location.href = urls.google;
            },
            async resumePending() {
                let p = null;
                try { p = JSON.parse(sessionStorage.getItem(PENDING) || 'null'); } catch (e) {}
                if (!p || !this.customer) return;
                sessionStorage.removeItem(PENDING);
                if (new URLSearchParams(location.search).has('tribio_pass_login')) history.replaceState(null, '', location.pathname + location.hash);
                if (!this.services.find(s => s.id === p.sel)) return;
                this.sel = p.sel; this.usePromo = !!p.usePromo; this.barber = this.team.some(b => b.id === p.barber) ? p.barber : null; this.open = true; this.step = 2;
                await this.loadDays();
                this.date = p.date; await this.loadSlots();
                if (this.slots.includes(p.time)) { this.time = p.time; this.step = 3; }
            },
            async complete() {
                if (!this.canComplete() || this.saving) return;
                this.saving = true; this.error = '';
                try {
                    const res = await fetch(urls.complete, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() },
                        body: JSON.stringify({ name: this.name, phone: this.phone, terms: this.acceptPrivacy ? 1 : 0, whatsapp: this.acceptWa ? 1 : 0, marketing: this.acceptPromos ? 1 : 0 }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) { this.error = data.errors ? Object.values(data.errors)[0][0] : 'No pudimos guardar tus datos. Intenta de nuevo.'; return; }
                    this.customer = { ...this.customer, ...data.user };
                } catch (e) {
                    this.error = 'Sin conexión. Revisa tu internet e intenta de nuevo.';
                } finally { this.saving = false; }
            },
            async logout() {
                await fetch(urls.logout, { method: 'POST', headers: { 'Accept': 'application/json' } }).catch(() => {});
                this.customer = null; this.name = ''; this.phone = '';
            },

            // ── Reservar: en vivo queda registrada en la agenda; en modo muestra se avisa por WhatsApp ──
            async confirm() {
                const s = this.service();
                if (!s || !this.time || this.saving) return;
                if (!live) { this.sendWhatsapp(s); return; }
                this.saving = true; this.error = '';
                try {
                    const res = await fetch(urls.store, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() },
                        body: JSON.stringify({ servicio: s.id, fecha: this.date, hora: this.time, barbero: this.barber, promo: this.usePromo && s.id === promo.service ? promo.id : null, whatsapp: this.acceptWa && !this.customer?.whatsapp ? 1 : 0 }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.status === 401) { this.customer = null; return; }
                    if (res.status === 409) { this.customer = { ...this.customer, profile_complete: false }; return; }
                    if (!res.ok) {
                        this.error = data.message || 'No pudimos reservar. Intenta de nuevo.';
                        if (data.code === 'slot') { this.time = null; this.step = 2; await this.loadDays(true); }
                        return;
                    }
                    if (this.acceptWa) this.customer = { ...this.customer, whatsapp: true };
                    this.showBooked(data);
                } catch (e) {
                    this.error = 'Sin conexión. Revisa tu internet e intenta de nuevo.';
                } finally { this.saving = false; }
            },
            // ── Anticipo ──
            phase() {
                const b = this.booked;
                if (!b) return null;
                if (b.status === 'confirmed' || b.status === 'in_service' || b.status === 'completed') return 'confirmed';
                if (b.late_report) return 'expired';
                if (b.status !== 'pending_payment') return 'cancelled';
                if (b.deposit_reported) return 'reported';
                if (b.hold_expires_at && new Date(b.hold_expires_at).getTime() <= this.now) return 'expired';
                return 'pay';
            },
            showBooked(data) {
                this.booked = data.appointment; this.payment = data.payment || this.payment;
                this.payWith = this.payment.mercadopago ? 'mp' : (this.payment.manual[0]?.method || null);
                // This slot is no longer free: the next look at the times must come from the server, not the minute-long cache.
                this.daysOf = null;
                this.operation = ''; this.clearProof(); this.error = ''; this.step = 4; this.open = true; this.clock();
            },
            clock() {
                this.now = Date.now();
                // Out of time, Mercado Pago is no longer offered: a Yape/Plin already sent can still be reported.
                if (this.payWith === 'mp' && this.phase() === 'expired') this.payWith = this.payment.manual[0]?.method || null;
                const end = this.booked?.hold_expires_at && new Date(this.booked.hold_expires_at).getTime();
                if (!end) { this.holdLeft = ''; return; }
                const s = Math.max(0, Math.round((end - this.now) / 1000));
                this.holdLeft = `${Math.floor(s / 60)}:${pad(s % 60)} min`;
            },
            async post(url, body = {}) {
                const form = body instanceof FormData;
                const headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() };
                if (!form) headers['Content-Type'] = 'application/json';
                const res = await fetch(url, { method: 'POST', headers, body: form ? body : JSON.stringify(body) });
                return { res, data: await res.json().catch(() => ({})) };
            },
            async payOnline() {
                if (this.saving) return;
                this.saving = true; this.error = '';
                try {
                    const { res, data } = await this.post(`${urls.store}/${this.booked.id}/pagar`);
                    if (res.ok && data.redirect) { window.location.href = data.redirect; return; }
                    this.error = data.message || 'No pudimos abrir Mercado Pago. Intenta de nuevo.';
                    this.saving = false;
                } catch (e) { this.error = 'Sin conexión. Revisa tu internet e intenta de nuevo.'; this.saving = false; }
            },
            async reportPaid() {
                if (this.saving || this.operation.length < 4) return;
                this.saving = true; this.error = '';
                try {
                    const body = new FormData();
                    body.append('metodo', this.payWith); body.append('operacion', this.operation);
                    if (this.proof) body.append('captura', this.proof, this.proof.name || 'captura.jpg');
                    const { res, data } = await this.post(`${urls.store}/${this.booked.id}/pago-manual`, body);
                    if (res.ok) { this.booked = data.appointment; return; }
                    this.error = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'No pudimos enviar tu aviso. Intenta de nuevo.');
                } catch (e) { this.error = 'Sin conexión. Revisa tu internet e intenta de nuevo.'; }
                finally { this.saving = false; }
            },
            // Captura opcional del Yape/Plin: se achica en el celular antes de subirla (menos datos, sin metadatos).
            async pickProof(e) {
                const file = e.target.files?.[0]; e.target.value = '';
                if (!file) return;
                if (!file.type.startsWith('image/')) { this.error = 'La captura debe ser una imagen.'; return; }
                this.error = '';
                let out = file;
                try {
                    const bmp = await createImageBitmap(file);
                    const k = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
                    const c = document.createElement('canvas'); c.width = Math.round(bmp.width * k); c.height = Math.round(bmp.height * k);
                    c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
                    const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', .82));
                    if (blob && blob.size < file.size) out = new File([blob], 'captura.jpg', { type: 'image/jpeg' });
                } catch (_) { /* formato que el navegador no lee (p. ej. HEIC): se sube tal cual */ }
                if (out.size > 8 * 1024 * 1024) { this.error = 'La captura pesa más de 8 MB. Prueba con otra.'; return; }
                this.clearProof();
                this.proof = out; this.proofPreview = URL.createObjectURL(out);
                this.proofLabel = out.size > 1048576 ? (out.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(out.size / 1024)) + ' KB';
            },
            clearProof() {
                if (this.proofPreview) URL.revokeObjectURL(this.proofPreview);
                this.proof = null; this.proofPreview = ''; this.proofLabel = '';
            },
            // ── Club y reseñas ──
            shownStamps() { return this.club.status === 'active' || !live ? this.club.stamps : 0; },
            async joinClub() {
                if (this.saving) return;
                this.clubError = '';
                if (!this.customer) { sessionStorage.setItem(PENDING_CLUB, '1'); window.location.href = urls.google; return; }
                this.saving = true;
                try {
                    const { res, data } = await this.post(urls.club);
                    if (res.ok) { this.club = data.club; return; }
                    if (res.status === 409) { this.clubError = 'Completa tu Tribio Pass (celular) para unirte: haz tu primera reserva o escríbenos.'; return; }
                    this.clubError = data.message || 'No pudimos enviar tu solicitud. Intenta de nuevo.';
                } catch (e) { this.clubError = 'Sin conexión. Revisa tu internet e intenta de nuevo.'; }
                finally { this.saving = false; }
            },
            async sendReview(id) {
                if (this.saving || !this.stars) return;
                this.saving = true; this.reviewError = '';
                try {
                    const { res, data } = await this.post(`${urls.store}/${id}/resena`, { estrellas: this.stars, comentario: this.comment });
                    if (res.ok) { this.reviewDone = true; return; }
                    this.reviewError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'No pudimos publicar tu reseña. Intenta de nuevo.');
                } catch (e) { this.reviewError = 'Sin conexión. Revisa tu internet e intenta de nuevo.'; }
                finally { this.saving = false; }
            },
            copy(text) {
                navigator.clipboard?.writeText(text).then(() => { this.copied = true; setTimeout(() => this.copied = false, 1500); }).catch(() => {});
            },
            // Vuelta de Mercado Pago: ?reserva=ID&pago=estado. El estado real lo da el servidor, no la URL.
            async resumePayment() {
                const q = new URLSearchParams(location.search);
                const id = q.get('reserva');
                if (!id || !this.customer || !live) return;
                this.payState = q.get('pago');
                history.replaceState(null, '', location.pathname + location.hash);
                for (let i = 0; i < 12; i++) {
                    try { this.showBooked(await getJson(`${urls.store}/${encodeURIComponent(id)}`)); } catch (e) { return; }
                    if (this.payState !== 'verificando' || this.phase() !== 'pay') return;
                    await new Promise(r => setTimeout(r, 5000));
                }
            },
            sendWhatsapp(s) {
                const who = this.customer?.profile_complete ? [`• Nombre: ${this.customer.name}`, `• Celular: ${this.prettyPhone(this.customer.phone)}`] : [];
                const msg = [
                    `Hola ${storeName} 👑, quiero reservar:`,
                    `• Servicio: ${s.name}${this.usePromo ? ' (promo)' : ''} — S/ ${this.priceOf(s)}`,
                    `• Fecha: ${this.dateLabel()}`,
                    `• Hora: ${this.fmt(this.time)}`,
                    ...who,
                ].join('\n');
                if (!wa) { this.error = 'Esta barbería aún está preparando sus reservas en línea. Mientras tanto, acércate al local.'; return; }
                window.open(`https://wa.me/${wa}?text=${encodeURIComponent(msg)}`, '_blank', 'noopener');
                this.open = false;
            },
        };
    }
</script>
</body>
</html>
