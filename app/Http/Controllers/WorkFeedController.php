<?php

namespace App\Http\Controllers;

use App\Models\GalleryComment;
use App\Models\GalleryItem;
use App\Models\Store;
use App\Services\Barbershop\BarbershopSchema;
use App\Services\Barbershop\WorkFeed;
use App\Services\Storefront\StorefrontStoreResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Likes and comments on a barbershop's photos and reels ("Nuestro trabajo"). Reading is public;
 * liking and commenting need a Tribio Pass session (Google), like booking does.
 */
class WorkFeedController extends Controller
{
    public function __construct(private WorkFeed $feed) {}

    public function like(Request $request, ?string $slug, int $item): JsonResponse
    {
        $work = $this->item($request, $slug, $item);
        if ($denied = $this->guest($request, 'dar me gusta')) {
            return $denied;
        }

        return response()->json($this->feed->toggleLike($work, $request->user()));
    }

    public function comments(Request $request, ?string $slug, int $item): JsonResponse
    {
        $work = $this->item($request, $slug, $item);

        return response()->json([
            'comments' => $this->feed->comments($work, $request->user()),
            'count'    => (int) $work->comments_count,
        ]);
    }

    public function comment(Request $request, ?string $slug, int $item): JsonResponse
    {
        $work = $this->item($request, $slug, $item);
        if ($denied = $this->guest($request, 'comentar')) {
            return $denied;
        }
        $data = $request->validate(
            ['comentario' => 'required|string|max:' . GalleryComment::MAX_LENGTH],
            ['comentario.required' => 'Escribe tu comentario.', 'comentario.max' => 'Tu comentario puede tener hasta ' . GalleryComment::MAX_LENGTH . ' letras.'],
        );
        $body = trim(preg_replace('/\s+/u', ' ', strip_tags($data['comentario'])));
        if ($body === '') {
            return response()->json(['message' => 'Escribe tu comentario.', 'errors' => ['comentario' => ['Escribe tu comentario.']]], 422);
        }

        $comment = $this->feed->addComment($work, $request->user(), $body);

        return response()->json([
            'comment' => $this->feed->present($comment, $request->user()),
            'count'   => (int) $work->fresh()->comments_count,
        ], 201);
    }

    public function destroyComment(Request $request, ?string $slug, int $item, int $comment): JsonResponse
    {
        $work = $this->item($request, $slug, $item);
        $user = $request->user();
        $own = GalleryComment::where('gallery_item_id', $work->id)->whereKey($comment)->firstOrFail();
        abort_unless($user && $own->user_id === $user->id, 403);

        $this->feed->deleteComment($own);

        return response()->json(['count' => (int) $work->fresh()->comments_count]);
    }

    private function item(Request $request, ?string $slug, int $id): GalleryItem
    {
        abort_unless(BarbershopSchema::feedReady(), 404);
        $store = app(StorefrontStoreResolver::class)->resolve($slug ?: (string) $request->route('custom_domain'));
        abort_unless($store instanceof Store && $store->isBarbershop(), 404);

        return $store->galleryItems()->where('is_active', true)->whereKey($id)->firstOrFail();
    }

    private function guest(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($user && $user->canUseCustomerPortal()) {
            return null;
        }

        return response()->json(['message' => "Inicia sesión con tu Tribio Pass para {$action}.", 'code' => 'login'], 401);
    }
}
