<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A public comment on a photo or reel. The business can hide it; the author can delete it. */
class GalleryComment extends Model
{
    public const MAX_LENGTH = 300;

    protected $fillable = ['gallery_item_id', 'user_id', 'body', 'hidden_at'];

    protected $casts = ['hidden_at' => 'datetime'];

    public function item()
    {
        return $this->belongsTo(GalleryItem::class, 'gallery_item_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('hidden_at');
    }

    /** "Juan P.": the first name and the initial of the last one, never the full name or the phone. */
    public static function publicName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts) {
            return 'Cliente';
        }
        $first = mb_convert_case(mb_strtolower($parts[0]), MB_CASE_TITLE);

        return isset($parts[1]) ? $first . ' ' . mb_strtoupper(mb_substr($parts[1], 0, 1)) . '.' : $first;
    }
}
