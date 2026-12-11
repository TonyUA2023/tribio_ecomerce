<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\Contact;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 3: the barber's agenda, appointments made at the shop and the link to "Clientes". */
class BarbershopAgendaTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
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
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 9, 0, 0, 'America/Lima'));

        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP, 'manual_payments' => ['yape' => ['enabled' => true, 'phone' => '987111222']]])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30, 'deposit_value' => 10]);
    }

    private function walkIn(array $overrides = [])
    {
        return $this->actingAs($this->owner)->post(route('dashboard.barberia.citas.store'), $overrides + [
            'service_id' => $this->cut->id, 'date' => '2026-12-14', 'time' => '10:30',
            'name' => 'Pedro Gómez', 'phone' => '911222333', 'source' => 'local', 'deposit' => 'waived',
        ]);
    }

    private function act(Appointment $appointment, string $action, array $extra = [])
    {
        return $this->actingAs($this->owner)->patch(route('dashboard.barberia.citas.update', $appointment), ['action' => $action] + $extra);
    }

    public function test_a_barbershop_lands_on_its_agenda(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.index'))->assertRedirect(route('dashboard.barberia.agenda.index'));
        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()->assertSee('Sin citas para este día');
    }

    public function test_a_walk_in_is_booked_and_becomes_a_client(): void
    {
        $this->walkIn()->assertRedirect(route('dashboard.barberia.agenda.index', ['fecha' => '2026-12-14']));

        $appointment = Appointment::sole();
        $this->assertSame(Appointment::CONFIRMED, $appointment->status);
        $this->assertSame('local', $appointment->source);
        $this->assertSame('+51911222333', $appointment->customer_phone);
        $this->assertSame($this->owner->id, $appointment->created_by);
        $contact = Contact::sole();
        $this->assertSame('51911222333', $contact->phone);
        $this->assertSame('manual', $contact->source);
        $this->assertSame($contact->id, $appointment->contact_id);
        $this->assertDatabaseHas('contact_events', ['contact_id' => $contact->id, 'type' => 'appointment']);

        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()->assertSee('Pedro Gómez')->assertSee('Llegó');
        $this->actingAs($this->owner)->get(route('dashboard.clientes.show', $contact))->assertOk()->assertSee('Corte clásico')->assertSee('0 visitas');
    }

    public function test_a_returning_client_is_found_and_reused(): void
    {
        $this->walkIn();
        $contact = Contact::sole();

        $this->actingAs($this->owner)->getJson(route('dashboard.barberia.agenda.customers', ['q' => '222333']))
            ->assertOk()->assertJsonPath('customers.0.id', $contact->id)->assertJsonPath('customers.0.local', '911222333');

        $this->walkIn(['contact_id' => $contact->id, 'name' => '', 'phone' => '', 'time' => '15:00', 'source' => 'phone'])->assertSessionHasNoErrors();
        $this->assertSame(1, Contact::count());
        $this->assertSame(2, $contact->appointments()->count());
    }

    public function test_a_taken_slot_needs_overbooking(): void
    {
        $this->walkIn();
        $this->walkIn(['name' => 'Otro', 'phone' => '922333444'])->assertSessionHas('error');
        $this->assertSame(1, Appointment::count());

        $this->walkIn(['name' => 'Otro', 'phone' => '922333444', 'overbook' => 1])->assertSessionHas('success');
        $this->assertSame(2, Appointment::count());
    }

    public function test_the_barber_can_book_outside_opening_hours_and_record_a_paid_deposit(): void
    {
        $this->walkIn(['time' => '21:00', 'deposit' => 'paid', 'deposit_method' => 'yape'])->assertSessionHas('success');

        $appointment = Appointment::sole();
        $this->assertSame('yape', $appointment->deposit_method);
        $this->assertNotNull($appointment->deposit_paid_at);
        $this->assertSame(20.0, $appointment->balance());
    }

    public function test_an_appointment_moves_from_arrival_to_paid(): void
    {
        $this->walkIn();
        $appointment = Appointment::sole();

        $this->act($appointment, 'arrived')->assertSessionHas('success');
        $this->assertSame(Appointment::IN_SERVICE, $appointment->fresh()->status);
        $this->act($appointment, 'complete', ['method' => 'plin'])->assertSessionHas('success', 'Servicio terminado y cobrado: S/ 30.00.');
        $done = $appointment->fresh();
        $this->assertSame(Appointment::COMPLETED, $done->status);
        $this->assertSame('plin', $done->balance_method);
        $this->assertNotNull($done->balance_paid_at);
        $this->act($appointment, 'cancel')->assertSessionHas('error');

        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertSee('S/ 30.00');
        $this->actingAs($this->owner)->get(route('dashboard.clientes.show', $done->contact_id))->assertSee('1 visita');
    }

    public function test_no_show_and_cancel_free_the_slot(): void
    {
        $this->walkIn();
        $appointment = Appointment::sole();

        $this->act($appointment, 'cancel', ['reason' => 'Se enfermó'])->assertSessionHas('success');
        $this->assertSame('Se enfermó', $appointment->fresh()->cancel_reason);
        $this->assertContains('10:30', app(Availability::class)->slots($this->store->fresh('barberHours'), $this->cut, Availability::day('2026-12-14'), online: false));

        $this->walkIn(['time' => '11:00']);
        $late = Appointment::latest('id')->first();
        $this->act($late, 'no_show')->assertSessionHas('success');
        $this->assertSame(Appointment::NO_SHOW, $late->fresh()->status);
    }

    public function test_reported_yape_payments_are_checked_from_the_agenda(): void
    {
        $customer = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Ana', 'phone' => '+51955444333', 'email' => 'ana@example.com']);
        $customer->forceFill(['terms_accepted_at' => now(), 'marketing_opt_in_at' => now()])->save();
        $deposits = app(\App\Services\Barbershop\DepositPayments::class);
        $ok = $deposits->reportManual(app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $customer), 'manual_yape', '111222');
        $bad = $deposits->reportManual(app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '17:00', $customer), 'manual_yape', '999888');

        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertSee('Pagos por verificar (2)')->assertSee('111222');
        $this->act($ok, 'confirm_deposit')->assertSessionHas('success');
        $this->act($bad, 'reject_deposit')->assertSessionHas('success');

        $this->assertSame(Appointment::CONFIRMED, $ok->fresh()->status);
        $this->assertSame(Appointment::CANCELLED, $bad->fresh()->status);
        $contact = Contact::sole();
        $this->assertSame('ana@example.com', $contact->email);
        $this->assertTrue($contact->accepts_marketing, 'the Tribio Pass marketing consent travels to the shop');
        $this->assertSame('store', $contact->source);
    }

    public function test_marketing_consent_is_not_assumed(): void
    {
        $customer = User::factory()->create(['role' => User::ROLE_CLIENTE, 'phone' => '+51955444333']);
        $customer->forceFill(['terms_accepted_at' => now()])->save();
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $customer);

        $this->assertFalse((bool) Contact::sole()->accepts_marketing);
    }

    public function test_other_shops_appointments_are_off_limits(): void
    {
        $this->walkIn();
        $other = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $shop = Store::create(['user_id' => $other->id, 'name' => 'Otra', 'slug' => 'otra-barberia', 'status' => 'active']);
        $shop->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();

        $this->actingAs($other)->patch(route('dashboard.barberia.citas.update', Appointment::sole()), ['action' => 'cancel'])->assertForbidden();
        $this->actingAs($other)->post(route('dashboard.barberia.citas.store'), [
            'service_id' => $this->cut->id, 'date' => '2026-12-14', 'time' => '12:00', 'name' => 'X', 'source' => 'local', 'deposit' => 'waived',
        ])->assertSessionHasErrors('service_id');
        $this->actingAs($other)->getJson(route('dashboard.barberia.agenda.customers', ['q' => 'Pedro']))->assertJsonCount(0, 'customers');
    }

    public function test_choosing_the_barberia_rubro_turns_a_store_into_a_barbershop(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $shop = Store::create(['user_id' => $owner->id, 'name' => 'Los Pibes', 'slug' => 'los-pibes', 'status' => 'active', 'category' => 'moda']);
        $this->assertFalse($shop->isBarbershop());

        $shop->update(['category' => 'barberia']);
        $this->assertTrue($shop->fresh()->isBarbershop());
        $this->actingAs($owner)->get(route('dashboard.index'))->assertRedirect(route('dashboard.barberia.agenda.index'));
        $this->actingAs($owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('Deja lista tu barbería')->assertSee('Agrega tus servicios con precio y duración');

        $shop->update(['name' => 'Los Pibes Barber']);
        $this->assertTrue($shop->fresh()->isBarbershop(), 'Guardar otros datos no lo cambia.');
        $shop->update(['category' => 'servicios']);
        $this->assertFalse($shop->fresh()->isBarbershop());
    }
}
