@extends('layouts.dashboard')
@section('title', $store->isBarbershop() ? 'Fotos y videos' : 'Galería') @section('page_title', $store->isBarbershop() ? 'Fotos y videos' : '🖼️ Galería')
@section('content')
@if($store->isBarbershop())
@php $reels = $items->filter->isVideo(); $maxReel = \App\Models\GalleryItem::REEL_MAX_SECONDS; @endphp
<div class="glass-card p-6 mb-6 reel-up" data-reel-uploader data-state="pick"
     data-action="{{ route('dashboard.galeria.video') }}" data-max-seconds="{{ $maxReel }}" data-max-mb="{{ \App\Models\GalleryItem::REEL_MAX_MB }}">
    <div class="flex flex-wrap items-baseline justify-between gap-2 mb-4">
        <div>
            <h2 class="text-white font-bold text-lg">Reels de tu trabajo</h2>
            <p class="text-white/50 text-sm">Videos verticales de hasta 5 minutos. Si es más largo o pesado, eliges la parte y lo aligeramos antes de subirlo.</p>
        </div>
        @if($reels->isNotEmpty())<span class="badge">{{ $reels->count() }} {{ $reels->count() === 1 ? 'reel' : 'reels' }}</span>@endif
    </div>

    <input type="file" accept="video/mp4,video/quicktime,video/webm,video/*" hidden data-reel-input aria-label="Elegir video">

    {{-- 1. Elegir --}}
    <div class="reel-up-pick" data-reel-pick data-reel-show="pick">
        <span class="reel-up-icon" aria-hidden="true">🎬</span>
        <p class="text-white font-semibold">Arrastra tu video aquí o elígelo de tu galería</p>
        <p class="text-white/50 text-sm">MP4 o MOV del celular · hasta 5 min · lo dejamos listo para que cargue rápido</p>
        <button type="button" class="btn-primary mt-3" data-reel-choose>Elegir video</button>
    </div>

    {{-- 2. Recortar y 3. Subir --}}
    <div class="reel-up-editor" data-reel-show="editor working" hidden>
        <div class="reel-up-stage">
            <video data-reel-preview muted playsinline loop preload="metadata"></video>
            <button type="button" class="reel-up-mute" data-reel-mute>🔇 Sin sonido</button>
        </div>
        <div class="reel-up-side">
            <p class="text-white font-semibold" data-reel-info></p>
            <p class="reel-up-warn" data-reel-warn hidden></p>
            <p class="text-white/50 text-xs" data-reel-orient hidden>Este video es horizontal. Se verá bien, pero los reels verticales lucen mejor en el celular.</p>

            <div class="reel-up-trim" data-reel-show="editor">
                <div class="flex justify-between text-xs text-white/60 mb-1"><span>Desde <b data-reel-start-label>0:00</b></span><span>Hasta <b data-reel-end-label>0:00</b></span></div>
                <div class="reel-up-track">
                    <div class="reel-up-strip" data-reel-strip aria-hidden="true"></div>
                    <div class="reel-up-shade" aria-hidden="true"></div>
                    <div class="reel-up-selection" data-reel-selection aria-hidden="true"></div>
                    <div class="reel-up-playhead" data-reel-playhead aria-hidden="true"></div>
                    <input type="range" min="0" value="0" data-reel-start aria-label="Inicio del reel">
                    <input type="range" min="0" value="0" data-reel-end aria-label="Fin del reel">
                </div>
                <p class="text-white/50 text-xs mt-2">Mueve las marcas para elegir la parte que quieres mostrar.</p>
            </div>

            <p class="text-sm text-white/70" data-reel-summary></p>
            <p class="text-white/50 text-xs" data-reel-mode></p>

            <div data-reel-show="editor">
                <label class="input-label" for="reel-title">Título (opcional)</label>
                <input id="reel-title" type="text" maxlength="80" class="input-field" placeholder="Degradado con diseño" data-reel-title>
            </div>
            @if($feed && $services->isNotEmpty())
            <div data-reel-show="editor">
                <label class="input-label" for="reel-service">¿Qué servicio muestra? (opcional)</label>
                <select id="reel-service" class="input-field" data-reel-service>
                    <option value="">Ninguno</option>
                    @foreach($services as $svc)<option value="{{ $svc->id }}">{{ $svc->name }}{{ $svc->is_active ? '' : ' (oculto)' }}</option>@endforeach
                </select>
                <p class="text-white/50 text-xs mt-1">En tu página aparece el botón «Reservar este corte».</p>
            </div>
            @endif

            <div class="reel-up-progress" data-reel-show="working" role="status" aria-live="polite" hidden>
                <div class="reel-up-bar"><i data-reel-bar></i></div>
                <p class="text-sm text-white/70 mt-2" data-reel-stage>Preparando tu reel…</p>
                <p class="text-white/50 text-xs mt-1">No cierres esta página hasta que termine.</p>
            </div>

            <p class="text-xs text-white/50" data-reel-why hidden></p>
            <div class="flex flex-wrap gap-2" data-reel-show="editor">
                <button type="button" class="btn-primary" data-reel-submit>Subir reel</button>
                <button type="button" class="btn-ghost" data-reel-reset>Elegir otro video</button>
            </div>
            <div data-reel-show="working" hidden><button type="button" class="btn-ghost" data-reel-cancel>Cancelar</button></div>
        </div>
    </div>
    <p class="text-white/50 text-sm mt-2" data-reel-status role="status"></p>
    <p class="reel-up-error" data-reel-error role="alert" hidden></p>
    @error('video')<p class="reel-up-error" role="alert">{{ $message }}</p>@enderror
</div>

@if($reels->isNotEmpty())
<div class="reel-grid mb-6">
    @foreach($reels as $item)
    <div>
    <div class="reel-card group">
        @if($item->poster_url)
            <img src="{{ $item->poster_url }}" alt="" loading="lazy">
        @else
            <video src="{{ $item->image_url }}#t=0.5" muted playsinline preload="metadata"></video>
        @endif
        <span class="reel-card-top">▶ {{ $item->durationLabel() ?? 'Reel' }}@if($item->size_kb) · {{ $item->size_kb >= 1024 ? round($item->size_kb / 1024, 1) . ' MB' : $item->size_kb . ' KB' }}@endif</span>
        @if($item->title)<span class="reel-card-title">{{ $item->title }}</span>@endif
        @if($feed)<span class="reel-card-stats">♥ {{ (int) $item->likes_count }} · 💬 {{ (int) $item->comments_count }}</span>@endif
        <div class="reel-card-actions">
            <a href="{{ $item->image_url }}" target="_blank" rel="noopener" class="reel-card-btn">Ver</a>
            <form method="POST" action="{{ route('dashboard.galeria.destroy', $item) }}" onsubmit="return confirm('¿Eliminar este reel?')">@csrf @method('DELETE')
                <button type="submit" class="reel-card-btn is-danger">Eliminar</button>
            </form>
        </div>
    </div>
    @if($feed && $services->isNotEmpty())@include('dashboard.gallery._service', ['item' => $item])@endif
    </div>
    @endforeach
</div>
@endif
@php $items = $items->reject->isVideo(); @endphp
@endif
<div class="glass-card p-6 mb-6">
    <form method="POST" action="{{ route('dashboard.galeria.store') }}" enctype="multipart/form-data" class="space-y-4">@csrf
        <x-image-picker name="images[]" label="Agregar fotos a la galería" :multiple="true" :max-mb="5" save-label="Subir fotos a la galería" />
    </form>
    <p class="text-xs text-white/50 mt-4">@if($store->isBarbershop())⭐ Marca con «Usar en portada» las fotos que quieres de fondo en la portada de tu página: se van pasando solas como slides (hasta 6, en este orden).@else⭐ Marca las fotos que quieres usar en la portada (banner principal) de tu tienda — se actualiza solo, en el orden en que las subiste.@endif</p>
</div>
@if($items->isEmpty())
<div class="glass-card p-12 text-center"><p class="text-5xl mb-4">🖼️</p><p class="text-white/40">Sin imágenes aún. Sube fotos de tu negocio.</p></div>
@else
<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4">
    @foreach($items as $item)
    @php $isHero = $item->type === 'hero'; @endphp
    <div>
    <div class="relative group rounded-2xl overflow-hidden aspect-square bg-white/5">
        <img src="{{ $item->image_url }}" alt="" loading="lazy" class="w-full h-full object-cover group-hover:scale-105 transition-transform">
        @if($isHero)
            <span class="absolute top-2 left-2 bg-tribio-cyan text-black text-[10px] font-bold px-2 py-1 rounded-full shadow z-10">⭐ En la portada</span>
        @endif
        <div class="absolute inset-0 bg-black/50 opacity-0 group-hover:opacity-100 transition-opacity flex flex-col items-center justify-center gap-2">
            <form method="POST" action="{{ route('dashboard.galeria.toggle-hero', $item) }}">@csrf
                <button type="submit" class="{{ $isHero ? 'bg-white/20 text-white' : 'bg-tribio-cyan text-black' }} px-3 py-1.5 rounded-lg text-xs font-bold">
                    {{ $isHero ? '✕ Quitar de la portada' : '⭐ Usar en portada' }}
                </button>
            </form>
            <form method="POST" action="{{ route('dashboard.galeria.destroy', $item) }}" onsubmit="return confirm('¿Eliminar?')">@csrf @method('DELETE')
                <button type="submit" class="bg-red-500 text-white px-3 py-1.5 rounded-lg text-xs font-medium">Eliminar</button>
            </form>
        </div>
        @if($feed)<span class="absolute bottom-2 left-2 z-10 bg-black/60 text-white text-[11px] font-semibold px-2 py-0.5 rounded-full">♥ {{ (int) $item->likes_count }} · 💬 {{ (int) $item->comments_count }}</span>@endif
    </div>
    @if($feed && $services->isNotEmpty())@include('dashboard.gallery._service', ['item' => $item])@endif
    </div>
    @endforeach
</div>
@endif

@if($feed)
<div class="glass-card p-6 mt-6" id="comentarios">
    <div class="flex flex-wrap items-baseline justify-between gap-2 mb-4">
        <div>
            <h2 class="text-white font-bold text-lg">Comentarios de tus clientes</h2>
            <p class="text-white/50 text-sm">Los dejan en tus fotos y reels desde tu página, con su Tribio Pass. Si alguno no te gusta, ocúltalo.</p>
        </div>
        @if($comments->isNotEmpty())<span class="badge">{{ $comments->count() }}</span>@endif
    </div>
    @forelse($comments as $c)
    <div class="flex items-start gap-3 py-3 border-t border-white/10 {{ $c->hidden_at ? 'opacity-50' : '' }}">
        @php $thumb = $c->item?->isVideo() ? $c->item->poster_url : $c->item?->image_url; @endphp
        @if($thumb)<img src="{{ $thumb }}" alt="" class="w-10 h-14 rounded-lg object-cover flex-none" loading="lazy">@else<span class="w-10 h-14 rounded-lg bg-white/10 grid place-items-center flex-none">▶</span>@endif
        <div class="min-w-0 flex-1">
            <p class="text-white/60 text-xs"><b class="text-white">{{ $c->user?->name ?? 'Cliente' }}</b> · {{ $c->created_at->locale('es')->diffForHumans() }}@if($c->item?->title) · en «{{ $c->item->title }}»@endif @if($c->hidden_at)<span class="badge ml-1">Oculto</span>@endif</p>
            <p class="text-white text-sm mt-0.5 break-words">{{ $c->body }}</p>
        </div>
        <form method="POST" action="{{ route('dashboard.galeria.comments.moderate', $c) }}">@csrf @method('PATCH')
            <input type="hidden" name="hidden" value="{{ $c->hidden_at ? 0 : 1 }}">
            <button type="submit" class="btn-ghost text-xs">{{ $c->hidden_at ? 'Mostrar' : 'Ocultar' }}</button>
        </form>
    </div>
    @empty
    <p class="text-white/40 text-sm">Aún no hay comentarios. Comparte tu página para que tus clientes vean tu trabajo.</p>
    @endforelse
</div>
@endif
@endsection
