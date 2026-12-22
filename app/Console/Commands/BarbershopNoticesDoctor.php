<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\BarberWhatsappLink;
use App\Models\ContactEvent;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Services\Barbershop\AppointmentNotifier;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\BarbershopSchema;
use App\Services\Barbershop\DepositPayments;
use App\Services\Barbershop\EvolutionClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "No me llegó el WhatsApp": checks a barbershop's set-up against its data and says, appointment by
 * appointment, whether the confirmation went out and, if not, why. Read-only: it changes nothing.
 */
class BarbershopNoticesDoctor extends Command
{
    protected $signature = 'tribio:barberia-avisos
        {store : Slug o id de la barbería, p. ej. majestic-barber}
        {--citas=8 : Cuántas de las últimas reservas revisar}';

    protected $description = 'Diagnostica por qué no llegan los avisos por WhatsApp de una barbería (solo lectura)';

    private bool $linkedOpen = false;
    private bool $metaReady = false;
    /** @var array<int, true> appointment ids with a notice still waiting in the queue */
    private array $queued = [];
    /** @var array<int, string> appointment id => first line of the queue error */
    private array $failed = [];

    public function handle(): int
    {
        $key = trim((string) $this->argument('store'));
        $store = Store::where('slug', $key)->first() ?? (ctype_digit($key) ? Store::find((int) $key) : null);
        if (!$store) {
            $this->error("No hay ninguna tienda con slug o id '{$key}'.");
            return self::FAILURE;
        }
        if (!BarbershopSchema::ready() || !$store->isBarbershop()) {
            $this->error("{$store->name} no es una barbería (o faltan migraciones: php artisan migrate --force).");
            return self::FAILURE;
        }

        $this->line("<options=bold>{$store->name}</> (#{$store->id}, {$store->slug})");
        $this->newLine();
        $this->line('<options=bold>Configuración</>');
        $this->checkDeposit($store);
        $this->checkLinked($store);
        $this->checkMeta($store);
        if (!$this->linkedOpen && !$this->metaReady) {
            $this->bad('Ningún canal de WhatsApp está activo: no sale ninguna confirmación ni recordatorio. Vincula el WhatsApp en Barbería → Horario y reservas → Avisos por WhatsApp.');
        }
        $minutes = AppointmentNotifier::reminderMinutes($store);
        $this->info('  • Recordatorio: ' . AppointmentNotifier::REMINDER_OPTIONS[$minutes] . '.');
        $this->checkQueue();
        $this->checkScheduler($store);

        $this->newLine();
        $this->line('<options=bold>Últimas reservas</>');
        $appointments = Appointment::with('contact')->where('store_id', $store->id)->latest('id')->limit(max(1, (int) $this->option('citas')))->get();
        if ($appointments->isEmpty()) {
            $this->line('  (todavía no hay reservas)');
        }
        foreach ($appointments as $a) {
            $when = $a->starts_at->copy()->setTimezone(Availability::tz())->locale('es')->isoFormat('ddd D MMM, HH:mm');
            $phone = $a->contact?->phone ? '…' . substr(preg_replace('/\D/', '', $a->contact->phone), -3) : 'sin celular';
            $this->line("  #{$a->id} · {$a->customer_name} ({$phone}) · {$a->service_name} · {$when} · {$a->statusLabel()}");
            [$ok, $why] = $this->verdict($a);
            $this->line('     ' . ($ok ? '<fg=green>✓</> ' : '<fg=yellow>→</> ') . $why);
        }

        return self::SUCCESS;
    }

    private function checkDeposit(Store $store): void
    {
        if (app(DepositPayments::class)->canCollect($store)) {
            $this->info('  • Cobra anticipo: al reservar, el cliente recibe su cita por WhatsApp (aviso de reserva) y la confirmación llega cuando el pago queda confirmado (con Yape/Plin: cuando pulsas «Sí llegó» en Agenda → Pagos por verificar).');
        } else {
            $this->info('  • No cobra anticipo: la reserva queda confirmada al instante y la confirmación sale enseguida.');
        }
    }

    private function checkLinked(Store $store): void
    {
        $configured = app(EvolutionClient::class)->configured();
        $link = Schema::hasTable('barber_whatsapp_links') ? $store->barberWhatsappLink()->first() : null;
        if (!$configured) {
            $this->line('  • WhatsApp vinculado (Evolution API): el servidor no lo tiene configurado (falta EVOLUTION_URL / EVOLUTION_API_KEY en el .env; prueba con php artisan evolution:check).');
            if ($link) {
                $this->bad('La barbería tiene un número vinculado, pero sin esa configuración no se usa.');
            }
            return;
        }
        if (!$link) {
            $this->line('  • WhatsApp vinculado: la barbería no ha vinculado su número.');
            return;
        }
        $this->linkedOpen = $link->status === BarberWhatsappLink::OPEN;
        $phone = $link->phone ? ' +' . $link->phone : '';
        if ($this->linkedOpen) {
            $this->good("WhatsApp vinculado{$phone}: conectado" . ($link->checked_at ? ' (revisado ' . $link->checked_at->diffForHumans() . ')' : '') . '. Los avisos salen por este número.');
        } else {
            $this->bad("WhatsApp vinculado{$phone}: " . ($link->status === BarberWhatsappLink::PENDING ? 'falta escanear el QR' : 'desconectado') . ($link->last_error ? " — {$link->last_error}" : '') . '. Vuelve a vincularlo.');
        }
    }

    private function checkMeta(Store $store): void
    {
        $connection = Schema::hasTable('whatsapp_connections') ? $store->whatsappConnection()->first() : null;
        if (!$connection) {
            $this->line('  • API oficial de WhatsApp (Meta): no conectada.');
            return;
        }
        if (!$connection->isConnected()) {
            $this->line("  • API oficial de WhatsApp (Meta): estado «{$connection->status}».");
            return;
        }
        foreach ([AppointmentNotifier::CONFIRMED => 'confirmación', AppointmentNotifier::REMINDER => 'recordatorio'] as $key => $label) {
            $template = WhatsappTemplate::where('connection_id', $connection->id)->where('source_key', $key)->latest('id')->first();
            if ($template?->isSendable()) {
                $this->metaReady = $this->metaReady || $key === AppointmentNotifier::CONFIRMED;
                $this->good("Meta: plantilla de {$label} aprobada.");
            } else {
                $this->bad("Meta: la plantilla de {$label} " . ($template ? "está «{$template->status}»" : 'no existe') . '.');
            }
        }
    }

    private function checkQueue(): void
    {
        $driver = config('queue.default');
        if ($driver === 'sync') {
            $this->info('  • Cola: sync (los avisos salen en el momento).');
            return;
        }
        if ($driver !== 'database' || !Schema::hasTable('jobs')) {
            $this->info("  • Cola: {$driver}.");
            return;
        }
        $pending = DB::table('jobs')->where('payload', 'like', '%SendLinkedWhatsapp%')->get(['payload', 'available_at']);
        foreach ($pending as $job) {
            if ($id = $this->appointmentIdIn($job->payload)) {
                $this->queued[$id] = true;
            }
        }
        $stale = $pending->filter(fn ($job) => $job->available_at < now()->subMinutes(5)->getTimestamp())->count();
        if ($stale > 0) {
            $this->bad("Cola: {$stale} aviso(s) esperan hace más de 5 minutos. El worker de colas (php artisan queue:work) no está corriendo: sin él los avisos nunca salen.");
        } else {
            $this->good('Cola (database): sin avisos atascados' . ($pending->count() ? " ({$pending->count()} por salir en segundos)" : '') . '.');
        }
        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')->where('payload', 'like', '%SendLinkedWhatsapp%')->latest('failed_at')->limit(50)->get(['payload', 'exception', 'failed_at']);
            foreach ($failed as $job) {
                if ($id = $this->appointmentIdIn($job->payload)) {
                    $this->failed[$id] ??= strtok((string) $job->exception, "\n");
                }
            }
            if ($failed->isNotEmpty()) {
                $this->bad("Cola: {$failed->count()} aviso(s) fallaron. Último error: " . strtok((string) $failed->first()->exception, "\n"));
            }
        }
    }

    /** The scheduler frees unpaid holds every 5 minutes: holds long expired mean it is not running. */
    private function checkScheduler(Store $store): void
    {
        $stuck = Appointment::where('store_id', $store->id)->where('status', Appointment::PENDING_PAYMENT)
            ->whereNull('deposit_reported_at')->whereNull('deposit_paid_at')
            ->where('hold_expires_at', '<', now()->subMinutes(20))->count();
        if ($stuck > 0) {
            $this->bad("Tareas programadas: {$stuck} reserva(s) sin pagar siguen apartadas después de vencer. El scheduler (php artisan schedule:work o el cron de schedule:run) no está corriendo: tampoco saldrán los recordatorios.");
        } else {
            $this->good('Tareas programadas: al día (sin turnos vencidos sin liberar).');
        }
    }

    /** @return array{0: bool, 1: string} */
    private function verdict(Appointment $a): array
    {
        if ($a->status === Appointment::CANCELLED) {
            return [false, 'Cancelada' . ($a->cancel_reason ? ": {$a->cancel_reason}" : '') . '.'];
        }
        if (!$a->notify_whatsapp) {
            return [false, $a->source === Appointment::SOURCE_WEB
                ? 'El cliente no aceptó avisos por WhatsApp al reservar (la casilla no se marca sola, por ley): no se le envía nada.'
                : 'Creada en el local sin marcar «avisarle por WhatsApp».'];
        }
        if ($a->user_id && !User::whereKey($a->user_id)->whereNotNull('whatsapp_opt_in_at')->exists()) {
            return [false, 'El cliente retiró el permiso de avisos por WhatsApp en su Tribio Pass.'];
        }
        if (!$a->contact?->phone) {
            return [false, 'La reserva no tiene celular.'];
        }
        if ($a->status === Appointment::PENDING_PAYMENT) {
            $then = $a->deposit_reported_at
                ? " El cliente avisó su pago (operación {$a->deposit_reference}): la confirmación sale cuando pulses «Sí llegó» en Agenda → Pagos por verificar."
                : ' Falta que pague el anticipo; la confirmación sale cuando quede pagado.';
            if ($this->bookedNoticeDelivered($a)) {
                return [true, 'Se le envió su cita por WhatsApp (aviso de reserva).' . $then];
            }
            if (!$this->linkedOpen && !$this->metaReady) {
                return [false, 'No se le envió el aviso de reserva: no hay ningún canal de WhatsApp activo (ver arriba).' . $then];
            }

            return [false, 'No hay registro del aviso de reserva (¿se reservó antes de esta versión, o el número no tiene WhatsApp?).' . $then];
        }
        if (!$a->confirmation_sent_at) {
            if (!in_array($a->status, [Appointment::CONFIRMED, Appointment::IN_SERVICE, Appointment::COMPLETED, Appointment::NO_SHOW], true)) {
                return [false, 'Aún no está confirmada.'];
            }
            if ($a->created_at && $a->starts_at->lte($a->created_at->copy()->addMinutes(15))) {
                return [false, 'Era para ese mismo momento (cliente en el local): no se envía confirmación.'];
            }
            if (!$this->linkedOpen && !$this->metaReady) {
                return [false, 'No salió porque no hay ningún canal de WhatsApp activo (ver arriba).'];
            }

            return [false, 'No salió. Revisa storage/logs/laravel.log («Aviso de cita no enviado» o errores de WhatsApp) cerca de ' . $a->updated_at?->setTimezone(Availability::tz())->format('d/m H:i') . '.'];
        }
        $sent = $a->confirmation_sent_at->copy()->setTimezone(Availability::tz())->format('d/m H:i');
        if (isset($this->queued[$a->id])) {
            return [false, "La confirmación se puso en cola el {$sent} pero sigue sin procesarse: el worker de colas no está corriendo."];
        }
        if (isset($this->failed[$a->id])) {
            return [false, "La confirmación falló al enviarse: {$this->failed[$a->id]}"];
        }
        if ($this->linkedOpen && $a->contact_id) {
            $delivered = ContactEvent::where('contact_id', $a->contact_id)->where('type', 'whatsapp')
                ->where('occurred_at', '>=', $a->confirmation_sent_at->copy()->subMinute())
                ->where('body', 'like', 'Aviso automático por WhatsApp%')->exists();
            if (!$delivered) {
                return [false, "La confirmación se encoló el {$sent}, pero no hay registro de entrega: el vínculo se cayó o el número del cliente no tiene WhatsApp. Mira su ficha en Clientes."];
            }

            return [true, "Confirmación entregada por el WhatsApp vinculado ({$sent})."];
        }

        return [true, "Confirmación enviada ({$sent})."];
    }

    private function bookedNoticeDelivered(Appointment $a): bool
    {
        return $a->contact_id && ContactEvent::where('contact_id', $a->contact_id)->where('type', 'whatsapp')
            ->where('occurred_at', '>=', $a->created_at->copy()->subMinute())
            ->where('body', 'like', 'Aviso automático por WhatsApp (aviso de reserva)%')->exists();
    }

    private function appointmentIdIn(string $payload): ?int
    {
        return preg_match('/appointmentId\\\\?";i:(\d+);/', $payload, $m) ? (int) $m[1] : null;
    }

    private function good(string $text): void
    {
        $this->line("  <fg=green>✓</> {$text}");
    }

    private function bad(string $text): void
    {
        $this->line("  <fg=red>✗</> {$text}");
    }
}
