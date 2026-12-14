<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\Contact;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappConnection;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\DepositPayments;
use App\Services\Crm\MessageTemplates;
use App\Services\Whatsapp\TemplateService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Phase 5: WhatsApp notices of an appointment — confirmation, the day-before reminder and "te toca volver". */
class BarbershopNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private BarberService $cut;
    private WhatsappConnection $connection;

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
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 9, 0, 0, 'America/Lima'));

        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30, 'deposit_value' => 10, 'return_after_days' => 21]);

        $this->connection = WhatsappConnection::create([
            'store_id' => $this->store->id, 'waba_id' => '2233445566', 'phone_number_id' => '1098765432',
            'access_token' => str_repeat('t', 40), 'app_secret' => str_repeat('s', 32), 'verify_token' => str_repeat('v', 40),
            'webhook_key' => str_pad('majestic', 40, 'k'), 'status' => 'connected', 'connected_at' => now(),
        ]);
        foreach (['cita_confirmada' => 'UTILITY', 'cita_recordatorio' => 'UTILITY', 'te_toca_volver' => 'MARKETING'] as $key => $category) {
            $this->approve($key, $category);
        }
    }

    /** The barbershop's template, as Meta approves it from Tribio's text. */
    private function approve(string $key, string $category): WhatsappTemplate
    {
        [$text, $params] = app(TemplateService::class)->convert($this->store, MessageTemplates::BARBERSHOP[$key]['body']);

        return WhatsappTemplate::create([
            'store_id' => $this->store->id, 'connection_id' => $this->connection->id, 'meta_id' => (string) random_int(1000, 99999),
            'name' => 'tribio_' . $key, 'language' => 'es', 'category' => $category, 'status' => 'APPROVED', 'body' => $text,
            'components' => [['type' => 'BODY', 'text' => $text]], 'params' => $params, 'source_key' => $key,
        ]);
    }

    private function customer(bool $whatsapp = true, string $phone = '+51987654321'): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => $phone]);
        $user->forceFill(['terms_accepted_at' => now(), 'whatsapp_opt_in_at' => $whatsapp ? now() : null])->save();

        return $user;
    }

    private function sent(string $template)
    {
        return WhatsappMessage::where('payload->template', 'tribio_' . $template)->get();
    }

    private function walkIn(array $overrides = [])
    {
        return $this->actingAs($this->owner)->post(route('dashboard.barberia.citas.store'), $overrides + [
            'service_id' => $this->cut->id, 'date' => '2026-12-15', 'time' => '16:00',
            'name' => 'Pedro Gómez', 'phone' => '911222333', 'source' => 'phone', 'deposit' => 'waived', 'notify' => 1,
        ])->assertSessionHas('success');
    }

    // ── Confirmación ────────────────────────────────────────────

    public function test_an_online_booking_is_confirmed_by_whatsapp(): void
    {
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());

        $message = $this->sent('cita_confirmada')->sole();
        $this->assertSame('Hola Juan, tu cita en Majestic Barber quedó confirmada ✅ Corte clásico, el martes 15 de diciembre a las 4:00 pm. Si no puedes venir, respóndenos por aquí para liberar tu turno.', $message->body);
        $this->assertSame('51987654321', $message->conversation->wa_id);
        $this->assertNotNull(Appointment::sole()->confirmation_sent_at);
        $this->assertDatabaseHas('contact_events', ['contact_id' => Contact::sole()->id, 'type' => 'whatsapp']);
    }

    public function test_no_notice_without_the_customers_consent(): void
    {
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer(whatsapp: false));

        $this->assertFalse($appointment->notify_whatsapp);
        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_a_deposit_booking_is_confirmed_once_paid(): void
    {
        $this->store->forceFill(['manual_payments' => ['yape' => ['enabled' => true, 'phone' => '987111222']]])->save();
        $appointment = app(Booking::class)->bookOnline($this->store->fresh(), $this->cut, '2026-12-15', '16:00', $this->customer());
        $this->assertSame(Appointment::PENDING_PAYMENT, $appointment->status);
        $this->assertSame(0, WhatsappMessage::count());

        app(DepositPayments::class)->markPaid($appointment, 'yape');
        $this->assertSame(1, $this->sent('cita_confirmada')->count());
        app(DepositPayments::class)->markPaid($appointment->fresh(), 'yape');
        $this->assertSame(1, WhatsappMessage::count());
    }

    public function test_a_booking_made_at_the_shop_is_confirmed_only_if_the_client_agreed(): void
    {
        $this->walkIn();
        $this->assertSame('51911222333', $this->sent('cita_confirmada')->sole()->conversation->wa_id);

        $this->walkIn(['time' => '17:00', 'phone' => '922333444', 'notify' => 0]);
        $this->assertSame(1, WhatsappMessage::count());

        // Served right now: nothing to confirm.
        $this->walkIn(['date' => '2026-12-14', 'time' => '09:30', 'phone' => '933444555']);
        $this->assertSame(1, WhatsappMessage::count());
    }

    public function test_nothing_is_sent_while_the_template_is_not_approved_or_the_number_is_off(): void
    {
        WhatsappTemplate::where('source_key', 'cita_confirmada')->update(['status' => 'PENDING']);
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
        $this->assertSame(0, WhatsappMessage::count());
        $this->assertNull(Appointment::sole()->confirmation_sent_at);

        WhatsappTemplate::query()->update(['status' => 'APPROVED']);
        $this->connection->update(['status' => 'disconnected']);
        $this->walkIn(['time' => '17:00']);
        $this->assertSame(0, WhatsappMessage::count());
    }

    // ── Recordatorio ────────────────────────────────────────────

    public function test_the_day_before_the_customer_gets_one_reminder(): void
    {
        $this->store->update(['booking_settings' => ['reminder_minutes' => 1440]]);
        $user = $this->customer();
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-16', '16:00', $user);

        $this->artisan('barbershop:notify')->assertSuccessful();
        $this->assertSame(0, $this->sent('cita_recordatorio')->count(), 'Aún faltan más de 24 h.');

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 22, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('cita_recordatorio')->count(), 'De noche no se envía.');

        $this->travelTo(CarbonImmutable::create(2026, 12, 16, 8, 10, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->artisan('barbershop:notify');
        $reminder = $this->sent('cita_recordatorio')->sole();
        $this->assertStringContainsString('el miércoles 16 de diciembre a las 4:00 pm', $reminder->body);
    }

    public function test_by_default_one_reminder_goes_30_minutes_before(): void
    {
        $user = $this->customer();
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $user);

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('cita_recordatorio')->count(), 'Todavía falta una hora.');

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 30, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 35, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertStringContainsString('4:00 pm', $this->sent('cita_recordatorio')->sole()->body);
    }

    public function test_the_owner_chooses_when_the_single_reminder_goes_or_turns_it_off(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.barberia.horario.edit'))->assertOk()
            ->assertSee('Recordatorio por WhatsApp')->assertSee('2 horas antes')->assertSee('Uno solo: 30 minutos antes de la cita.');
        $this->actingAs($this->owner)->put(route('dashboard.barberia.horario.reminder'), ['reminder_minutes' => 45])->assertSessionHasErrors('reminder_minutes');

        $this->actingAs($this->owner)->put(route('dashboard.barberia.horario.reminder'), ['reminder_minutes' => 120])->assertSessionHas('success');
        $this->assertSame(120, $this->store->fresh()->bookingSetting('reminder_minutes'));
        $user = $this->customer();
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $user);
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 13, 50, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('cita_recordatorio')->count());
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 14, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 30, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(1, $this->sent('cita_recordatorio')->count(), 'Uno solo, aunque el cron siga corriendo.');

        $this->actingAs($this->owner)->put(route('dashboard.barberia.horario.reminder'), ['reminder_minutes' => 0])->assertSessionHas('success');
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-16', '16:00', $user);
        $this->travelTo(CarbonImmutable::create(2026, 12, 16, 15, 35, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(1, $this->sent('cita_recordatorio')->count(), 'Sin recordatorio: no sale ninguno más.');
        $this->assertSame(2, $this->sent('cita_confirmada')->count(), 'La confirmación sale siempre.');
    }

    public function test_a_deposit_confirmed_shortly_before_the_reminder_is_not_repeated(): void
    {
        $this->store->forceFill(['manual_payments' => ['yape' => ['enabled' => true, 'phone' => '987111222']]])->save();
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
        app(\App\Services\Barbershop\DepositPayments::class)->reportManual($appointment, 'manual_yape', '00123456');

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 20, 0, 'America/Lima'));
        app(\App\Services\Barbershop\DepositPayments::class)->markPaid($appointment, 'manual_yape');
        $this->assertSame(1, $this->sent('cita_confirmada')->count(), 'Al confirmar el Yape le llega la confirmación.');

        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 15, 32, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('cita_recordatorio')->count(), 'Acaba de recibir la confirmación: no se le repite.');
    }

    public function test_no_reminder_for_a_cancelled_or_last_minute_booking(): void
    {
        $this->walkIn(['date' => '2026-12-14', 'time' => '18:00']);
        $cancelled = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
        $cancelled->update(['status' => Appointment::CANCELLED]);

        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 12, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 10, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('cita_recordatorio')->count());
    }

    // ── Te toca volver ──────────────────────────────────────────

    private function attended(bool $marketing = true): Appointment
    {
        $this->walkIn();
        $appointment = Appointment::latest('id')->first();
        $appointment->update(['status' => Appointment::COMPLETED]);
        $appointment->contact->update(['accepts_marketing' => $marketing, 'marketing_consent_at' => $marketing ? now() : null]);

        return $appointment->fresh();
    }

    public function test_te_toca_volver_after_the_services_return_days(): void
    {
        $appointment = $this->attended();

        $this->travelTo(CarbonImmutable::create(2027, 1, 4, 11, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('te_toca_volver')->count(), 'Aún no pasan 21 días.');

        $this->travelTo(CarbonImmutable::create(2027, 1, 6, 11, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->artisan('barbershop:notify');
        $message = $this->sent('te_toca_volver')->sole();
        $this->assertStringContainsString('ya pasaron unas semanas desde tu Corte clásico en Majestic Barber', $message->body);
        $this->assertNotNull($appointment->fresh()->return_reminded_at);
    }

    public function test_te_toca_volver_needs_marketing_consent(): void
    {
        $appointment = $this->attended(marketing: false);

        $this->travelTo(CarbonImmutable::create(2027, 1, 6, 11, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('te_toca_volver')->count());
        $this->assertNotNull($appointment->fresh()->return_reminded_at, 'Se evalúa una sola vez.');
    }

    public function test_no_te_toca_volver_if_the_customer_already_booked_again(): void
    {
        $this->attended();
        $this->walkIn(['date' => '2027-01-08', 'time' => '16:00']);

        $this->travelTo(CarbonImmutable::create(2027, 1, 6, 11, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('te_toca_volver')->count());
    }

    public function test_consent_withdrawn_in_the_tribio_pass_stops_the_notices(): void
    {
        $user = $this->customer();
        $user->forceFill(['marketing_opt_in_at' => now()])->save();
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-16', '16:00', $user);
        $appointment->contact->update(['accepts_marketing' => true]);
        $user->forceFill(['whatsapp_opt_in_at' => null])->save();

        $this->travelTo(CarbonImmutable::create(2026, 12, 16, 10, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('cita_recordatorio')->count());

        // Promotions off, WhatsApp on: notices yes, "te toca volver" no.
        $user->forceFill(['whatsapp_opt_in_at' => now(), 'marketing_opt_in_at' => null])->save();
        $appointment->update(['status' => Appointment::COMPLETED]);
        $this->travelTo(CarbonImmutable::create(2027, 1, 8, 11, 0, 0, 'America/Lima'));
        $this->artisan('barbershop:notify');
        $this->assertSame(0, $this->sent('te_toca_volver')->count());
    }

    public function test_the_legal_pages_explain_bookings_and_notices(): void
    {
        $this->get(route('legal.privacy'))->assertOk()->assertSee('Reservas de citas')->assertSee('te toca volver');
        $this->get(route('legal.terms'))->assertOk()->assertSee('Reservas de citas')->assertSee('Solo puede opinar sobre un servicio quien asistió a su cita');
    }

    // ── Panel ───────────────────────────────────────────────────

    public function test_the_barber_sees_the_notices_and_can_send_them_to_meta(): void
    {
        WhatsappTemplate::where('source_key', 'te_toca_volver')->delete();
        $this->actingAs($this->owner)->get(route('dashboard.barberia.horario.edit'))->assertOk()
            ->assertSee('Avisos por WhatsApp')->assertSee('Cita confirmada')->assertSee('Activo')->assertSee('Apagado');

        $this->actingAs($this->owner)->get(route('dashboard.whatsapp.templates.index'))->assertOk()
            ->assertSee('Te toca volver')->assertSee('{{1}}', false);
    }

    public function test_the_agenda_form_asks_for_whatsapp_consent(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('acepta recibir por WhatsApp la confirmación');
    }
}
