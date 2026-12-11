<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use App\Services\LogoPaletteService;
use App\Support\BusinessProfile;
use Illuminate\Validation\Rule;

class StoreSettingsController extends Controller
{
    private function getStore()
    {
        return Auth::user()->currentStore();
    }

    /** Datos del negocio: only the basics (name, link, rubro, tagline, description) plus logo and cover. */
    public function edit()
    {
        $store = $this->getStore();
        return view('dashboard.store.edit', compact('store'));
    }

    /**
     * Saves only the basic data. Each settings page saves only its own fields, so saving one
     * page never wipes what was set on another (contact, shipping or advanced options).
     */
    public function update(Request $request)
    {
        $store = $this->getStore();

        $request->validate([
            'name'        => 'required|string|max:255',
            'slug'        => 'nullable|string|max:150|alpha_dash|unique:stores,slug,' . $store->id,
            'tagline'     => 'nullable|string|max:150',
            'description' => 'nullable|string|max:1000',
            'category'    => ['required', 'string', Rule::in(BusinessProfile::keys())],
        ]);

        $data = $request->only(['name', 'tagline', 'description', 'category']);

        if ($request->filled('slug')) {
            $data['slug'] = \Illuminate\Support\Str::slug($request->slug);
        } elseif ($request->name !== $store->name) {
            $slug = \Illuminate\Support\Str::slug($request->name);
            $originalSlug = $slug;
            $counter = 1;
            while (\App\Models\Store::where('slug', $slug)->where('id', '!=', $store->id)->exists()) {
                $slug = $originalSlug . '-' . $counter;
                $counter++;
            }
            $data['slug'] = $slug;
        }

        $store->update($data);

        return back()->with('success', 'Datos del negocio guardados.');
    }

    /** Contacto y redes: how customers reach the business. */
    public function contact()
    {
        return view('dashboard.store.contact', ['store' => $this->getStore()]);
    }

    public function updateContact(Request $request)
    {
        $store = $this->getStore();

        // People paste "instagram.com/x" or "@x": turn them into full links instead of rejecting them.
        $request->merge([
            'facebook_url'  => $this->socialUrl($request->input('facebook_url'), 'https://facebook.com/'),
            'instagram_url' => $this->socialUrl($request->input('instagram_url'), 'https://instagram.com/'),
            'tiktok_url'    => $this->socialUrl($request->input('tiktok_url'), 'https://tiktok.com/@'),
            'whatsapp_phone' => $request->filled('whatsapp_phone') ? preg_replace('/\D+/', '', $request->input('whatsapp_phone')) : null,
        ]);

        $data = $request->validate([
            'whatsapp_phone' => 'nullable|string|min:8|max:20',
            'contact_phone'  => 'nullable|string|max:20',
            'contact_email'  => 'nullable|email|max:255',
            'address'        => 'nullable|string|max:255',
            'city'           => 'nullable|string|max:100',
            'facebook_url'   => 'nullable|url|max:255',
            'instagram_url'  => 'nullable|url|max:255',
            'tiktok_url'     => 'nullable|url|max:255',
        ], [
            'whatsapp_phone.min' => 'Escribe el WhatsApp con código de país, por ejemplo 51987654321.',
        ]);

        $store->update($data);

        return back()->with('success', 'Contacto y redes guardados.');
    }

    /** Dominio propio and the options few stores need. */
    public function advanced()
    {
        $store = $this->getStore();
        return view('dashboard.store.advanced', [
            'store' => $store,
            'sections' => $this->advancedSections($store),
        ]);
    }

    public function updateAdvanced(Request $request)
    {
        $store = $this->getStore();
        $sections = $this->advancedSections($store);

        if ($request->filled('custom_domain')) {
            $domain = preg_replace('#^https?://#i', '', $request->input('custom_domain'));
            $request->merge(['custom_domain' => strtolower(trim(explode('/', $domain)[0]))]);
        }

        $request->validate([
            'custom_domain' => [
                'nullable', 'string', 'max:255',
                'unique:stores,custom_domain,' . $store->id,
                'regex:/^[a-zA-Z0-9][-a-zA-Z0-9]{0,62}(\.[a-zA-Z0-9][-a-zA-Z0-9]{0,62})+(:[0-9]{1,5})?$/',
            ],
            'build_mode'      => 'nullable|string|in:builder,custom_code',
            'deposit_percent' => 'nullable|integer|min:1|max:100',
            'hero_title'      => 'nullable|string|max:100',
            'hero_subtitle'   => 'nullable|string|max:200',
            'hero_badge'      => 'nullable|string|max:50',
            'distributors'    => 'nullable|array',
        ], [
            'custom_domain.regex'  => 'El formato del dominio no es válido. Debe ser similar a "mitienda.com" (sin http:// ni / al final).',
            'custom_domain.unique' => 'Este dominio ya está configurado en otra tienda.',
        ]);

        $data = ['custom_domain' => $request->input('custom_domain') ?: null];
        if ($sections['language']) {
            $data['is_multilanguage_enabled'] = $request->boolean('is_multilanguage_enabled');
        }
        if ($sections['madeToOrder']) {
            $data['made_to_order_enabled'] = $request->boolean('made_to_order_enabled');
            if ($request->filled('deposit_percent')) {
                $data['deposit_percent'] = (int) $request->input('deposit_percent');
            }
        }
        if ($sections['hero']) {
            $data += $request->only(['hero_title', 'hero_subtitle', 'hero_badge']);
        }
        if ($sections['distributors']) {
            $data['distributors'] = $request->input('distributors', []);
        }
        if ($sections['buildMode'] && $request->filled('build_mode')) {
            $data['build_mode'] = $request->input('build_mode');
        }

        $store->update($data);

        return back()->with('success', 'Opciones avanzadas guardadas.');
    }

    /** Which advanced options apply to this store: the rest are not shown, nor touched on save. */
    private function advancedSections($store): array
    {
        $barbershop = $store->isBarbershop();
        $customizable = app(\App\Services\Storefront\TemplateRegistry::class)->isCustomizable($store->template_name)
            && !$store->template_locked;

        return [
            'language'     => !$barbershop,
            'madeToOrder'  => !$barbershop,
            // Customizable templates edit their hero copy in Plantillas, with a preview.
            'hero'         => !$barbershop && !$customizable,
            'heroInTemplates' => !$barbershop && $customizable,
            // Only the templates that show a distributor network (or a store that already has one).
            'distributors' => !$barbershop && ($store->template_name === 'industrial-light'
                || $store->build_mode === 'custom_code' || !empty($store->distributors)),
            // A developer setting: only the platform admin, or a store already on custom code, sees it.
            'buildMode'    => (bool) (Auth::user()?->isSuperAdmin() || $store->build_mode === 'custom_code'),
        ];
    }

    private function socialUrl(?string $value, string $base): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, '@')) {
            return $base . ltrim(substr($value, 1), '/');
        }
        if (!preg_match('#^https?://#i', $value)) {
            return preg_match('#^[\w.-]+\.[a-z]{2,}(/|$)#i', $value) ? 'https://' . $value : $base . $value;
        }

        return $value;
    }

    public function uploadLogo(Request $request, LogoPaletteService $paletteService)
    {
        $request->validate([
            'logo' => 'required|image|mimes:png,jpg,jpeg,webp|max:2048',
        ]);

        $store = $this->getStore();
        $previousPath = $store->logo_path;
        $palette = $paletteService->extract($request->file('logo')->getRealPath());
        $path = $request->file('logo')->store('logos', 'public');
        $store->update(['logo_path' => $path]);

        if ($palette) {
            $this->applyLogoPalette($store, $palette, $paletteService);
        } else {
            $store->update(['logo_palette' => null]);
        }

        if ($previousPath) {
            Storage::disk('public')->delete($previousPath);
        }

        return back()->with('success', $palette
            ? 'Logo guardado. Preparamos una paleta para tu hero; revísala y publica los cambios desde el constructor.'
            : 'Logo guardado. No pudimos identificar colores visibles; puedes configurar el hero manualmente.');
    }

    public function refreshLogoPalette(LogoPaletteService $paletteService)
    {
        $store = $this->getStore();
        if (!$store->logo_path || !Storage::disk('public')->exists($store->logo_path)) {
            return back()->withErrors(['logo' => 'Sube primero un logo para crear la paleta.']);
        }

        $palette = $paletteService->extract(Storage::disk('public')->path($store->logo_path));
        if (!$palette) {
            return back()->withErrors(['logo' => 'No encontramos colores visibles en el logo. Prueba con otra imagen.']);
        }

        $this->applyLogoPalette($store, $palette, $paletteService);

        return back()->with('success', 'Paleta generada desde tu logo. Revisa el hero y publica los cambios cuando esté listo.');
    }

    private function applyLogoPalette(\App\Models\Store $store, array $palette, LogoPaletteService $paletteService): void
    {
        $previousPalette = $store->logo_palette;
        $changes = ['logo_palette' => $palette];
        if (!$previousPalette || strcasecmp($store->accent_color ?? '', $previousPalette['primary']) === 0) {
            $changes['accent_color'] = $palette['primary'];
        }
        if (!$previousPalette || strcasecmp($store->secondary_color ?? '', $previousPalette['secondary']) === 0) {
            $changes['secondary_color'] = $palette['secondary'];
        }
        $store->update($changes);

        foreach ($store->sections()->where('type', 'hero')->get() as $hero) {
            $data = $hero->data ?? [];
            $mode = $data['palette_mode'] ?? null;
            $untouched = ($data['background_color'] ?? '#f3f4f6') === '#f3f4f6'
                && ($data['text_color'] ?? '#111827') === '#111827';
            if ($mode === 'auto' || ($mode === null && $untouched)) {
                $hero->update(['data' => $paletteService->applyToHero($data, $palette)]);
            }
        }
    }

    public function uploadCover(Request $request)
    {
        $request->validate([
            'cover' => 'required|image|mimes:png,jpg,jpeg,webp|max:5120',
        ]);

        $store = $this->getStore();

        if ($store->cover_path) {
            Storage::disk('public')->delete($store->cover_path);
        }

        $path = $request->file('cover')->store('covers', 'public');
        $store->update(['cover_path' => $path]);

        return back()->with('success', 'Portada actualizada correctamente.');
    }
}
