<?php

namespace Tests\Feature;

use App\Jobs\SendLinkedWhatsapp;
use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\BarberWhatsappLink;
use App\Models\Contact;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappConnection;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\LinkedWhatsapp;
use App\Services\Crm\MessageTemplates;
use App\Services\Whatsapp\TemplateService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The barber's own WhatsApp (Evolution API v2.3.8): confirmation and a reminder 30 minutes before. */
class BarbershopLinkedWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private BarberService $cut;

    /** What the fake Evolution API answers to connectionState. */
    private string $state = 'connecting';

    /** HTTP status the fake answers to sendText. */
    private int $sendStatus = 201;

    protected function migrateFreshUsing(): array
    {
        if (config('database.default') !== 'sqlite') {
            return [];
        }
        return ['--path' => array_values(array_filter(glob(database_path('migrations/*.php')),
            fn ($path) => !str_ends_with($path, '2026_09_11_182936_update_role_column_in_users_table.php'))), '--realpath' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        config(['services.evolution.url' => 'https://evo.test', 'services.evolution.key' => 'global-key']);
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 9, 0, 0, 'America/Lima'));

        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_starts_with($path, '/instance/create') => Http::response(['instance' => ['instanceName' => $request['instanceName'], 'status' => 'connecting'],
                    'hash' => 'TOKEN', 'qrcode' => ['code' => '2@abc', 'base64' => 'data:image/png;base64,QR1']], 201),
                str_starts_with($path, '/instance/connect/') => Http::response(['code' => '2@def', 'base64' => 'data:image/png;base64,QR2', 'count' => 2]),
                str_starts_with($path, '/instance/connectionState/') => $this->state === 'missing'
                    ? Http::response(['status' => 404, 'error' => 'Not Found'], 404)
                    : Http::response(['instance' => ['instanceName' => 'x', 'state' => $this->state]]),
                $path === '/' => Http::response(['status' => 200, 'message' => 'Welcome to the Evolution API, it is working!', 'version' => '2.3.8']),
                ($request->header('apikey')[0] ?? null) !== 'global-key' => Http::response(['status' => 401, 'error' => 'Unauthorized'], 401),
                str_starts_with($path, '/instance/fetchInstances') => Http::response([['name' => 'x', 'connectionStatus' => 'open', 'ownerJid' => '51955111222@s.whatsapp.net']]),
                str_starts_with($path, '/message/sendText/') => Http::response($this->sendStatus < 300
                    ? ['key' => ['id' => 'ABC', 'fromMe' => true], 'status' => 'PENDING']
                    : ['status' => $this->sendStatus, 'error' => 'Bad Request', 'response' => ['message' => [['exists' => false]]]], $this->sendStatus),
                default => Http::response(['status' => 'SUCCESS']),
            };
        });

        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30, 'deposit_value' => 10, 'return_after_days' => 21]);
    }

    private function customer(bool $whatsapp = true): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => '+51987654321']);
        $user->forceFill(['terms_accepted_at' => now(), 'whatsapp_opt_in_at' => $whatsapp ? now() : null])->save();

        return $user;
    }

    private function linked(): BarberWhatsappLink
    {
        return BarberWhatsappLink::create(['store_id' => $this->store->id, 'instance' => 'tribio-' . $this->store->id . '-abc',
            'status' => BarberWhatsappLink::OPEN, 'phone' => '51955111222', 'accepted_by' => $this->owner->id, 'accepted_at' => now(), 'connected_at' => now()]);
    }

    private function sentTexts()
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/message/sendText/'))->map(fn ($pair) => $pair[0]);
    }

    // ── Vincular el número ──────────────────────────────────────

    public function test_the_owner_links_their_whatsapp_by_scanning_a_qr(): void
    {
        $page = $this->actingAs($this->owner)->get(route('dashboard.barberia.horario.edit'))->assertOk();
        $page->assertSee('Avisos desde tu propio WhatsApp')->assertSee('Conectar mi WhatsApp')->assertSee('Evolution API');

        $this->post(route('dashboard.barberia.horario.whatsapp.store'))->assertSessionHasErrors('accept');
        $this->assertSame(0, BarberWhatsappLink::count());

        $this->post(route('dashboard.barberia.horario.whatsapp.store'), ['accept' => 1])
            ->assertRedirect(route('dashboard.barberia.horario.edit'))->assertSessionHas('linking', true);
        $link = BarberWhatsappLink::sole();
        $this->assertSame(BarberWhatsappLink::PENDING, $link->status);
        $this->assertSame($this->owner->id, $link->accepted_by);

        // Only sending: no history, chats left unread, the phone keeps its notifications.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/instance/create') && $r->header('apikey')[0] === 'global-key'
            && $r['integration'] === 'WHATSAPP-BAILEYS' && $r['syncFullHistory'] === false && $r['readMessages'] === false
            && $r['alwaysOnline'] === false && $r['groupsIgnore'] === true);

        $this->getJson(route('dashboard.barberia.horario.whatsapp.show'))
            ->assertJson(['status' => 'pending', 'qr' => 'data:image/png;base64,QR2']);

        $this->state = 'open';
        $this->getJson(route('dashboard.barberia.horario.whatsapp.show'))
            ->assertJson(['status' => 'open', 'phone' => '51955111222', 'qr' => null]);

        $this->get(route('dashboard.barberia.horario.edit'))->assertSee('Conectado: +51955111222')->assertSee('Activo · tu WhatsApp')
            ->assertSee('30 minutos antes de la cita.');
    }

    public function test_the_owner_can_unlink_it(): void
    {
        $this->linked();
        $this->actingAs($this->owner)->delete(route('dashboard.barberia.horario.whatsapp.destroy'))->assertSessionHas('success');

        $this->assertSame(0, BarberWhatsappLink::count());
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/instance/logout/tribio-'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/instance/delete/tribio-'));
    }

    public function test_it_is_hidden_while_evolution_is_not_configured(): void
    {
        config(['services.evolution.url' => null]);

        $this->actingAs($this->owner)->get(route('dashboard.barberia.horario.edit'))->assertOk()->assertDontSee('Avisos desde tu propio WhatsApp');
        $this->post(route('dashboard.barberia.horario.whatsapp.store'), ['accept' => 1])->assertNotFound();
    }

    // ── Confirmación ────────────────────────────────────────────

    public function test_a_booking_is_confirmed_from_the_barbers_whatsapp(): void
    {
        $this->linked();
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());

        Queue::assertPushed(SendLinkedWhatsapp::class, fn ($job) => $job->appointmentId === $appointment->id && $job->kind === LinkedWhatsapp::CONFIRMED);
        $this->assertNotNull($appointment->fresh()->confirmation_sent_at);

        $this->assertTrue(app(LinkedWhatsapp::class)->deliver($appointment->id, LinkedWhatsapp::CONFIRMED));
        $request = $this->sentTexts()->sole();
        $this->assertStringEndsWith('/message/sendText/tribio-' . $this->store->id . '-abc', $request->url());
        $this->assertSame('51987654321', $request['number']);
        $this->assertFalse($request['linkPreview']);
        $this->assertStringContainsString('Corte clásico', $request['text']);
        $this->assertStringContainsString('15 de diciembre', $request['text']);
        $this->assertStringContainsString('4:00 pm', $request['text']);
        $this->assertStringContainsString('Juan', $request['text']);
        $this->assertDatabaseHas('contact_events', ['contact_id' => Contact::sole()->id, 'type' => 'whatsapp']);
    }

    public function test_a_booking_with_a_promotion_says_so_in_both_notices(): void
    {
        $this->linked();
        $promo = $this->store->barberPromotions()->create(['barber_service_id' => $this->cut->id, 'kicker' => 'Navidad', 'title' => 'Corte navideño',
            'promo_price' => 20, 'ends_at' => now()->addDays(10)]);
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer(), $promo);
        $this->assertTrue($appointment->promo_applied);

        $notices = app(LinkedWhatsapp::class);
        foreach ([LinkedWhatsapp::CONFIRMED, LinkedWhatsapp::REMINDER] as $kind) {
            $text = $notices->compose($appointment->fresh(), $kind);
            $this->assertStringContainsString('promo', $text);
            $this->assertStringContainsString('Corte navideño', $text);
            $this->assertStringContainsString('S/ 20', $text);
        }

        $regular = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-16', '16:00', $this->customer());
        $this->assertStringNotContainsString('promo', $notices->compose($regular, LinkedWhatsapp::CONFIRMED));

        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index', ['fecha' => '2026-12-15']))->assertOk()->assertSee('🏷️ Promo');
    }

    public function test_no_message_without_consent_or_for_a_walk_in_served_now(): void
    {
        $this->linked();
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer(whatsapp: false));
        $this->actingAs($this->owner)->post(route('dashboard.barberia.citas.store'), [
            'service_id' => $this->cut->id, 'date' => '2026-12-14', 'time' => '09:00',
            'name' => 'Pedro Gómez', 'phone' => '911222333', 'source' => 'local', 'deposit' => 'waived', 'notify' => 1,
        ])->assertSessionHas('success');

        Queue::assertNotPushed(SendLinkedWhatsapp::class);
    }

    public function test_a_cancelled_appointment_is_not_messaged_from_the_queue(): void
    {
        $this->linked();
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
        $appointment->update(['status' => Appointment::CANCELLED]);

        $this->assertFalse(app(LinkedWhatsapp::class)->deliver($appointment->id, LinkedWhatsapp::CONFIRMED));
        $this->assertCount(0, $this->sentTexts());
    }

    // ── Recordatorio 30 min antes ───────────────────────────────

    public function test_the_reminder_goes_30_minutes_before_instead_of_the_day_before(): void
    {
        $this->linked();
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 8, 10, 0, 'America/Lima'));
        $this->artisan('barbershop:notify')->assertSuccessful();
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 20, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        Queue::assertNotPushed(SendLinkedWhatsapp::class, fn ($job) => $job->kind === LinkedWhatsapp::REMINDER);

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 27, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->artisan('barbershop:notify');
        Queue::assertPushed(SendLinkedWhatsapp::class, fn ($job) => $job->kind === LinkedWhatsapp::REMINDER && $job->appointmentId === $appointment->id);
        $this->assertCount(1, Queue::pushed(SendLinkedWhatsapp::class, fn ($job) => $job->kind === LinkedWhatsapp::REMINDER));

        $this->assertTrue(app(LinkedWhatsapp::class)->deliver($appointment->id, LinkedWhatsapp::REMINDER));
        $this->assertStringContainsString('4:00 pm', $this->sentTexts()->last()['text']);
    }

    public function test_no_reminder_for_a_booking_made_less_than_an_hour_before(): void
    {
        $this->linked();
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 20, 0, 'America/Lima'));
        $this->actingAs($this->owner)->post(route('dashboard.barberia.citas.store'), [
            'service_id' => $this->cut->id, 'date' => '2026-12-15', 'time' => '16:00',
            'name' => 'Pedro Gómez', 'phone' => '911222333', 'source' => 'phone', 'deposit' => 'waived', 'notify' => 1,
        ])->assertSessionHas('success');
        Queue::assertPushed(SendLinkedWhatsapp::class, fn ($job) => $job->kind === LinkedWhatsapp::CONFIRMED);

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 27, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        Queue::assertNotPushed(SendLinkedWhatsapp::class, fn ($job) => $job->kind === LinkedWhatsapp::REMINDER);
    }

    public function test_there_is_an_hourly_cap_per_barbershop(): void
    {
        config(['services.evolution.max_per_hour' => 2]);
        $this->linked();
        foreach (['15:00', '16:00', '17:00'] as $time) {
            app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', $time, $this->customer());
        }

        Queue::assertPushed(SendLinkedWhatsapp::class, 2);
        $this->assertSame(1, Appointment::whereNull('confirmation_sent_at')->count());
    }

    // ── Conexión caída ──────────────────────────────────────────

    public function test_a_dropped_link_shows_in_the_panel_and_notices_fall_back_to_metas_api(): void
    {
        $this->linked();
        $this->state = 'close';
        $this->artisan('barbershop:notify');
        $link = BarberWhatsappLink::sole();
        $this->assertSame(BarberWhatsappLink::CLOSE, $link->status);
        $this->actingAs($this->owner)->get(route('dashboard.barberia.horario.edit'))->assertSee('Tu WhatsApp se desvinculó');

        // With Meta's API connected, the confirmation goes out through it.
        $connection = WhatsappConnection::create([
            'store_id' => $this->store->id, 'waba_id' => '2233445566', 'phone_number_id' => '1098765432',
            'access_token' => str_repeat('t', 40), 'app_secret' => str_repeat('s', 32), 'verify_token' => str_repeat('v', 40),
            'webhook_key' => str_pad('majestic', 40, 'k'), 'status' => 'connected', 'connected_at' => now(),
        ]);
        [$text, $params] = app(TemplateService::class)->convert($this->store, MessageTemplates::BARBERSHOP['cita_confirmada']['body']);
        WhatsappTemplate::create(['store_id' => $this->store->id, 'connection_id' => $connection->id, 'meta_id' => '777', 'name' => 'tribio_cita_confirmada',
            'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'body' => $text, 'components' => [['type' => 'BODY', 'text' => $text]],
            'params' => $params, 'source_key' => 'cita_confirmada']);

        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
        Queue::assertNotPushed(SendLinkedWhatsapp::class);
        $this->assertSame(1, WhatsappMessage::where('payload->template', 'tribio_cita_confirmada')->count());
    }

    public function test_an_unlinked_session_stops_sending_and_a_number_without_whatsapp_is_noted(): void
    {
        $this->linked();
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());

        $this->sendStatus = 400;
        $this->assertFalse(app(LinkedWhatsapp::class)->deliver($appointment->id, LinkedWhatsapp::CONFIRMED));
        $this->assertDatabaseHas('contact_events', ['type' => 'whatsapp', 'body' => 'No se envió la confirmación de la cita por WhatsApp: el número no tiene WhatsApp.']);
        $this->assertTrue(BarberWhatsappLink::sole()->isOpen());

        $this->sendStatus = 404;
        $this->assertFalse(app(LinkedWhatsapp::class)->deliver($appointment->id, LinkedWhatsapp::CONFIRMED));
        $this->assertSame(BarberWhatsappLink::CLOSE, BarberWhatsappLink::sole()->status);
    }

    public function test_the_check_command_validates_the_server_and_the_key(): void
    {
        $this->artisan('evolution:check')->expectsOutputToContain('Conexión correcta')->assertSuccessful();

        config(['services.evolution.key' => 'wrong-key']);
        $this->artisan('evolution:check')->expectsOutputToContain('La clave no es válida')->assertFailed();

        config(['services.evolution.key' => null]);
        $this->artisan('evolution:check')->assertFailed();
    }

    public function test_the_privacy_policy_explains_it(): void
    {
        $this->get(route('legal.privacy'))->assertOk()->assertSee('vinculado a Tribio solo para enviar la confirmación y el recordatorio de tu cita', false)
            ->assertSee('Tribio no lee ni guarda esas conversaciones', false);
    }
}
