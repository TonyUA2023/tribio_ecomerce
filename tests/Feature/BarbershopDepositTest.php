<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\PendingCheckout;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Booking;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 2: paying the deposit that holds a barbershop appointment, and releasing unpaid holds. */
class BarbershopDepositTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private BarberService $cut;
    private User $customer;
    private array $mpRequests = [];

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
            'payment_gateway' => 'mercado_pago', 'mp_access_token' => 'TEST-token',
            'manual_payments' => [
                'yape' => ['enabled' => true, 'phone' => '987111222', 'holder' => 'Majestic Barber'],
                'cod'  => ['enabled' => true],
            ],
        ])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30, 'deposit_value' => 10]);
        $this->customer = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => '+51987654321']);
        $this->customer->forceFill(['terms_accepted_at' => now()])->save();
    }

    private function base(): string
    {
        return route('store.show', $this->store->slug) . '/reservas';
    }

    private function book(string $time = '16:00'): Appointment
    {
        return app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', $time, $this->customer);
    }

    private function fakeMercadoPago(array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->mpRequests));
        $this->app->bind(Client::class, fn () => new Client(['handler' => $stack]));
    }

    private function mpJson(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
    }

    public function test_the_booking_offers_mercado_pago_and_yape_but_not_cash_on_delivery(): void
    {
        $this->actingAs($this->customer)->postJson($this->base(), ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])
            ->assertCreated()
            ->assertJsonPath('payment.mercadopago', true)
            ->assertJsonCount(1, 'payment.manual')
            ->assertJsonPath('payment.manual.0.method', 'manual_yape')
            ->assertJsonPath('payment.manual.0.phone', '987111222');
    }

    public function test_only_the_customer_who_booked_sees_or_pays_it(): void
    {
        $appointment = $this->book();
        $stranger = User::factory()->create(['role' => User::ROLE_CLIENTE]);

        $this->getJson("{$this->base()}/{$appointment->id}")->assertUnauthorized();
        $this->actingAs($stranger)->getJson("{$this->base()}/{$appointment->id}")->assertNotFound();
        $this->actingAs($stranger)->postJson("{$this->base()}/{$appointment->id}/pago-manual", ['metodo' => 'manual_yape', 'operacion' => '12345678'])->assertNotFound();
        $this->actingAs($this->customer)->getJson("{$this->base()}/{$appointment->id}")->assertOk()->assertJsonPath('appointment.deposit', 10);
    }

    public function test_mercado_pago_deposit_is_confirmed_only_by_mercado_pago(): void
    {
        $appointment = $this->book();
        $this->fakeMercadoPago([
            $this->mpJson(['id' => 'pref-1', 'init_point' => 'https://mp.test/pay', 'sandbox_init_point' => 'https://sandbox.mp.test/pay']),
            // The forged return: Mercado Pago says this payment belongs to another checkout.
            $this->mpJson(['id' => 5, 'status' => 'approved', 'external_reference' => 'OTHER-1', 'transaction_amount' => 10]),
            // The real webhook.
            $this->mpJson(['id' => 77, 'status' => 'approved', 'external_reference' => 'CITA' . $appointment->id . '-1', 'transaction_amount' => 10]),
        ]);

        $this->actingAs($this->customer)->postJson("{$this->base()}/{$appointment->id}/pagar")
            ->assertOk()->assertJsonPath('redirect', 'https://sandbox.mp.test/pay');
        $preference = json_decode((string) $this->mpRequests[0]['request']->getBody(), true);
        $this->assertSame(10, $preference['items'][0]['unit_price']);
        $this->assertSame('CITA' . $appointment->id . '-1', $preference['external_reference']);
        $this->assertContains(['id' => 'ticket'], $preference['payment_methods']['excluded_payment_types']);
        $this->assertTrue($appointment->fresh()->hold_expires_at->gte(now()->addMinutes(29)), 'the slot is held while paying');

        $pending = PendingCheckout::where('reference', 'CITA' . $appointment->id . '-1')->firstOrFail();
        $this->get(route('store.booking.return', [$this->store->slug, $pending->reference, 'wrong']) . '?collection_status=approved&payment_id=5')->assertNotFound();
        $this->get(route('store.booking.return', [$this->store->slug, $pending->reference, $pending->gateway_meta['return_token']]) . '?collection_status=approved&payment_id=5')
            ->assertRedirect(route('store.show', $this->store->slug) . '?reserva=' . $appointment->id . '&pago=verificando');
        $this->assertSame(Appointment::PENDING_PAYMENT, $appointment->fresh()->status);

        $this->postJson(route('api.mercadopago.webhook', $this->store->id) . '?type=payment&data_id=77')->assertOk();
        $paid = $appointment->fresh();
        $this->assertSame(Appointment::CONFIRMED, $paid->status);
        $this->assertSame('mercadopago', $paid->deposit_method);
        $this->assertSame('77', $paid->deposit_reference);
        $this->assertNotNull($paid->deposit_paid_at);
        $this->assertSame(0, \App\Models\Order::count(), 'a deposit never becomes a store order');
        $this->assertSame(20.0, $paid->balance());
    }

    public function test_a_late_payment_revives_the_booking_if_the_slot_is_still_free(): void
    {
        $appointment = $this->book();
        $this->travel(20)->minutes();
        $this->artisan('barbershop:release-holds')->assertSuccessful();
        $this->assertSame(Appointment::CANCELLED, $appointment->fresh()->status);

        app(\App\Services\Barbershop\DepositPayments::class)->markPaid($appointment, 'mercadopago', '91');

        $this->assertSame(Appointment::CONFIRMED, $appointment->fresh()->status);
    }

    public function test_a_late_payment_for_a_taken_slot_is_kept_for_the_barber_to_sort_out(): void
    {
        $appointment = $this->book();
        $this->travel(20)->minutes();
        $this->artisan('barbershop:release-holds');
        $other = User::factory()->create(['role' => User::ROLE_CLIENTE, 'phone' => '+51911222333']);
        $other->forceFill(['terms_accepted_at' => now()])->save();
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $other);

        $late = app(\App\Services\Barbershop\DepositPayments::class)->markPaid($appointment, 'mercadopago', '92');

        $this->assertSame(Appointment::CANCELLED, $late->status);
        $this->assertNotNull($late->deposit_paid_at);
        $this->assertStringContainsString('devuelve el anticipo', $late->notes);
    }

    public function test_yape_report_keeps_the_slot_until_the_barber_checks_it(): void
    {
        $appointment = $this->book();

        $this->actingAs($this->customer)->postJson("{$this->base()}/{$appointment->id}/pago-manual", ['metodo' => 'manual_cod', 'operacion' => '12345678'])
            ->assertStatus(422);
        $this->actingAs($this->customer)->postJson("{$this->base()}/{$appointment->id}/pago-manual", ['metodo' => 'manual_yape', 'operacion' => '<script>'])
            ->assertStatus(422);
        $this->actingAs($this->customer)->postJson("{$this->base()}/{$appointment->id}/pago-manual", ['metodo' => 'manual_yape', 'operacion' => '00123456'])
            ->assertOk()->assertJsonPath('appointment.deposit_reported', true)->assertJsonPath('appointment.hold_expires_at', null);

        $this->travel(2)->hours();
        $this->artisan('barbershop:release-holds');
        $this->assertSame(Appointment::PENDING_PAYMENT, $appointment->fresh()->status, 'a reported payment is never released automatically');
        $this->getJson("{$this->base()}/horarios?servicio={$this->cut->id}&fecha=2026-12-15")->assertJsonMissing(['16:00']);

        app(\App\Services\Barbershop\DepositPayments::class)->markPaid($appointment, 'manual_yape');
        $this->assertSame(Appointment::CONFIRMED, $appointment->fresh()->status);
        $this->assertSame('00123456', $appointment->fresh()->deposit_reference);
    }

    public function test_unpaid_holds_are_released_and_the_slot_reopens(): void
    {
        $appointment = $this->book();
        $kept = $this->book('17:00');
        $kept->update(['hold_expires_at' => now()->addHour()]);

        $this->travel(16)->minutes();
        $this->artisan('barbershop:release-holds')->assertSuccessful();

        $this->assertSame(Appointment::CANCELLED, $appointment->fresh()->status);
        $this->assertSame('El anticipo no se pagó a tiempo.', $appointment->fresh()->cancel_reason);
        $this->assertSame(Appointment::PENDING_PAYMENT, $kept->fresh()->status);
        $this->actingAs($this->customer)->postJson("{$this->base()}/{$appointment->id}/pagar")->assertStatus(422);
    }

    public function test_a_booked_slot_is_not_offered_again_while_held_reported_or_confirmed(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Ana Flores', 'phone' => '+51987000222']);
        $other->forceFill(['terms_accepted_at' => now()])->save();
        $times = fn () => collect($this->actingAs($other)->getJson("{$this->base()}/dias?servicio={$this->cut->id}")->json('days'))->firstWhere('date', '2026-12-15')['times'];
        $this->assertContains('16:00', $times());

        $appointment = $this->book();                              // apartado mientras paga
        $this->assertNotContains('16:00', $times());
        $this->actingAs($other)->postJson("{$this->base()}", ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])
            ->assertStatus(422)->assertJsonPath('code', 'slot');

        app(\App\Services\Barbershop\DepositPayments::class)->reportManual($appointment, 'manual_yape', '00123456');
        $this->travel(3)->hours();                                 // el barbero tarda en revisar el Yape
        $this->artisan('barbershop:release-holds');
        $this->assertNotContains('16:00', $times());

        app(\App\Services\Barbershop\DepositPayments::class)->markPaid($appointment, 'manual_yape');
        $this->assertNotContains('16:00', $times());
        $this->assertContains('16:30', $times());
    }

    public function test_a_yape_reported_after_the_hold_ran_out_keeps_the_slot_if_it_is_still_free(): void
    {
        $appointment = $this->book();
        $this->travel(20)->minutes();
        $this->artisan('barbershop:release-holds');
        $this->assertSame(Appointment::CANCELLED, $appointment->fresh()->status);

        $this->actingAs($this->customer)->getJson("{$this->base()}/{$appointment->id}")
            ->assertJsonPath('appointment.late_report', true);
        $this->actingAs($this->customer)->postJson("{$this->base()}/{$appointment->id}/pago-manual", ['metodo' => 'manual_yape', 'operacion' => '00123456'])
            ->assertOk()->assertJsonPath('appointment.status', Appointment::PENDING_PAYMENT)
            ->assertJsonPath('appointment.deposit_reported', true)->assertJsonPath('appointment.late_report', false);

        $fresh = $appointment->fresh();
        $this->assertNull($fresh->cancel_reason);
        $this->assertTrue($fresh->depositReported());
        app(\App\Services\Barbershop\DepositPayments::class)->markPaid($fresh, 'manual_yape');
        $this->assertSame(Appointment::CONFIRMED, $appointment->fresh()->status);
    }

    public function test_a_late_yape_for_a_slot_someone_else_took_is_noted_for_the_barber(): void
    {
        $appointment = $this->book();
        $this->travel(20)->minutes();
        $this->artisan('barbershop:release-holds');
        $other = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Ana Flores', 'phone' => '+51987000222']);
        $other->forceFill(['terms_accepted_at' => now()])->save();
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $other);

        $this->actingAs($this->customer)->postJson("{$this->base()}/{$appointment->id}/pago-manual", ['metodo' => 'manual_yape', 'operacion' => '00123456'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Recibimos tu número de operación, pero ese horario ya lo tomó otra persona. La barbería ya lo tiene anotado y te escribirá para reprogramar tu cita o devolverte el anticipo.']);
        $fresh = $appointment->fresh();
        $this->assertSame(Appointment::CANCELLED, $fresh->status);
        $this->assertSame('00123456', $fresh->deposit_reference);
        $this->assertStringContainsString('devuélvele el anticipo o reprograma la cita', $fresh->notes);

        // A booking the barber cancelled can never be revived this way.
        $cancelled = $this->book('17:00');
        $cancelled->update(['status' => Appointment::CANCELLED, 'cancel_reason' => 'Lo canceló el cliente.']);
        $this->actingAs($this->customer)->postJson("{$this->base()}/{$cancelled->id}/pago-manual", ['metodo' => 'manual_yape', 'operacion' => '00999888'])
            ->assertStatus(422);
        $this->assertSame(Appointment::CANCELLED, $cancelled->fresh()->status);
    }

    public function test_a_returning_customer_can_accept_whatsapp_notices_when_booking(): void
    {
        $this->assertNull($this->customer->whatsapp_opt_in_at);
        $this->actingAs($this->customer)->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('Avísame por WhatsApp: la confirmación de mi cita y un recordatorio.');

        $this->actingAs($this->customer)->postJson("{$this->base()}", ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])
            ->assertCreated()->assertJsonPath('appointment.whatsapp', false);
        $this->assertNull($this->customer->fresh()->whatsapp_opt_in_at, 'Sin marcar la casilla no se acepta nada.');

        $this->actingAs($this->customer)->postJson("{$this->base()}", ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '17:00', 'whatsapp' => 1])
            ->assertCreated()->assertJsonPath('appointment.whatsapp', true);
        $this->assertNotNull($this->customer->fresh()->whatsapp_opt_in_at);
    }
}
