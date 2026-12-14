<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Store extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'flow_enabled', 'flow_api_key', 'flow_secret_key', 'flow_mode', 'flow_currency',
        'user_id', 'name', 'slug', 'description', 'tagline', 'category',
        'logo_path', 'cover_path', 'favicon_path',
        'template_name', 'build_mode', 'accent_color', 'secondary_color', 'text_color', 'bg_color', 'logo_palette',
        'hero_carousel', 'hero_style', 'custom_css_vars', 'template_settings', 'distributors',
        'whatsapp_phone', 'phone', 'email', 'address', 'city', 'country',
        'facebook_url', 'instagram_url', 'tiktok_url', 'website_url', 'custom_domain',
        'status', 'plan', 'plan_expires_at', 'is_featured',
        'meta_title', 'meta_description',
        'total_views', 'total_orders', 'total_revenue',
        'manual_payments', 'delivery_coverage', 'exchange_hours',
        'checkout_mode', 'payment_gateway', 'gateway_public_key', 'gateway_private_key', 'gateway_access_token',
        'mp_access_token', 'mp_public_key', 'contact_email', 'contact_phone', 'ruc', 'legal_name', 'mode', 'crm_enabled',
        'culqi_customer_id', 'culqi_card_id', 'culqi_subscription_id', 'billing_preapproval_id',
        'paypal_client_id', 'paypal_client_secret', 'paypal_mode', 'paypal_webhook_id',
        'is_express_shipping_enabled', 'express_shipping_cost',
        'is_multilanguage_enabled', 'hero_badge', 'hero_title', 'hero_subtitle',
        'enabled_countries', 'national_shipping_cost', 'country_shipping_costs',
        'free_shipping_min_quantity', 'free_shipping_min_amount',
        'bulk_discount_min_quantity', 'bulk_discount_type', 'bulk_discount_value',
        'made_to_order_enabled', 'deposit_percent',
        'business_type', 'booking_settings',
    ];

    protected $hidden = ['flow_api_key', 'flow_secret_key'];

    protected $casts = [
        'flow_enabled' => 'boolean',
        'flow_api_key' => 'encrypted',
        'flow_secret_key' => 'encrypted',
        'custom_css_vars'  => 'array',
        'template_settings' => 'array',
        'template_locked'  => 'boolean',
        'logo_palette'     => 'array',
        'published_layout' => 'array',
        'distributors'     => 'array',
        'manual_payments'  => 'array',
        'delivery_coverage'=> 'array',
        'enabled_countries'=> 'array',
        'country_shipping_costs' => 'array',
        'hero_carousel'    => 'boolean',
        'is_featured'      => 'boolean',
        'is_express_shipping_enabled' => 'boolean',
        'is_multilanguage_enabled'    => 'boolean',
        'made_to_order_enabled'       => 'boolean',
        'deposit_percent'             => 'integer',
        'booking_settings'            => 'array',
        'plan_expires_at'  => 'datetime',
        'total_revenue'    => 'decimal:2',
        'express_shipping_cost' => 'decimal:2',
        'national_shipping_cost' => 'decimal:2',
        'free_shipping_min_amount' => 'decimal:2',
        'bulk_discount_value'      => 'decimal:2',
    ];

    public function getEnabledCountriesList(): array
    {
        $countries = $this->enabled_countries;
        if (empty($countries) || !is_array($countries)) {
            return ['PE', 'US'];
        }
        return array_values(array_unique($countries));
    }

    public function getEnabledCountriesWithDetails(): array
    {
        $enabled = $this->getEnabledCountriesList();
        $all = \App\Helpers\CurrencyHelper::supportedCountries();
        $result = [];
        foreach ($enabled as $code) {
            if (isset($all[$code])) {
                $result[$code] = $all[$code];
            }
        }
        return $result;
    }

    // ─── Account type ────────────────────────────────────────────
    public const MODE_BOTH = 'both';
    public const MODE_POS = 'pos';
    public const MODE_ONLINE = 'online';
    /** "Modo simple": sell from the phone in two taps (bodega, puesto, ambulante). A POS without storefront, shifts or paperwork. */
    public const MODE_SIMPLE = 'simple';

    public const MODES = [
        self::MODE_BOTH   => 'Sistema POS + Tienda virtual',
        self::MODE_POS    => 'Solo sistema POS (sin tienda virtual)',
        self::MODE_ONLINE => 'Solo tienda virtual',
        self::MODE_SIMPLE => 'Modo simple (venta rápida desde el celular)',
    ];

    /** The deploy never migrates: until stores.mode exists every store is "both". */
    public static function modesReady(): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        if (\Illuminate\Support\Facades\Cache::get('stores.modes_ready') === true) {
            return $ready = true;
        }
        try {
            $ready = \Illuminate\Support\Facades\Schema::hasColumn('stores', 'mode');
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        if ($ready) {
            \Illuminate\Support\Facades\Cache::put('stores.modes_ready', true, now()->addDay());
        }

        return $ready;
    }

    /** The deploy never migrates: until stores.crm_enabled exists every business keeps its CRM. */
    public static function crmReady(): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        if (\Illuminate\Support\Facades\Cache::get('stores.crm_ready') === true) {
            return $ready = true;
        }
        try {
            $ready = \Illuminate\Support\Facades\Schema::hasColumn('stores', 'crm_enabled');
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        if ($ready) {
            \Illuminate\Support\Facades\Cache::put('stores.crm_ready', true, now()->addDay());
        }

        return $ready;
    }

    /** Clientes, seguimientos, oportunidades and WhatsApp. The POS works the same without them (customers are still remembered quietly). */
    public function hasCrm(): bool
    {
        return !array_key_exists('crm_enabled', $this->getAttributes()) || (bool) $this->getAttributes()['crm_enabled'];
    }

    public function mode(): string
    {
        $mode = $this->getAttributes()['mode'] ?? null;

        return isset(self::MODES[$mode ?? '']) ? $mode : self::MODE_BOTH;
    }

    /** Has the public online store (catalog, checkout, directory listing). */
    public function hasStorefront(): bool
    {
        return !in_array($this->mode(), [self::MODE_POS, self::MODE_SIMPLE], true);
    }

    /** Has the point-of-sale system (register, shifts, comprobantes). */
    public function hasPos(): bool
    {
        return $this->mode() !== self::MODE_ONLINE;
    }

    /** No online store: the simple mode is a POS-only account too, just with a lighter screen. */
    public function isPosOnly(): bool
    {
        return in_array($this->mode(), [self::MODE_POS, self::MODE_SIMPLE], true);
    }

    public function isSimple(): bool
    {
        return $this->mode() === self::MODE_SIMPLE;
    }

    // ─── Scopes ──────────────────────────────────────────────────
    /** Stores the public can see: active and with an online store (a POS-only business never has a public page). */
    public function scopeOnline($query)
    {
        $query->where('status', 'active');
        if (self::modesReady()) {
            $query->whereNotIn('mode', [self::MODE_POS, self::MODE_SIMPLE]);
        }

        return $query;
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    // ─── Helpers ─────────────────────────────────────────────────
    public function getLogoUrlAttribute(): string
    {
        return $this->logo_path
            ? asset('storage/' . $this->logo_path)
            : asset('images/default-logo.svg');
    }

    public function getCoverUrlAttribute(): string
    {
        return $this->cover_path
            ? asset('storage/' . $this->cover_path)
            : asset('images/default-cover.jpg');
    }

    public function getUrlAttribute(): string
    {
        if ($this->custom_domain && str_contains($this->custom_domain, '.')) {
            $scheme = request()->getScheme();
            $port = request()->getPort();
            $portStr = ($port && !in_array($port, [80, 443])) ? ':' . $port : '';
            return "{$scheme}://{$this->custom_domain}{$portStr}";
        }
        return route('store.show', $this->slug);
    }

    public function getWhatsappLinkAttribute(): ?string
    {
        $phone = preg_replace('/[^0-9]/', '', $this->whatsapp_phone ?? '');
        return !empty($phone) ? "https://wa.me/{$phone}" : null;
    }

    /**
     * Share of a made-to-order cart charged at checkout (1–100). 100 means pay in full,
     * which is also what every store without made-to-order selling gets.
     */
    public function depositPercent(): int
    {
        if (!$this->made_to_order_enabled) {
            return 100;
        }

        return max(1, min(100, (int) ($this->deposit_percent ?: 100)));
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function hasPlanExpired(): bool
    {
        return $this->plan_expires_at && $this->plan_expires_at->isPast();
    }

    /**
     * Free shipping when EITHER configured threshold is met (OR, not AND) — a store
     * owner can use just one, both, or neither. Either column being null/0 disables
     * that specific condition without affecting the other.
     */
    public function qualifiesForFreeShipping(float $subtotal, int $quantity): bool
    {
        if ($this->free_shipping_min_quantity && $quantity >= $this->free_shipping_min_quantity) {
            return true;
        }

        if ($this->free_shipping_min_amount && $subtotal >= (float) $this->free_shipping_min_amount) {
            return true;
        }

        return false;
    }

    /**
     * A single quantity-triggered discount on the order subtotal (e.g. "10% off from
     * 10 items"). Never discounts more than the subtotal itself, and a percentage
     * above 100 is clamped — both guard against a store owner mistyping the value.
     */
    public function calculateBulkDiscount(float $subtotal, int $quantity): float
    {
        if (!$this->bulk_discount_min_quantity || $quantity < $this->bulk_discount_min_quantity) {
            return 0.0;
        }

        $value = (float) ($this->bulk_discount_value ?? 0);
        if ($value <= 0) {
            return 0.0;
        }

        if ($this->bulk_discount_type === 'percentage') {
            return round($subtotal * (min($value, 100) / 100), 2);
        }

        return round(min($value, $subtotal), 2);
    }

    /**
     * Human-readable messages for whichever promo rules (free shipping / bulk discount)
     * this store currently has configured, in the visitor's active currency. Shared by
     * every storefront placement (hero strip, footer) so they can never drift out of
     * sync with each other or with what checkout actually charges.
     */
    public function activePromoMessages(bool $isEn = false): array
    {
        $currency = \App\Helpers\CurrencyHelper::currentCurrency();
        $symbol = \App\Helpers\CurrencyHelper::symbol();
        $formatAmount = function (float $penAmount) use ($currency, $symbol) {
            $amount = $currency === 'PEN'
                ? $penAmount
                : app(\App\Services\ExchangeRateService::class)->convert($penAmount, 'PEN', $currency);
            return $symbol . ' ' . \App\Helpers\CurrencyHelper::format($amount, $currency);
        };

        $promos = [];

        if ($this->free_shipping_min_quantity || $this->free_shipping_min_amount) {
            $thresholds = [];
            if ($this->free_shipping_min_quantity) {
                $thresholds[] = $isEn
                    ? $this->free_shipping_min_quantity . '+ items'
                    : $this->free_shipping_min_quantity . '+ unidades';
            }
            if ($this->free_shipping_min_amount) {
                $thresholds[] = ($isEn ? 'orders over ' : 'compras desde ') . $formatAmount((float) $this->free_shipping_min_amount);
            }
            $promos[] = [
                'icon' => '🎁',
                'text' => ($isEn ? 'Free shipping on ' : 'Envío gratis en ') . implode($isEn ? ' or ' : ' o ', $thresholds),
            ];
        }

        if ($this->bulk_discount_min_quantity && (float) $this->bulk_discount_value > 0) {
            $discountLabel = $this->bulk_discount_type === 'percentage'
                ? rtrim(rtrim(number_format((float) $this->bulk_discount_value, 2), '0'), '.') . '%'
                : $formatAmount((float) $this->bulk_discount_value);
            $promos[] = [
                'icon' => '🏷️',
                'text' => $isEn
                    ? "{$discountLabel} off on orders of {$this->bulk_discount_min_quantity}+ items"
                    : "{$discountLabel} de descuento en compras de {$this->bulk_discount_min_quantity}+ unidades",
            ];
        }

        return $promos;
    }

    // ─── Relationships ───────────────────────────────────────────
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function shippingRates()
    {
        return $this->hasMany(ShippingRate::class);
    }

    public function contactMessages()
    {
        return $this->hasMany(ContactMessage::class);
    }

    public function activeProducts()
    {
        return $this->hasMany(Product::class)->where('is_active', true);
    }

    public function featuredProducts()
    {
        return $this->hasMany(Product::class)->where('is_featured', true)->where('is_active', true);
    }

    public function categories()
    {
        return $this->hasMany(Category::class)->orderBy('sort_order');
    }

    public function brands()
    {
        return $this->hasMany(Brand::class);
    }

    public function galleryItems()
    {
        return $this->hasMany(GalleryItem::class)->orderBy('sort_order');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /** Meta settings (Pixel, Conversions API, catalog). See App\Services\Marketing. */
    public function metaIntegration()
    {
        return $this->hasOne(StoreMarketingIntegration::class)->where('provider', StoreMarketingIntegration::PROVIDER_META);
    }

    /** Google settings (Merchant Center feed, Analytics 4, Google Ads conversion). */
    public function googleIntegration()
    {
        return $this->hasOne(StoreMarketingIntegration::class)->where('provider', StoreMarketingIntegration::PROVIDER_GOOGLE);
    }

    public function analytics()
    {
        return $this->hasMany(StoreAnalytic::class);
    }

    public function suppliers()
    {
        return $this->hasMany(Supplier::class);
    }

    /** Fiscal establishments (sedes) of the business. */
    public function branches()
    {
        return $this->hasMany(Branch::class);
    }

    public function sunatSetting()
    {
        return $this->hasOne(SunatSetting::class);
    }

    public function purchaseOrders()
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    // ─── Barbería ────────────────────────────────────────────────
    public const BUSINESS_BARBERSHOP = 'barbershop';

    /** The rubro (stores.category) that makes a store a barbershop. */
    public const CATEGORY_BARBERSHOP = 'barberia';

    protected static function booted(): void
    {
        // Choosing the rubro "Barbería" turns on the barbershop vertical; leaving it turns it off.
        static::saving(function (Store $store) {
            if ($store->isDirty('category') && \App\Services\Barbershop\BarbershopSchema::ready()) {
                $becomes = $store->category === self::CATEGORY_BARBERSHOP && $store->getOriginal('business_type') !== self::BUSINESS_BARBERSHOP;
                $store->business_type = $store->category === self::CATEGORY_BARBERSHOP ? self::BUSINESS_BARBERSHOP : null;
                // A new barbershop starts with only what it needs: its booking page, no register nor Meta's
                // WhatsApp inbox (both can be switched on in Configuración → Módulos).
                if ($becomes) {
                    if (self::modesReady()) {
                        $store->mode = self::MODE_ONLINE;
                    }
                    if (self::crmReady()) {
                        $store->crm_enabled = false;
                    }
                }
            }
        });
    }

    /** Defaults for the booking engine; each barbershop can override them in Horario → Reservas. */
    public const BOOKING_DEFAULTS = [
        'capacity'           => 1,   // citas a la vez (sillas/barberos atendiendo)
        'slot_minutes'       => 30,  // cada cuánto empieza un turno
        'min_notice_minutes' => 60,  // anticipación mínima para reservar en línea
        'max_days_ahead'     => 30,  // hasta cuántos días adelante se puede reservar
        'hold_minutes'       => 15,  // cuánto se aparta el turno mientras se paga el anticipo
        'reminder_minutes'   => 30,  // un solo recordatorio por WhatsApp, tantos minutos antes (0 = sin recordatorio)
    ];

    public function isBarbershop(): bool
    {
        return ($this->getAttributes()['business_type'] ?? null) === self::BUSINESS_BARBERSHOP
            && \App\Services\Barbershop\BarbershopSchema::ready();
    }

    /** Barbershops sell products (wax, shampoo…) only if they switch it on in Configuración → Módulos. Other stores always do. */
    public function sellsProducts(): bool
    {
        return !$this->isBarbershop() || !empty(((array) ($this->booking_settings ?? []))['sell_products']);
    }

    public function bookingSetting(string $key): int
    {
        $settings = (array) ($this->booking_settings ?? []);

        return (int) ($settings[$key] ?? self::BOOKING_DEFAULTS[$key]);
    }

    public function barberServices()
    {
        return $this->hasMany(BarberService::class)->orderBy('sort_order')->orderBy('id');
    }

    public function barbers()
    {
        return $this->hasMany(Barber::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The team that takes bookings. Empty = the shop works as one agenda with its chairs (one barber,
     * or a team that doesn't need to be picked); one or more = each barber has their own agenda.
     *
     * @return \Illuminate\Support\Collection<int, Barber>
     */
    public function bookingTeam(): \Illuminate\Support\Collection
    {
        if (!\App\Services\Barbershop\BarbershopSchema::barbersReady()) {
            return collect();
        }

        return $this->loadMissing('activeBarbers')->activeBarbers;
    }

    public function activeBarbers()
    {
        return $this->hasMany(Barber::class)->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    public function barberHours()
    {
        return $this->hasMany(BarberHour::class)->orderBy('weekday')->orderBy('opens_at');
    }

    public function barberTimeBlocks()
    {
        return $this->hasMany(BarberTimeBlock::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function barberPromotions()
    {
        return $this->hasMany(BarberPromotion::class);
    }

    public function barberMemberships()
    {
        return $this->hasMany(BarberMembership::class);
    }

    public function contacts()
    {
        return $this->hasMany(Contact::class);
    }

    /** WhatsApp Cloud API number (ERP Fase 3a); its secrets live in that table, never here. */
    public function whatsappConnection()
    {
        return $this->hasOne(WhatsappConnection::class);
    }

    /** Barbershops: the barber's own WhatsApp linked for appointment notices (Evolution API). */
    public function barberWhatsappLink()
    {
        return $this->hasOne(BarberWhatsappLink::class);
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function sections()
    {
        return $this->hasMany(StoreSection::class)->orderBy('order');
    }

    /** "Lima" / "Lima y Callao" when the store limits where it delivers; null = no limit. */
    public function deliveryCoverageLabel(): ?string
    {
        $list = array_values(array_filter((array) $this->delivery_coverage));
        if (!$list) {
            return null;
        }
        return count($list) === 1 ? $list[0] : implode(', ', array_slice($list, 0, -1)) . ' y ' . end($list);
    }

    /** Buyer-facing exchange window, counted from the day the purchase is received. */
    public function exchangePolicyText(): ?string
    {
        if (!$this->exchange_hours) {
            return null;
        }
        return "Cambios dentro de las {$this->exchange_hours} horas desde el día que recibes tu compra.";
    }
}
