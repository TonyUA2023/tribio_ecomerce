// Reels for barbershops (Dashboard → Fotos y videos).
//
// The video is prepared on the owner's own phone/computer before it is uploaded, using the
// device's video hardware through WebCodecs (library: Mediabunny):
//   • at most 5 minutes: longer videos are cut to the part the owner picks;
//   • 720p H.264 + AAC MP4 with "fast start", at a bitrate chosen so the reel stays light
//     (≈ 15 MB per minute for short reels, never above ~45 MB);
//   • a cover image, so the public page shows the reel without downloading the video.
// Browsers without WebCodecs upload the original only if it already fits the limits.
// The server re-checks length and size (GalleryController::storeVideo).
import { formatBytes } from './media-compress';

const MB = 1024 * 1024;
const RAW_LIMIT = 2 * 1024 * MB;        // beyond this we don't even try (≈ a 5-min 4K phone video)
const BUDGET_BYTES = 45 * MB;           // target size of a prepared reel
const MIN_SECONDS = 3;
const SHORT_SIDE = 720;                 // 720 × 1280 for a vertical reel
const AUDIO_BITRATE = 96_000;
const MAX_VIDEO_BITRATE = 2_200_000;
const MIN_VIDEO_BITRATE = 700_000;
const STRIP_FRAMES = 10;

const clock = s => { s = Math.max(0, Math.round(s)); return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`; };
const even = n => Math.max(2, Math.round(n / 2) * 2);

export function plan(seconds) {
    const video = Math.round(Math.min(MAX_VIDEO_BITRATE, Math.max(MIN_VIDEO_BITRATE, (BUDGET_BYTES * 8) / Math.max(seconds, 1) - AUDIO_BITRATE)));
    return { video, audio: AUDIO_BITRATE, bytes: Math.round(((video + AUDIO_BITRATE) * seconds) / 8 * 1.03) };
}

function scaled(width, height, shortSide) {
    const scale = Math.min(1, shortSide / Math.min(width, height));
    return { width: even(width * scale), height: even(height * scale) };
}

let mediabunny;
const lib = () => (mediabunny ??= import('mediabunny'));

class ReelUploader {
    constructor(root) {
        this.root = root;
        this.q = sel => root.querySelector(sel);
        this.maxSeconds = Number(root.dataset.maxSeconds) || 300;
        this.maxBytes = (Number(root.dataset.maxMb) || 50) * MB;
        this.input = this.q('[data-reel-input]');
        this.video = this.q('[data-reel-preview]');
        this.startRange = this.q('[data-reel-start]');
        this.endRange = this.q('[data-reel-end]');
        this.bind();
        this.show('pick');
    }

    bind() {
        const choose = () => this.input.click();
        this.root.querySelectorAll('[data-reel-choose]').forEach(b => b.addEventListener('click', choose));
        this.input.addEventListener('change', () => this.input.files[0] && this.open(this.input.files[0]));
        const drop = this.q('[data-reel-pick]');
        drop.addEventListener('dragover', e => { e.preventDefault(); drop.classList.add('is-over'); });
        drop.addEventListener('dragleave', () => drop.classList.remove('is-over'));
        drop.addEventListener('drop', e => {
            e.preventDefault(); drop.classList.remove('is-over');
            const file = [...(e.dataTransfer?.files || [])].find(f => f.type.startsWith('video/'));
            if (file) this.open(file);
        });
        this.startRange.addEventListener('input', () => this.moveThumb('start'));
        this.endRange.addEventListener('input', () => this.moveThumb('end'));
        this.video.addEventListener('timeupdate', () => {
            if (this.video.currentTime >= this.end - 0.05 || this.video.currentTime < this.start - 0.5) this.video.currentTime = this.start;
            this.q('[data-reel-playhead]').style.left = `${(this.video.currentTime / this.duration) * 100}%`;
        });
        this.q('[data-reel-mute]').addEventListener('click', () => {
            this.video.muted = !this.video.muted;
            this.q('[data-reel-mute]').textContent = this.video.muted ? '🔇 Sin sonido' : '🔊 Con sonido';
        });
        this.q('[data-reel-submit]').addEventListener('click', () => this.submit());
        this.q('[data-reel-reset]').addEventListener('click', () => this.reset());
        this.q('[data-reel-cancel]').addEventListener('click', () => this.cancel());
        window.addEventListener('beforeunload', e => { if (this.busy) { e.preventDefault(); e.returnValue = ''; } });
    }

    // ── 1. Elegir ────────────────────────────────────────────────────────────
    async open(file) {
        this.reset(false);
        this.file = file;
        if (file.size > RAW_LIMIT) {
            return this.fail(`Este video pesa ${formatBytes(file.size)}. Elige uno de menos de ${formatBytes(RAW_LIMIT)} (por ejemplo, grábalo en 1080p en vez de 4K).`, true);
        }
        this.show('editor');
        this.say('Leyendo tu video…');
        this.url = URL.createObjectURL(file);
        this.video.src = this.url;

        const meta = await this.readMeta(file);
        if (!meta) return this.fail('No pudimos leer este video. Prueba con un MP4 o MOV grabado con tu celular.', true);
        Object.assign(this, meta);
        this.start = 0;
        this.end = Math.min(this.duration, this.maxSeconds);
        for (const r of [this.startRange, this.endRange]) { r.max = this.duration.toFixed(2); r.step = this.duration > 120 ? '0.5' : '0.1'; }
        this.startRange.value = 0; this.endRange.value = this.end;

        this.q('[data-reel-info]').textContent = `Dura ${clock(this.duration)} · ${formatBytes(file.size)}${this.width ? ` · ${this.width}×${this.height}` : ''}`;
        const long = this.duration > this.maxSeconds + 0.5;
        const warn = this.q('[data-reel-warn]');
        warn.hidden = !long;
        warn.textContent = long ? `Tu video dura ${clock(this.duration)}. Los reels duran hasta ${clock(this.maxSeconds)}: mueve las marcas para elegir la parte que quieres mostrar.` : '';
        this.q('[data-reel-orient]').hidden = !(this.width && this.width > this.height);
        this.say('');
        this.paint();
        this.video.currentTime = 0;
        this.video.play().catch(() => {});
        this.filmstrip().catch(() => {});
    }

    async readMeta(file) {
        try {
            const mb = await lib();
            const input = new mb.Input({ source: new mb.BlobSource(file), formats: mb.ALL_FORMATS });
            const track = await input.getPrimaryVideoTrack();
            if (!track) return null;
            const duration = await input.computeDuration();
            const canDecode = typeof VideoEncoder !== 'undefined' && await track.canDecode();
            let fps = 30;
            try { fps = (await track.computePacketStats(90)).averagePacketRate || 30; } catch { /* keep 30 */ }
            this.mbInput = input; this.track = track;
            return { duration, width: track.displayWidth, height: track.displayHeight, fps, canPrepare: canDecode };
        } catch {
            // Mediabunny can't read it: let the browser try (it may still play it).
            const duration = await new Promise(resolve => {
                if (this.video.readyState >= 1) return resolve(this.video.duration);
                this.video.addEventListener('loadedmetadata', () => resolve(this.video.duration), { once: true });
                this.video.addEventListener('error', () => resolve(null), { once: true });
            });
            return duration && isFinite(duration)
                ? { duration, width: this.video.videoWidth, height: this.video.videoHeight, fps: 30, canPrepare: false }
                : null;
        }
    }

    async filmstrip() {
        if (!this.canPrepare || !this.track) return;
        const mb = await lib();
        const strip = this.q('[data-reel-strip]');
        const h = 56, w = Math.round(h * (this.width / this.height));
        const sink = new mb.CanvasSink(this.track, { width: even(w), height: h, fit: 'cover' });
        const step = this.duration / STRIP_FRAMES;
        const times = Array.from({ length: STRIP_FRAMES }, (_, i) => i * step + step / 2);
        const file = this.file;
        for await (const frame of sink.canvasesAtTimestamps(times)) {
            if (file !== this.file) return;   // another video was chosen meanwhile
            if (!frame) continue;
            const img = document.createElement('img');
            img.alt = ''; img.src = frame.canvas.toDataURL ? frame.canvas.toDataURL('image/jpeg', 0.6) : '';
            strip.append(img);
        }
    }

    // ── 2. Recortar ──────────────────────────────────────────────────────────
    moveThumb(which) {
        let start = Number(this.startRange.value), end = Number(this.endRange.value);
        const min = Math.min(MIN_SECONDS, this.duration);
        if (which === 'start') {
            start = Math.min(start, this.duration - min);
            if (end - start < min) end = start + min;
            if (end - start > this.maxSeconds) end = start + this.maxSeconds;
        } else {
            end = Math.max(end, min);
            if (end - start < min) start = end - min;
            if (end - start > this.maxSeconds) start = end - this.maxSeconds;
        }
        this.start = Math.max(0, start); this.end = Math.min(this.duration, end);
        this.startRange.value = this.start; this.endRange.value = this.end;
        this.video.currentTime = which === 'start' ? this.start : Math.max(this.start, this.end - 1.5);
        this.paint();
    }

    paint() {
        const pct = t => `${(t / this.duration) * 100}%`;
        const sel = this.q('[data-reel-selection]');
        sel.style.left = pct(this.start); sel.style.width = `calc(${pct(this.end)} - ${pct(this.start)})`;
        this.q('[data-reel-start-label]').textContent = clock(this.start);
        this.q('[data-reel-end-label]').textContent = clock(this.end);
        const length = this.end - this.start;
        const estimate = this.willPrepare() ? plan(length).bytes : this.file.size;
        this.q('[data-reel-summary]').innerHTML = `Tu reel: <b>${clock(length)}</b> · ≈ <b>${formatBytes(estimate)}</b>`;
        this.q('[data-reel-mode]').textContent = this.willPrepare()
            ? 'Lo aligeramos aquí mismo antes de subirlo (720p, carga rápida en celulares).'
            : this.canPrepare ? 'Ya es liviano: se sube tal cual, sin perder calidad.'
            : 'Tu navegador no puede aligerar videos: se sube tal cual (máx. 5 min y 50 MB). Desde Chrome o tu celular actualizado lo aligeramos solo.';
        const tooLong = length > this.maxSeconds + 0.5;
        const blocked = tooLong || (!this.canPrepare && (this.trimmed() || this.file.size > this.maxBytes));
        this.q('[data-reel-submit]').disabled = blocked;
        const why = this.q('[data-reel-why]');
        why.hidden = !blocked;
        why.textContent = !blocked ? '' : this.canPrepare ? 'Elige una parte de hasta 5 minutos.'
            : this.file.size > this.maxBytes ? `Pesa ${formatBytes(this.file.size)} y este navegador no puede aligerarlo. Ábrelo desde Chrome o tu celular.`
            : 'Este navegador no puede recortar videos. Ábrelo desde Chrome o tu celular para elegir una parte.';
    }

    trimmed() { return this.start > 0.25 || this.end < this.duration - 0.25; }

    /** Small MP4s that need no cut are uploaded as they are: nothing to gain re-encoding them. */
    willPrepare() {
        if (!this.canPrepare) return false;
        const light = this.file.size <= 20 * MB && this.file.type === 'video/mp4' && Math.max(this.width, this.height) <= 1280;
        return this.trimmed() || !light;
    }

    // ── 3. Preparar y subir ──────────────────────────────────────────────────
    async submit() {
        this.busy = true;
        this.video.pause();
        this.show('working');
        this.q('[data-reel-error]').hidden = true;
        try {
            let blob = this.file, name = this.file.name;
            if (this.willPrepare()) {
                this.progress(0, 'Preparando tu reel…');
                blob = await this.transcode();
                if (!blob) return;   // canceled
                if (blob !== this.file) name = (this.file.name.replace(/\.[^.]+$/, '') || 'reel') + '.mp4';
            }
            if (blob.size > this.maxBytes) {
                throw new Error(`El reel quedó en ${formatBytes(blob.size)} y el máximo es ${formatBytes(this.maxBytes)}. Elige una parte más corta.`);
            }
            this.progress(0, 'Creando la portada…');
            const poster = await this.poster(blob).catch(() => null);
            await this.upload(blob, name, poster);
        } catch (e) {
            this.busy = false;
            this.show('editor');
            this.fail(e?.message || 'No se pudo subir el reel. Inténtalo otra vez.');
        }
    }

    async transcode() {
        const mb = await lib();
        const length = this.end - this.start;
        const rates = plan(length);
        const size = scaled(this.width, this.height, SHORT_SIDE);
        if (!(await mb.canEncodeVideo('avc', { ...size, bitrate: rates.video }))) {
            this.canPrepare = false;
            if (this.trimmed() || this.file.size > this.maxBytes) throw new Error('Este navegador no puede aligerar videos. Ábrelo desde Chrome o tu celular.');
            return this.file;
        }
        const audioCodec = await mb.getFirstEncodableAudioCodec(['aac', 'opus'], { bitrate: rates.audio });
        const output = new mb.Output({ format: new mb.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new mb.BufferTarget() });
        this.conversion = await mb.Conversion.init({
            input: this.mbInput,
            output,
            tracks: 'primary',
            trim: { start: this.start, end: this.end },
            video: {
                codec: 'avc', ...size, fit: 'fill', forceTranscode: true, keyFrameInterval: 2,
                quality: new mb.Quality({ bitrate: rates.video }),
                ...(this.fps > 32 ? { frameRate: 30 } : {}),
            },
            audio: audioCodec ? { codec: audioCodec, quality: new mb.Quality({ bitrate: rates.audio }) } : { discard: true },
            showWarnings: false,
        });
        if (!this.conversion.isValid) throw new Error('No pudimos preparar este video en tu navegador. Prueba desde Chrome o con otro video.');
        this.conversion.onProgress = p => this.progress(p, 'Preparando tu reel…');
        try {
            await this.conversion.execute();
        } catch (e) {
            if (e instanceof mb.ConversionCanceledError) return null;
            throw new Error('No pudimos preparar este video. Prueba con otro o desde Chrome.');
        } finally { this.conversion = null; }

        return new Blob([output.target.buffer], { type: 'video/mp4' });
    }

    /** A cover frame from the reel (a quarter in, at most 1 s), as a small WebP/JPEG. */
    async poster(blob) {
        const mb = await lib();
        const prepared = blob !== this.file;
        const input = prepared ? new mb.Input({ source: new mb.BlobSource(blob), formats: mb.ALL_FORMATS }) : this.mbInput;
        const track = input ? await input.getPrimaryVideoTrack() : null;
        const at = prepared ? Math.min(1, (this.end - this.start) / 4) : this.start + Math.min(1, (this.end - this.start) / 4);
        let canvas = null;
        if (track && await track.canDecode()) {
            const size = scaled(track.displayWidth, track.displayHeight, 540);
            canvas = (await new mb.CanvasSink(track, { ...size, fit: 'fill' }).getCanvas(at))?.canvas ?? null;
        }
        if (!canvas) canvas = await this.frameFromPreview(at);
        if (!canvas) return null;
        const toBlob = (type, q) => canvas.convertToBlob ? canvas.convertToBlob({ type, quality: q }) : new Promise(r => canvas.toBlob(r, type, q));
        const out = await toBlob('image/webp', 0.8);
        return out && out.type === 'image/webp' ? out : await toBlob('image/jpeg', 0.82);
    }

    async frameFromPreview(at) {
        const v = this.video;
        if (!v.videoWidth) return null;
        await new Promise(resolve => { v.addEventListener('seeked', resolve, { once: true }); v.currentTime = at; setTimeout(resolve, 1500); });
        const size = scaled(v.videoWidth, v.videoHeight, 540);
        const c = document.createElement('canvas'); c.width = size.width; c.height = size.height;
        c.getContext('2d').drawImage(v, 0, 0, size.width, size.height);
        return c;
    }

    upload(blob, name, poster) {
        return new Promise((resolve, reject) => {
            const data = new FormData();
            data.append('video', blob, name);
            if (poster) data.append('poster', poster, poster.type === 'image/webp' ? 'portada.webp' : 'portada.jpg');
            const title = this.q('[data-reel-title]').value.trim();
            if (title) data.append('title', title);
            const service = this.q('[data-reel-service]')?.value;
            if (service) data.append('barber_service_id', service);
            const xhr = new XMLHttpRequest();
            this.xhr = xhr;
            xhr.open('POST', this.root.dataset.action);
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]')?.content || '');
            xhr.upload.onprogress = e => e.lengthComputable && this.progress(e.loaded / e.total, `Subiendo ${formatBytes(e.loaded)} de ${formatBytes(e.total)}…`);
            xhr.onload = () => {
                this.xhr = null;
                let body = {};
                try { body = JSON.parse(xhr.responseText || '{}'); } catch { /* not JSON */ }
                if (xhr.status >= 200 && xhr.status < 300) {
                    this.busy = false;
                    this.progress(1, '¡Listo! Tu reel ya está en tu página.');
                    window.location.assign(body.redirect || window.location.href);
                    return resolve();
                }
                const first = body.errors ? Object.values(body.errors)[0]?.[0] : null;
                reject(new Error(xhr.status === 413 ? 'El video pesa demasiado para subirlo. Elige una parte más corta.' : first || body.message || 'No se pudo subir el reel. Inténtalo otra vez.'));
            };
            xhr.onerror = () => { this.xhr = null; reject(new Error('Se cortó la conexión. Revisa tu internet e inténtalo otra vez.')); };
            xhr.onabort = () => { this.xhr = null; reject(new Error('Subida cancelada.')); };
            xhr.send(data);
        });
    }

    cancel() {
        this.conversion?.cancel();
        this.xhr?.abort();
        this.busy = false;
        this.show('editor');
        this.video.play().catch(() => {});
    }

    // ── UI helpers ───────────────────────────────────────────────────────────
    show(state) {
        this.root.dataset.state = state;
        this.root.querySelectorAll('[data-reel-show]').forEach(el => { el.hidden = !el.dataset.reelShow.split(' ').includes(state); });
    }
    say(text) { this.q('[data-reel-status]').textContent = text; }
    progress(fraction, label) {
        const pct = Math.round(Math.min(1, Math.max(0, fraction)) * 100);
        this.q('[data-reel-bar]').style.width = `${pct}%`;
        this.q('[data-reel-stage]').textContent = `${label} ${pct ? pct + '%' : ''}`.trim();
    }
    fail(message, backToPick = false) {
        if (backToPick) this.show('pick');
        const box = this.q('[data-reel-error]');
        box.textContent = message; box.hidden = false;
        this.say('');
    }
    reset(toPick = true) {
        this.conversion?.cancel();
        if (this.url) URL.revokeObjectURL(this.url);
        this.url = null; this.file = null; this.mbInput = null; this.track = null; this.busy = false;
        this.video.removeAttribute('src'); this.video.load();
        this.q('[data-reel-strip]').replaceChildren();
        this.q('[data-reel-error]').hidden = true;
        this.input.value = '';
        if (toPick) this.show('pick');
    }
}

export function initReelUploaders(root = document) {
    root.querySelectorAll('[data-reel-uploader]').forEach(el => { if (!el.reel) el.reel = new ReelUploader(el); });
}

initReelUploaders();
