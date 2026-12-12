<?php

namespace App\Services\Media;

/**
 * Reads a video's length and size on the server (pure PHP, no ffmpeg needed), so the
 * 5-minute reel limit holds even if someone skips the browser checks.
 */
class VideoProbe
{
    /** @return array{duration: ?float, width: ?int, height: ?int} */
    public static function inspect(string $path): array
    {
        $info = (new \getID3())->analyze($path);
        $video = $info['video'] ?? [];

        return [
            'duration' => isset($info['playtime_seconds']) ? (float) $info['playtime_seconds'] : null,
            'width'    => isset($video['resolution_x']) ? (int) $video['resolution_x'] : null,
            'height'   => isset($video['resolution_y']) ? (int) $video['resolution_y'] : null,
        ];
    }
}
