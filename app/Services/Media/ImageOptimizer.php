<?php

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores an uploaded photo the light way: at most MAX_SIDE pixels on its longest side and
 * re-encoded as WebP (≈ 5–10× lighter than a phone photo). The browser already does this
 * before uploading (resources/js/media-compress.js); this is the safety net for old browsers
 * and the mobile app.
 *
 * It never makes things worse: GIFs (may be animated), images it can't read, and files that
 * would not get lighter are stored exactly as uploaded.
 */
class ImageOptimizer
{
    public const MAX_SIDE = 1920;
    public const QUALITY = 82;
    /** Below this, an image that already fits is left as is: re-encoding it would gain nothing. */
    private const SMALL_BYTES = 350 * 1024;
    /** A WebP that already fits and weighs less than this was prepared by the browser: keep it. */
    private const PREPARED_BYTES = 1536 * 1024;

    public static function store(UploadedFile $file, string $dir, string $disk = 'public', int $maxSide = self::MAX_SIDE): string
    {
        $optimized = self::encode($file->getRealPath(), $maxSide, $file->getSize());
        if ($optimized === null) {
            return $file->store($dir, $disk);
        }

        $path = trim($dir, '/') . '/' . Str::random(40) . '.webp';
        Storage::disk($disk)->put($path, $optimized);

        return $path;
    }

    /** WebP bytes, or null when the original should be kept. */
    public static function encode(string $path, int $maxSide = self::MAX_SIDE, ?int $originalBytes = null): ?string
    {
        if (! function_exists('imagewebp') || ! is_file($path)) return null;
        $info = @getimagesize($path);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return null;

        [$width, $height] = $info;
        $originalBytes ??= filesize($path);
        $turn = $info[2] === IMAGETYPE_JPEG ? self::orientation($path) : 1;
        $fits = max($width, $height) <= $maxSide && $turn === 1;
        // Already small, or a WebP the browser already prepared: re-encoding would only lose quality.
        if ($fits && ($originalBytes <= self::SMALL_BYTES || ($info[2] === IMAGETYPE_WEBP && $originalBytes <= self::PREPARED_BYTES))) return null;
        // Guard memory: a decoded image costs ~5 bytes per pixel.
        if ($width * $height > 50_000_000) return null;

        $image = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG  => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
        };
        if (! $image) return null;

        // Phones save photos sideways plus an EXIF "rotate me" tag; WebP drops the tag, so turn the pixels.
        $image = match ($turn) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };
        $width = imagesx($image); $height = imagesy($image);

        $scale = min(1, $maxSide / max($width, $height));
        if ($scale < 1) {
            $resized = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC);
            imagedestroy($image);
            if (! $resized) return null;
            $image = $resized;
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        $ok = imagewebp($image, null, self::QUALITY);
        $bytes = ob_get_clean();
        imagedestroy($image);

        if (! $ok || ! $bytes) return null;
        // Only keep it when it is really lighter (or when it had to be turned upright).
        return (strlen($bytes) < $originalBytes || $turn !== 1) ? $bytes : null;
    }

    private static function orientation(string $path): int
    {
        if (! function_exists('exif_read_data')) return 1;
        $exif = @exif_read_data($path);

        return (int) ($exif['Orientation'] ?? 1);
    }
}
