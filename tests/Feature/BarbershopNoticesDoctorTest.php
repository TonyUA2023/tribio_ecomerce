<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\DepositPayments;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** tribio:barberia-avisos explains, booking by booking, why a WhatsApp notice did or did not go out. */
class BarbershopNoticesDoctorTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private BarberService $cut;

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
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 8, 0, 0, 'America/Lima'));
        $owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        $this->store->forceFill([
            'business_type' => Store::BUSINESS_BARBERSHOP,
            'manual_payments' => ['yape' => ['enabled' => true, 'phone' => '974680678', 'holder' => 'Ayrton']],
        ])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30, 'deposit_value' => 10]);
    }

    private function customer(bool $whatsapp): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => '+51987654321']);
        $user->forceFill(['terms_accepted_at' => now(), 'whatsapp_opt_in_at' => $whatsapp ? now() : null])->save();

        return $user;
    }

    public function test_it_explains_each_booking_and_the_missing_channel(): void
    {
        $waiting = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '11:00', $this->customer(true));
        $reported = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '12:00', $this->customer(true));
        app(DepositPayments::class)->reportManual($reported, 'manual_yape', '00123456');
        $noConsent = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '13:00', $this->customer(false));
        app(DepositPayments::class)->markPaid($noConsent, 'manual_yape');

        $this->artisan('tribio:barberia-avisos', ['store' => 'majestic-barber'])
            ->expectsOutputToContain('Cobra anticipo')
            ->expectsOutputToContain('Ningún canal de WhatsApp está activo')
            ->expectsOutputToContain("#{$noConsent->id} · Juan Pérez (…321)")
            ->expectsOutputToContain('no aceptó avisos por WhatsApp')
            ->expectsOutputToContain("#{$reported->id}")
            ->expectsOutputToContain('El cliente avisó su pago (operación 00123456)')
            ->expectsOutputToContain("#{$waiting->id}")
            ->expectsOutputToContain('Falta que pague el anticipo')
            ->assertSuccessful();
    }

    public function test_it_spots_a_stopped_scheduler_and_a_stuck_queue(): void
    {
        config(['queue.default' => 'database']);
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '11:00', $this->customer(true));
        $appointment->forceFill(['status' => Appointment::CONFIRMED, 'confirmation_sent_at' => now()->subHour()])->saveQuietly();
        // The notice the linked WhatsApp left in the queue an hour ago, never picked up.
        \App\Jobs\SendLinkedWhatsapp::dispatch($appointment->id, 'confirmation');
        \Illuminate\Support\Facades\DB::table('jobs')->update(['available_at' => now()->subHour()->getTimestamp()]);
        $unpaid = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '12:00', $this->customer(true));
        $unpaid->forceFill(['hold_expires_at' => now()->subHour()])->saveQuietly();

        $this->artisan('tribio:barberia-avisos', ['store' => 'majestic-barber'])
            ->expectsOutputToContain('El worker de colas (php artisan queue:work) no está corriendo')
            ->expectsOutputToContain('El scheduler')
            ->expectsOutputToContain('sigue sin procesarse')
            ->assertSuccessful();
    }

    public function test_an_unknown_store_is_reported(): void
    {
        $this->artisan('tribio:barberia-avisos', ['store' => 'no-existe'])->assertFailed();
    }

    public function test_the_barbershop_gets_an_email_on_each_online_booking_and_payment_report(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->store->forceFill(['contact_email' => 'reservas@majestic.test'])->save();
        $customer = $this->customer(true);
        $base = route('store.show', $this->store->slug) . '/reservas';

        $id = $this->actingAs($customer)->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '11:00'])
            ->assertCreated()->json('appointment.id');
        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\AppointmentBookedStore::class,
            fn ($mail) => $mail->hasTo('reservas@majestic.test') && $mail->kind === \App\Mail\AppointmentBookedStore::BOOKED && $mail->appointment->id === $id);

        $this->actingAs($customer)->postJson("{$base}/{$id}/pago-manual", ['metodo' => 'manual_yape', 'operacion' => '00123456'])->assertOk();
        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\AppointmentBookedStore::class,
            fn ($mail) => $mail->kind === \App\Mail\AppointmentBookedStore::PAYMENT_REPORTED);

        $html = (new \App\Mail\AppointmentBookedStore(Appointment::find($id), \App\Mail\AppointmentBookedStore::PAYMENT_REPORTED))->render();
        $this->assertStringContainsString('00123456', $html);
        $this->assertStringContainsString('Verificar el pago', $html);
    }

    public function test_the_whatsapp_goes_to_the_number_the_customer_booked_with(): void
    {
        $customer = $this->customer(true);
        $old = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '11:00', $customer);
        // They changed their number in Mis datos; the shop's CRM card keeps the old one.
        $customer->forceFill(['phone' => '+51911222333'])->save();
        $new = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-16', '11:00', $customer);
        $this->assertSame($old->fresh()->contact_id, $new->fresh()->contact_id);

        $client = \Mockery::mock(\App\Services\Barbershop\EvolutionClient::class);
        $client->shouldReceive('configured')->andReturn(true);
        $client->shouldReceive('sendText')->once()->withArgs(fn ($instance, $number) => $number === '51911222333')->andReturn([]);
        $this->app->instance(\App\Services\Barbershop\EvolutionClient::class, $client);
        $this->store->barberWhatsappLink()->create(['instance' => 'majestic', 'status' => \App\Models\BarberWhatsappLink::OPEN]);
        $new->forceFill(['status' => Appointment::CONFIRMED])->saveQuietly();

        $this->assertTrue(app(\App\Services\Barbershop\LinkedWhatsapp::class)->deliver($new->id, \App\Services\Barbershop\LinkedWhatsapp::CONFIRMED));
    }

    public function test_the_customer_gets_their_appointment_on_whatsapp_while_the_deposit_is_pending(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $client = \Mockery::mock(\App\Services\Barbershop\EvolutionClient::class);
        $client->shouldReceive('configured')->andReturn(true);
        $this->app->instance(\App\Services\Barbershop\EvolutionClient::class, $client);
        $this->store->barberWhatsappLink()->create(['instance' => 'majestic', 'status' => \App\Models\BarberWhatsappLink::OPEN]);

        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '11:00', $this->customer(true));
        $this->assertSame(Appointment::PENDING_PAYMENT, $appointment->status);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendLinkedWhatsapp::class,
            fn ($job) => $job->appointmentId === $appointment->id && $job->kind === \App\Services\Barbershop\LinkedWhatsapp::BOOKED);

        // The message: date and time, no payment talk.
        $text = app(\App\Services\Barbershop\LinkedWhatsapp::class)->compose($appointment->fresh(['contact', 'store']), \App\Services\Barbershop\LinkedWhatsapp::BOOKED);
        $this->assertStringContainsString('Tu turno queda separado. Cualquier cambio te lo informaremos por aquí.', $text);
        $this->assertStringNotContainsString('anticipo', $text);
        $this->assertStringContainsString('Majestic Barber', $text);
        $this->assertStringContainsString('11:00 am', $text);

        // Sent from the queue while it is still pending.
        $client->shouldReceive('sendText')->once()->withArgs(fn ($instance, $number) => $number === '51987654321')->andReturn([]);
        $this->assertTrue(app(\App\Services\Barbershop\LinkedWhatsapp::class)->deliver($appointment->id, \App\Services\Barbershop\LinkedWhatsapp::BOOKED));

        // Once the deposit is paid, the confirmation follows.
        app(DepositPayments::class)->markPaid($appointment->fresh(), 'manual_yape');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendLinkedWhatsapp::class,
            fn ($job) => $job->appointmentId === $appointment->id && $job->kind === \App\Services\Barbershop\LinkedWhatsapp::CONFIRMED);
        // A stale booking notice for an already paid appointment is not sent.
        $this->assertFalse(app(\App\Services\Barbershop\LinkedWhatsapp::class)->deliver($appointment->id, \App\Services\Barbershop\LinkedWhatsapp::BOOKED));
    }

    public function test_no_consent_no_booking_notice(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $client = \Mockery::mock(\App\Services\Barbershop\EvolutionClient::class);
        $client->shouldReceive('configured')->andReturn(true);
        $this->app->instance(\App\Services\Barbershop\EvolutionClient::class, $client);
        $this->store->barberWhatsappLink()->create(['instance' => 'majestic', 'status' => \App\Models\BarberWhatsappLink::OPEN]);

        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '11:00', $this->customer(false));
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SendLinkedWhatsapp::class);
    }
}
