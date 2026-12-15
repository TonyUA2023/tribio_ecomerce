<?php

namespace App\Services\Barbershop;

use App\Models\GalleryComment;
use App\Models\GalleryItem;
use App\Models\GalleryLike;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Nuestro trabajo" as a feed: the photos and reels of a barbershop, each with the service it shows,
 * its likes and its comments. Likes and comments need a Tribio Pass session; reading them does not.
 */
class WorkFeed
{
    public const COMMENTS_PAGE = 50;

    /**
     * What the page needs for each item, in the panel's order.
     *
     * @param  Collection<int, GalleryItem>  $items
     */
    public function publicItems(Store $store, Collection $items, ?User $viewer): array
    {
        $ready = BarbershopSchema::feedReady();
        $services = $ready
            ? $store->barberServices()->active()->whereIn('id', $items->pluck('barber_service_id')->filter()->unique())->get()->keyBy('id')
            : collect();
        $liked = $ready && $viewer
            ? GalleryLike::where('user_id', $viewer->id)->whereIn('gallery_item_id', $items->pluck('id'))->pluck('gallery_item_id')->flip()
            : collect();

        return $items->values()->map(function (GalleryItem $item) use ($services, $liked, $store) {
            $service = $item->barber_service_id ? $services->get($item->barber_service_id) : null;

            return [
                'id'       => $item->id,
                'video'    => $item->isVideo(),
                'src'      => $item->image_url,
                'poster'   => $item->isVideo() ? $item->poster_url : $item->image_url,
                'title'    => $item->title,
                'alt'      => $item->title ?: ($service ? $service->name . ' en ' . $store->name : 'Trabajo de ' . $store->name),
                'duration' => $item->durationLabel(),
                'service'  => $service ? ['id' => $service->id, 'name' => $service->name, 'price' => (float) $service->price] : null,
                'likes'    => (int) ($item->likes_count ?? 0),
                'comments' => (int) ($item->comments_count ?? 0),
                'liked'    => $liked->has($item->id),
            ];
        })->all();
    }

    /** Likes or unlikes; returns the new state and the real count. */
    public function toggleLike(GalleryItem $item, User $user): array
    {
        return DB::transaction(function () use ($item, $user) {
            $existing = GalleryLike::where('gallery_item_id', $item->id)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($existing) {
                $existing->delete();
            } else {
                GalleryLike::insertOrIgnore(['gallery_item_id' => $item->id, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            $count = GalleryLike::where('gallery_item_id', $item->id)->count();
            GalleryItem::whereKey($item->id)->update(['likes_count' => $count]);

            return ['liked' => !$existing, 'likes' => $count];
        });
    }

    /** Newest first, as on TikTok. */
    public function comments(GalleryItem $item, ?User $viewer): array
    {
        return $item->comments()->visible()->with('user:id,name,avatar')->latest()->latest('id')->limit(self::COMMENTS_PAGE)->get()
            ->map(fn (GalleryComment $c) => $this->present($c, $viewer))->all();
    }

    public function addComment(GalleryItem $item, User $user, string $body): GalleryComment
    {
        $comment = $item->comments()->create(['user_id' => $user->id, 'body' => $body]);
        $this->recount($item);

        return $comment->setRelation('user', $user);
    }

    public function deleteComment(GalleryComment $comment): void
    {
        $item = $comment->item;
        $comment->delete();
        $this->recount($item);
    }

    /** The business hides a comment from its page (or shows it again). */
    public function setHidden(GalleryComment $comment, bool $hidden): void
    {
        $comment->update(['hidden_at' => $hidden ? now() : null]);
        $this->recount($comment->item);
    }

    public function present(GalleryComment $c, ?User $viewer): array
    {
        return [
            'id'     => $c->id,
            'name'   => GalleryComment::publicName($c->user?->name),
            'avatar' => $c->user?->avatar,
            'body'   => $c->body,
            'ago'    => $c->created_at && $c->created_at->gt(now()->subMinute()) ? 'ahora' : $c->created_at?->locale('es')->diffForHumans(short: true),
            'mine'   => $viewer !== null && $viewer->id === $c->user_id,
        ];
    }

    public function recount(GalleryItem $item): int
    {
        $count = $item->comments()->visible()->count();
        GalleryItem::whereKey($item->id)->update(['comments_count' => $count]);

        return $count;
    }
}
