<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GalleryItem extends Model
{
    protected $fillable = [
        'store_id', 'image_path', 'title', 'description',
        'link_url', 'type', 'sort_order', 'is_active', 'media_type',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function getImageUrlAttribute(): string
    {
        return asset('storage/' . $this->image_path);
    }

    /** Short videos of the work (barbershops); everything else is a photo. */
    public function isVideo(): bool
    {
        return ($this->attributes['media_type'] ?? 'image') === 'video';
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
