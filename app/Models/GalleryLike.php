<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A customer's "me gusta" on a photo or reel of a business (one per account and item). */
class GalleryLike extends Model
{
    protected $fillable = ['gallery_item_id', 'user_id'];

    public function item()
    {
        return $this->belongsTo(GalleryItem::class, 'gallery_item_id');
    }
}
