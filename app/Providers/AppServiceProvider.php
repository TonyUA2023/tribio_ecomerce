<?php

namespace App\Providers;

use App\Mail\Transport\BrevoApiTransport;
use App\Models\Order;
use App\Models\ProductReview;
use App\Observers\OrderObserver;
use App\Observers\ProductReviewObserver;
use App\Services\Storefront\StorefrontTheme;
use App\Services\Storefront\TemplateRegistry;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\Geo\GeoCatalog::class);
        $this->app->singleton(TemplateRegistry::class);
        $this->app->bind(\App\Services\Sunat\SunatGateway::class, \App\Services\Sunat\GreenterGateway::class);
        $this->app->bind(\App\Services\AiMarketing\TextModel::class, \App\Services\AiMarketing\AnthropicTextModel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Barbershop booking: each action has its own counter. With plain "throttle:10,1" every route shares one
        // counter per customer, so browsing days and times used up the booking's limit ("Too Many Attempts").
        foreach (['booking-browse' => 240, 'booking-book' => 10, 'booking-pay' => 6, 'booking-review' => 6, 'booking-club' => 6, 'work-like' => 60, 'work-comment' => 8] as $name => $perMinute) {
            \Illuminate\Support\Facades\RateLimiter::for($name, fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute($perMinute)
                ->by(($request->user()?->getAuthIdentifier() ?? $request->ip()) . '|' . ($request->route('slug') ?? $request->getHost())));
        }

        // Whoever signs in with an e-mail the owner invited to a team is linked to that business.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event) {
            try {
                app(\App\Services\Team\TeamAccess::class)->claimInvites($event->user);
                // The sign-in is recorded in every business this person works in.
                $log = app(\App\Services\Team\AccessLog::class);
                foreach (app(\App\Services\Team\TeamAccess::class)->workspaces($event->user) as $workspace) {
                    $log->record($event->user, $workspace['store'], 'login');
                }
            } catch (\Throwable $e) {
                report($e);
            }
        });

        Order::observe(OrderObserver::class);
        ProductReview::observe(ProductReviewObserver::class);

        Mail::extend('brevo', function () {
            return new BrevoApiTransport(config('services.brevo.api_key'));
        });

        // Customizable storefront templates get their resolved theme as $storefrontTheme.
        // Registered per template (never a templates.* wildcard) so bespoke builds such as
        // Maetek's minimal-light are not even visited by this composer.
        foreach (array_keys(config('storefront.templates', [])) as $templateKey) {
            if (!app(TemplateRegistry::class)->isCustomizable($templateKey)) {
                continue;
            }
            $respectsLanguage = (bool) config("storefront.templates.{$templateKey}.respects_language_setting", false);
            View::composer("templates.{$templateKey}.*", function ($view) use ($templateKey, $respectsLanguage) {
                $data = $view->getData();
                // A store without "multi-idioma" is Spanish only, even if a googtrans/store_lang
                // cookie left by another store on the same domain says otherwise.
                if ($respectsLanguage && isset($data['store']) && !$data['store']->is_multilanguage_enabled && !request()->query->has('lang')) {
                    request()->query->set('lang', 'es');
                }
                if (!isset($data['storefrontTheme']) && isset($data['store'])) {
                    $view->with('storefrontTheme', StorefrontTheme::for($data['store'], $templateKey));
                }
            });
        }
    }
}
