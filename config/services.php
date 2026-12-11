<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'mercadopago' => [
        'access_token' => env('MERCADO_PAGO_ACCESS_TOKEN', 'TEST-7253579047247781-062603-f38b2d713a21644ca7cb4b6b69fa0670-137901037'),
        'public_key'   => env('MERCADO_PAGO_PUBLIC_KEY', 'TEST-238d2f59-a292-4217-bc1a-64152df6e5ab'),
    ],

    // Mercado Pago Suscripciones — Tribio's own plan billing (charging store owners their
    // monthly fee). Unrelated to `stores.mp_*`, a store's own checkout gateway. Use the
    // production access token of the platform's Mercado Pago account.
    'mp_billing' => [
        'access_token' => env('MP_BILLING_ACCESS_TOKEN'),
    ],

    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
    ],

    // Google Sign-In for Tribio Pass (web only — see tribio_brain vault). One OAuth
    // client, "Web application" type, from Google Cloud Console > APIs & Services >
    // Credentials. Authorized redirect URI must match GOOGLE_REDIRECT_URI exactly.
    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],

    // Meta (Facebook/Instagram) — Conversions API. Each store brings its own Pixel and
    // token (Dashboard → Marketing); only the Graph API version is global. Meta retires
    // a version about two years after release (v23.0 died in June 2026): bump this pin.
    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v26.0'),
    ],

    // WhatsApp Cloud API broadcasts (ERP Fase 3c). Meta bills per delivered message by
    // category; these PEN reference rates (Peru, Nov 2026, NOT read from Meta's own rate
    // card, which only ships as CSV/PDF) are used until the store types its own from its
    // Meta invoice. Recheck at https://developers.facebook.com/docs/whatsapp/pricing.
    'whatsapp' => [
        'rates' => [
            'marketing'      => (float) env('WHATSAPP_RATE_MARKETING', 0.2339),
            'utility'        => (float) env('WHATSAPP_RATE_UTILITY', 0.0998),
            'authentication' => (float) env('WHATSAPP_RATE_AUTHENTICATION', 0.0998),
            'service'        => (float) env('WHATSAPP_RATE_SERVICE', 0.0998),
        ],
        // Broadcast messages handed to Meta per minute: protects the number's quality rating.
        'broadcast_per_minute' => (int) env('WHATSAPP_BROADCAST_PER_MINUTE', 60),
    ],

    // Barberías: avisos de la cita (confirmación y recordatorio 30 min antes) desde el WhatsApp del propio
    // barbero, vinculado como dispositivo con Evolution API (autoalojada, versión fija v2.3.8). Vacío = apagado.
    // Guía de instalación: docs/evolution-api/README.md
    'evolution' => [
        'url'          => env('EVOLUTION_URL'),
        'key'          => env('EVOLUTION_API_KEY'),
        // Tope de avisos por barbería y por hora: protege el número del barbero.
        'max_per_hour' => (int) env('EVOLUTION_MAX_PER_HOUR', 20),
    ],

    // Google Shopping via Tribio (marketplace): Tribio's own Merchant Center account lists
    // the products of every store that chose "Tribio publica mis productos". Both empty =
    // feature off. See tribio_brain Google-Marketing-Integration.
    'google_marketplace' => [
        // Secret part of the aggregated feed URL given to Merchant Center:
        // {APP_URL}/feeds/google-marketplace/{token}.xml
        'feed_token'        => env('GOOGLE_MARKETPLACE_FEED_TOKEN'),
        // content="…" of Merchant Center's <meta name="google-site-verification"> for tribio.pe.
        'site_verification' => env('GOOGLE_SITE_VERIFICATION'),
    ],

    // Claude (Anthropic) for Marketing → Contenido con IA. No key = the module shows
    // "activando" and never calls the API. Prices per million tokens feed ai_usage_logs.
    'anthropic' => [
        'api_key'     => env('ANTHROPIC_API_KEY'),
        'model'       => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        'copy_effort' => env('ANTHROPIC_COPY_EFFORT', 'low'),
        'prices'      => [
            'claude-opus-5-5'   => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.20, 'cache_write' => 2.50],
            'claude-haiku-5-5'  => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
        ],
    ],

];
