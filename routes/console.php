<?php

use App\Services\Attachments\AttachmentService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('attachments:prune {--hours=48}', function (AttachmentService $attachments) {
    $removed = $attachments->pruneUnlinked(now()->subHours((int) $this->option('hours')));
    $this->info("Archivos sin pedido eliminados: {$removed}");
})->purpose('Delete buyer uploads never linked to an order (abandoned carts)');

Artisan::command('marketing:prune-events {--days=60}', function (\App\Services\Marketing\MarketingSchema $schema) {
    if (!$schema->ready()) {
        $this->info('Módulo de marketing sin migrar: nada que limpiar.');
        return;
    }
    $removed = \App\Models\MarketingEventLog::where('created_at', '<', now()->subDays((int) $this->option('days')))->delete();
    $this->info("Eventos de marketing eliminados: {$removed}");
})->purpose('Delete old Meta Conversions API event logs (Dashboard → Marketing activity)');

Artisan::command('marketing:google-marketplace', function (\App\Services\Marketing\Google\MarketplaceFeed $marketplace) {
    if (!$marketplace->enabled()) {
        $this->warn('Google Shopping vía Tribio está apagado: falta GOOGLE_MARKETPLACE_FEED_TOKEN o la migración de Google.');
        return;
    }
    $stats = $marketplace->rebuild();
    $this->info("Catálogo de Tribio para Google: {$stats['stores']} tiendas, {$stats['items']} productos.");
    $this->line('URL para Merchant Center: ' . $marketplace->url());
})->purpose("Rebuild Tribio's Google Merchant Center marketplace feed and print its URL");

// Requires the `scheduler` program in docker/supervisord.conf (php artisan schedule:work).
Artisan::command('crm:refresh-stages', function (\App\Services\Crm\CrmSchema $schema, \App\Services\Crm\LifecycleClassifier $stages) {
    if (!$schema->profileReady()) {
        $this->info('CRM sin migrar: nada que actualizar.');
        return;
    }
    $count = 0;
    \App\Models\Contact::query()->chunkById(500, function ($contacts) use ($stages, &$count) {
        foreach ($contacts as $contact) {
            $before = $contact->lifecycle_stage;
            $stages->apply($contact);
            $count += (int) ($before !== $contact->lifecycle_stage);
        }
    });
    $this->info("Clientes que cambiaron de etapa: {$count}");
})->purpose('Recompute customer lifecycle stages that change with time (en riesgo, inactivo)');

Artisan::command('whatsapp:broadcasts', function (\App\Services\Whatsapp\WhatsappSchema $schema, \App\Services\Whatsapp\BroadcastService $broadcasts) {
    if (!$schema->broadcastsReady()) {
        return;
    }
    $count = $broadcasts->dispatchDue();
    if ($count) {
        $this->info("Difusiones de WhatsApp iniciadas: {$count}");
    }
})->purpose('Start the WhatsApp broadcasts whose scheduled time arrived (ERP Fase 3c)');

Artisan::command('barbershop:release-holds', function (\App\Services\Barbershop\DepositPayments $deposits) {
    if (!\App\Services\Barbershop\BarbershopSchema::ready()) {
        return;
    }
    $released = $deposits->releaseExpired();
    if ($released) {
        $this->info("Turnos liberados por anticipo no pagado: {$released}");
    }
})->purpose('Cancela las reservas de barbería cuyo anticipo no se pagó a tiempo');

Artisan::command('barbershop:notify', function (\App\Services\Barbershop\AppointmentNotifier $notifier) {
    if (!\App\Services\Barbershop\BarbershopSchema::ready()) {
        return;
    }
    $notifier->checkLinks();
    $soon = $notifier->sendSoonReminders();
    $reminders = $notifier->sendReminders();
    $comeBack = $notifier->sendComeBack();
    if ($soon || $reminders || $comeBack) {
        $this->info("Recordatorios 30 min antes: {$soon} · Recordatorios el día antes: {$reminders} · Te toca volver: {$comeBack}");
    }
})->purpose('Avisos por WhatsApp de barberías: recordatorio (30 min antes con el WhatsApp del barbero, o el día antes con Meta) y "te toca volver"');

Artisan::command('evolution:check', function () {
    $url = rtrim((string) config('services.evolution.url'), '/');
    if (!$url || !config('services.evolution.key')) {
        $this->error('Falta EVOLUTION_URL o EVOLUTION_API_KEY en el .env (luego: php artisan config:clear).');

        return 1;
    }
    try {
        $home = \Illuminate\Support\Facades\Http::timeout(10)->acceptJson()->get($url . '/');
    } catch (\Throwable $e) {
        $this->error("No se pudo llegar a {$url}: " . $e->getMessage());

        return 1;
    }
    $version = $home->json('version');
    $this->line("Servidor: {$url} → HTTP {$home->status()}" . ($version ? " · Evolution API {$version}" : ''));
    if ($version && $version !== '2.3.8') {
        $this->warn('Tribio está probado con la v2.3.8. Fija esa versión en el compose.');
    }
    $auth = \Illuminate\Support\Facades\Http::timeout(10)->acceptJson()->withHeaders(['apikey' => (string) config('services.evolution.key')])
        ->get($url . '/instance/fetchInstances');
    if (!$auth->successful()) {
        $this->error("La clave no es válida (HTTP {$auth->status()}): revisa que EVOLUTION_API_KEY sea igual a AUTHENTICATION_API_KEY del servidor.");

        return 1;
    }
    $this->info('Conexión correcta: las barberías ya pueden vincular su WhatsApp desde Barbería → Horario y reservas.');

    return 0;
})->purpose('Comprueba la conexión con el servidor de Evolution API (avisos de barberías)');

Schedule::command('barbershop:release-holds')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('barbershop:notify')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('attachments:prune')->dailyAt('04:00')->withoutOverlapping();
Schedule::command('crm:refresh-stages')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('marketing:prune-events')->dailyAt('04:15')->withoutOverlapping();
Schedule::command('whatsapp:broadcasts')->everyMinute()->withoutOverlapping();

// Facturación electrónica: lo que no llegó a SUNAT se reintenta solo (cada 5 min, con espera creciente por comprobante).
Schedule::command('sunat:reenviar')->everyFiveMinutes()->withoutOverlapping();
