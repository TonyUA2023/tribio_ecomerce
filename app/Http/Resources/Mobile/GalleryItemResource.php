<?php

namespace App\Http\Resources\Mobile;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GalleryItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'image_url'  => $this->image_url,
            'type'       => $this->type,
            'is_hero'    => $this->type === 'hero',
            'sort_order' => (int) $this->sort_order,
            'is_active'  => (bool) $this->is_active,
            'media_type' => $this->media_type ?? 'image',
            'is_video'   => $this->isVideo(),
            'video_url'  => $this->isVideo() ? $this->image_url : null,
            'poster_url' => $this->poster_url,
            'duration'   => $this->duration !== null ? (int) $this->duration : null,
            'size_kb'    => $this->size_kb !== null ? (int) $this->size_kb : null,
            'title'      => $this->title,
            'barber_service_id' => $this->barber_service_id !== null ? (int) $this->barber_service_id : null,
            'likes'      => (int) ($this->likes_count ?? 0),
            'comments'   => (int) ($this->comments_count ?? 0),
        ];
    }
}
