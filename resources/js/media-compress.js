// Shrinks photos in the browser before they are uploaded: a 6–12 MB phone photo becomes a
// ~300–600 KB WebP that looks the same on screen. Saves the owner's mobile data, upload time
// and server space. The server re-checks (App\Services\Media\ImageOptimizer).

export const PHOTO_MAX_SIDE = 1920;
const QUALITY = 0.82;
const SKIP_TYPES = ['image/gif', 'image/svg+xml'];   // animated / vector: keep as they are

let webpSupport;
function canEncodeWebp() {
    if (webpSupport === undefined) {
        try {
            const c = document.createElement('canvas'); c.width = c.height = 1;
            webpSupport = c.toDataURL('image/webp').startsWith('data:image/webp');
        } catch { webpSupport = false; }
    }
    return webpSupport;
}

function toBlob(canvas, type, quality) {
    return new Promise(resolve => canvas.toBlob(resolve, type, quality));
}

/**
 * Returns a lighter copy of the photo, or the original when it can't be made lighter
 * (or the browser can't decode it). Never throws.
 */
export async function compressImage(file, { maxSide = PHOTO_MAX_SIDE, quality = QUALITY } = {}) {
    if (!file?.type?.startsWith('image/') || SKIP_TYPES.includes(file.type) || typeof createImageBitmap !== 'function') return file;
    let bitmap;
    try {
        // 'from-image' turns sideways phone photos upright (EXIF), so the copy needs no tag.
        bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch { return file; }

    const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
    const width = Math.max(1, Math.round(bitmap.width * scale));
    const height = Math.max(1, Math.round(bitmap.height * scale));
    const canvas = document.createElement('canvas');
    canvas.width = width; canvas.height = height;
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(bitmap, 0, 0, width, height);
    bitmap.close?.();

    const webp = canEncodeWebp();
    // JPEG has no transparency: only fall back to it for photos that were JPEG already.
    if (!webp && file.type !== 'image/jpeg') return scale < 1 ? await sameTypeCopy(canvas, file) : file;
    const type = webp ? 'image/webp' : 'image/jpeg';
    const blob = await toBlob(canvas, type, quality);
    if (!blob || (blob.size >= file.size && scale === 1)) return file;

    const base = file.name.replace(/\.[^.]+$/, '') || 'foto';
    return new File([blob], `${base}.${webp ? 'webp' : 'jpg'}`, { type, lastModified: Date.now() });
}

async function sameTypeCopy(canvas, file) {
    const blob = await toBlob(canvas, file.type, QUALITY);
    return blob && blob.size < file.size ? new File([blob], file.name, { type: file.type, lastModified: Date.now() }) : file;
}

export function formatBytes(bytes) {
    if (bytes >= 1024 * 1024 * 1024) return `${(bytes / 1024 / 1024 / 1024).toFixed(1)} GB`;
    if (bytes >= 1024 * 1024) return `${(bytes / 1024 / 1024).toFixed(bytes >= 10 * 1024 * 1024 ? 0 : 1)} MB`;
    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}
