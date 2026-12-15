<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\GalleryComment;
use App\Models\GalleryItem;
use App\Services\Barbershop\BarbershopSchema;
use App\Services\Barbershop\WorkFeed;
use App\Services\Media\ImageOptimizer;
use App\Services\Media\VideoProbe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class GalleryController extends Controller
{
    private function getStore() { return Auth::user()->currentStore(); }

    public function index()
    {
        $store = $this->getStore();
        $items = $store->galleryItems;
        $feed = $store->isBarbershop() && BarbershopSchema::feedReady();
        $services = $feed ? $store->barberServices()->get(['id', 'name', 'is_active']) : collect();
        $comments = $feed
            ? GalleryComment::whereIn('gallery_item_id', $items->pluck('id'))->with(['user:id,name', 'item:id,title,image_path,poster_path,media_type'])
                ->latest()->limit(40)->get()
            : collect();

        return view('dashboard.gallery.index', compact('store', 'items', 'feed', 'services', 'comments'));
    }

    /** Barbershops: the title and the service a photo or reel shows ("Reservar este corte" on the page). */
    public function update(Request $request, GalleryItem $item)
    {
        $store = $this->getStore();
        abort_if($item->store_id !== $store->id, 403);
        abort_unless($store->isBarbershop() && BarbershopSchema::feedReady(), 404);
        $data = $request->validate([
            'title'             => 'nullable|string|max:80',
            'barber_service_id' => ['nullable', 'integer', Rule::exists('barber_services', 'id')->where('store_id', $store->id)],
        ]);

        $item->update([
            'title'             => $request->has('title') ? (trim((string) $data['title']) ?: null) : $item->title,
            'barber_service_id' => $data['barber_service_id'] ?? null,
        ]);
        $message = $item->barber_service_id
            ? 'Listo: en tu página este trabajo muestra «Reservar este corte».'
            : 'Listo: este trabajo ya no está vinculado a un servicio.';

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('success', $message);
    }

    /** Hides a customer's comment from the page (or shows it again). */
    public function moderateComment(Request $request, GalleryComment $comment, WorkFeed $feed)
    {
        $store = $this->getStore();
        abort_if($comment->item?->store_id !== $store->id, 403);
        $hide = !$request->has('hidden') || $request->boolean('hidden');
        $feed->setHidden($comment, $hide);

        return back()->with('success', $hide ? 'Comentario ocultado: ya no se ve en tu página.' : 'Comentario visible otra vez.');
    }

    public function store(Request $request)
    {
        $request->validate([
            'images'    => 'required|array|min:1',
            'images.*'  => 'image|mimes:png,jpg,jpeg,webp|max:5120',
            'type'      => 'nullable|string|in:photo,banner,hero',
        ]);

        $store = $this->getStore();
        $lastOrder = $store->galleryItems()->max('sort_order') ?? -1;

        foreach ($request->file('images') as $i => $file) {
            $path = ImageOptimizer::store($file, "stores/{$store->id}/gallery");
            $store->galleryItems()->create([
                'image_path'  => $path,
                'type'        => $request->type ?? 'photo',
                'sort_order'  => $lastOrder + $i + 1,
                'is_active'   => true,
            ]);
        }

        return back()->with('success', count($request->file('images')) . ' imágenes subidas correctamente.');
    }

    /**
     * Barbershops: reels of their work. The browser cuts them to 5 minutes, shrinks them to 720p
     * and sends a cover image (resources/js/reel-uploader.js); here the same limits are enforced
     * for anything that arrives without that preparation.
     */
    public function storeVideo(Request $request)
    {
        $store = $this->getStore();
        abort_unless($store->isBarbershop(), 404);
        $maxKb = GalleryItem::REEL_MAX_MB * 1024;
        $request->validate([
            'video'  => "required|file|mimetypes:video/mp4,video/webm,video/quicktime|max:{$maxKb}",
            'poster' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'title'  => 'nullable|string|max:80',
            'barber_service_id' => ['nullable', 'integer', Rule::exists('barber_services', 'id')->where('store_id', $store->id)],
        ], [
            'video.max'       => 'El video pesa más de ' . GalleryItem::REEL_MAX_MB . ' MB. Recórtalo o súbelo desde el panel para que lo aligeremos.',
            'video.mimetypes' => 'Sube un video MP4, WEBM o MOV.',
            'video.uploaded'  => 'El video pesa demasiado para subirlo. Recórtalo a un reel de hasta 5 minutos.',
        ]);

        $video = $request->file('video');
        $seconds = VideoProbe::inspect($video->getRealPath())['duration'];
        if ($seconds !== null && $seconds > GalleryItem::REEL_MAX_SECONDS + 1) {
            $message = 'Tu video dura ' . GalleryItem::clock($seconds) . '. Los reels pueden durar hasta 5 minutos: elige la parte que quieres mostrar.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'errors' => ['video' => [$message]]], 422);
            }
            return back()->withErrors(['video' => $message])->withInput();
        }

        $dir = "stores/{$store->id}/gallery";
        $item = $store->galleryItems()->create([
            'image_path'  => $video->store($dir, 'public'),
            'poster_path' => $request->hasFile('poster') ? ImageOptimizer::store($request->file('poster'), $dir, maxSide: 720) : null,
            'title'       => $request->input('title'),
            'type'        => 'photo',
            'media_type'  => 'video',
            ...(BarbershopSchema::feedReady() ? ['barber_service_id' => $request->integer('barber_service_id') ?: null] : []),
            'duration'    => $seconds !== null ? (int) round($seconds) : null,
            'size_kb'     => (int) ceil($video->getSize() / 1024),
            'sort_order'  => ($store->galleryItems()->max('sort_order') ?? -1) + 1,
            'is_active'   => true,
        ]);

        $message = 'Reel subido. Ya aparece en tu página.';
        if ($request->expectsJson()) {
            if ($request->hasSession()) {
                session()->flash('success', $message);   // shown after the uploader reloads the page
            }
            return response()->json(['message' => $message, 'id' => $item->id, 'redirect' => route('dashboard.galeria.index'),
                'item' => new \App\Http\Resources\Mobile\GalleryItemResource($item)], 201);
        }

        return back()->with('success', $message);
    }

    public function destroy(GalleryItem $item)
    {
        $store = $this->getStore();
        abort_if($item->store_id !== $store->id, 403);

        Storage::disk('public')->delete(array_filter([$item->image_path, $item->poster_path]));
        $item->delete();

        return back()->with('success', $item->isVideo() ? 'Reel eliminado.' : 'Imagen eliminada.');
    }

    public function reorder(Request $request)
    {
        $store = $this->getStore();
        foreach ($request->order as $index => $id) {
            $store->galleryItems()->where('id', $id)->update(['sort_order' => $index]);
        }
        return response()->json(['success' => true]);
    }

    public function toggleHero(GalleryItem $item)
    {
        $store = $this->getStore();
        abort_if($item->store_id !== $store->id, 403);

        abort_if($item->isVideo(), 422);
        $isNowHero = $item->type !== 'hero';
        $item->update(['type' => $isNowHero ? 'hero' : 'photo']);

        return back()->with('success', $isNowHero
            ? 'Imagen agregada al carrusel principal (Hero).'
            : 'Imagen quitada del carrusel principal (Hero).');
    }
}
