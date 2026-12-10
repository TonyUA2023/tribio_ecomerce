<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\GalleryItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class GalleryController extends Controller
{
    private function getStore() { return Auth::user()->currentStore(); }

    public function index()
    {
        $store = $this->getStore();
        $items = $store->galleryItems;
        return view('dashboard.gallery.index', compact('store', 'items'));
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
            $path = $file->store("stores/{$store->id}/gallery", 'public');
            $store->galleryItems()->create([
                'image_path'  => $path,
                'type'        => $request->type ?? 'photo',
                'sort_order'  => $lastOrder + $i + 1,
                'is_active'   => true,
            ]);
        }

        return back()->with('success', count($request->file('images')) . ' imágenes subidas correctamente.');
    }

    /** Barbershops: short videos of their work (mp4/webm/mov, up to 50 MB). */
    public function storeVideo(Request $request)
    {
        $store = $this->getStore();
        abort_unless($store->isBarbershop(), 404);
        $request->validate([
            'video' => 'required|file|mimetypes:video/mp4,video/webm,video/quicktime|max:51200',
            'title' => 'nullable|string|max:80',
        ], ['video.max' => 'El video puede pesar hasta 50 MB.', 'video.mimetypes' => 'Sube un video MP4, WEBM o MOV.']);

        $store->galleryItems()->create([
            'image_path' => $request->file('video')->store("stores/{$store->id}/gallery", 'public'),
            'title'      => $request->input('title'),
            'type'       => 'photo',
            'media_type' => 'video',
            'sort_order' => ($store->galleryItems()->max('sort_order') ?? -1) + 1,
            'is_active'  => true,
        ]);

        return back()->with('success', 'Video subido. Ya aparece en tu página.');
    }

    public function destroy(GalleryItem $item)
    {
        $store = $this->getStore();
        abort_if($item->store_id !== $store->id, 403);

        Storage::disk('public')->delete($item->image_path);
        $item->delete();

        return back()->with('success', 'Imagen eliminada.');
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
