<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GalleryItem extends Model
{
    protected $fillable = [
        'store_id', 'image_path', 'title', 'description',
        'link_url', 'type', 'sort_order', 'is_active', 'media_type',
        'poster_path', 'duration', 'size_kb', 'barber_service_id',
    ];

    /** Reels: up to 5 minutes and, once prepared, light enough to load fast on mobile data. */
    public const REEL_MAX_SECONDS = 300;
    public const REEL_MAX_MB = 50;

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function getImageUrlAttribute(): string
    {
        return asset('storage/' . $this->image_path);
    }

    public function getPosterUrlAttribute(): ?string
    {
        return $this->poster_path ? asset('storage/' . $this->poster_path) : null;
    }

    /** "1:05" */
    public static function clock(float|int $seconds): string
    {
        $seconds = (int) round($seconds);

        return intdiv($seconds, 60) . ':' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    public function durationLabel(): ?string
    {
        return $this->duration ? self::clock($this->duration) : null;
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

    /** The service the photo or reel shows: the page offers "Reservar este corte". */
    public function service()
    {
        return $this->belongsTo(BarberService::class, 'barber_service_id');
    }

    public function likes()
    {
        return $this->hasMany(GalleryLike::class);
    }

    public function comments()
    {
        return $this->hasMany(GalleryComment::class);
    }
}
