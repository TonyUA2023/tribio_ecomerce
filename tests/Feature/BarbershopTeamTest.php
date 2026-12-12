<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\BarberService;
use App\Models\BarberTimeBlock;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\BookingException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One barber or a team: a shop without barbers keeps one agenda (with its chairs); once barbers are
 * added each one has their own agenda and the customer picks one or "Cualquiera".
 */
class BarbershopTeamTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private BarberService $cut;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => array_values(array_filter(glob(database_path('migrations/*.php')),
            fn ($path) => !str_ends_with($path, '2026_09_11_182936_update_role_column_in_users_table.php'))), '--realpath' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Monday 14 Dec 2026, 08:00 in Lima.
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 8, 0, 0, 'America/Lima'));
        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30]);
    }

    private function shop(): Store
    {
        return $this->store->fresh('barberHours');
    }

    private function slots(?int $barber = null, string $date = '2026-12-14'): array
    {
        return app(Availability::class)->slots($this->shop(), $this->cut, Availability::day($date), true, null, $barber);
    }

    private function at(string $time): CarbonImmutable
    {
        return Availability::at('2026-12-14', $time)->setTimezone(config('app.timezone'));
    }

    private function customer(string $phone = '+51987654321'): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Cliente ' . $phone, 'phone' => $phone]);
        $user->forceFill(['terms_accepted_at' => now()])->save();

        return $user;
    }

    private function book(?int $barber = null, string $time = '15:00', ?User $customer = null): Appointment
    {
        return app(Booking::class)->bookOnline($this->shop(), $this->cut, '2026-12-14', $time, $customer ?? $this->customer('+5198' . random_int(1000000, 9999999)), null, $barber);
    }

    public function test_without_barbers_the_shop_works_as_one_agenda_as_before(): void
    {
        $this->book(null, '15:00');
        $this->assertNotContains('15:00', $this->slots(), 'one chair: the slot is taken');
        $this->assertNull(Appointment::first()->barber_id);
    }

    public function test_each_barber_has_their_own_agenda_and_any_means_whoever_is_free(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis', 'sort_order' => 1]);

        $first = $this->book(null, '15:00');
        $this->assertSame($ana->id, $first->barber_id, 'Cualquiera: the first free barber');
        $this->assertContains('15:00', $this->slots(), 'Luis is still free at 15:00');
        $this->assertNotContains('15:00', $this->slots($ana->id));
        $this->assertContains('15:00', $this->slots($luis->id));

        $second = $this->book(null, '15:00');
        $this->assertSame($luis->id, $second->barber_id);
        $this->assertNotContains('15:00', $this->slots(), 'both barbers busy');

        $this->expectException(BookingException::class);
        $this->book($ana->id, '15:00');
    }

    public function test_any_balances_the_day_between_barbers(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis', 'sort_order' => 1]);
        $this->book($ana->id, '11:00');

        $this->assertSame($luis->id, $this->book(null, '16:00')->barber_id, 'Luis has fewer appointments today');
    }

    public function test_own_hours_and_time_off_apply_only_to_that_barber_and_shop_blocks_to_everyone(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis', 'own_hours' => true]);
        $luis->hours()->create(['store_id' => $this->store->id, 'weekday' => 1, 'opens_at' => '14:00', 'closes_at' => '18:00']);

        $this->assertSame('14:00', $this->slots($luis->id)[0]);
        $this->assertSame('17:30', last($this->slots($luis->id)));
        $this->assertSame('10:00', $this->slots($ana->id)[0], 'Ana keeps the shop hours');
        $this->assertSame([], $this->slots($luis->id, '2026-12-15'), 'Luis does not work Tuesdays');

        // Ana's lunch: only her.
        BarberTimeBlock::create(['store_id' => $this->store->id, 'barber_id' => $ana->id, 'kind' => 'closed',
            'starts_at' => $this->at('13:00'), 'ends_at' => $this->at('14:00')]);
        $this->assertNotContains('13:00', $this->slots($ana->id));
        $this->assertNotContains('13:00', $this->slots(), 'Luis only starts at 14:00');
        $this->assertContains('14:00', $this->slots($ana->id));
    }

    public function test_a_shop_block_closes_every_barber(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        Barber::create(['store_id' => $this->store->id, 'name' => 'Luis']);
        BarberTimeBlock::create(['store_id' => $this->store->id, 'kind' => 'closed',
            'starts_at' => $this->at('12:00'), 'ends_at' => $this->at('13:00')]);

        $this->assertNotContains('12:00', $this->slots());
        $this->assertNotContains('12:30', $this->slots($ana->id));
        $this->assertContains('13:00', $this->slots());
    }

    public function test_appointments_from_before_the_team_count_for_the_first_barber(): void
    {
        $this->book(null, '15:00'); // single agenda, no barber
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis', 'sort_order' => 1]);

        $this->assertNotContains('15:00', $this->slots($ana->id));
        $this->assertContains('15:00', $this->slots($luis->id));
        $this->assertSame($luis->id, $this->book(null, '15:00')->barber_id);
    }

    public function test_an_inactive_barber_takes_no_bookings(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana', 'is_active' => false]);
        $this->assertSame([], $this->slots($ana->id));
        // With every barber inactive the shop is back to a single agenda.
        $this->assertSame(null, $this->book(null, '15:00')->barber_id);
    }

    public function test_at_the_shop_any_barber_with_room_or_a_sobreturno(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis', 'sort_order' => 1]);
        $booking = app(Booking::class);
        $at = Availability::at('2026-12-14', '15:00');

        $one = $booking->bookAtShop($this->shop(), $this->cut, $at, ['name' => 'Pepe'], $this->owner, barberId: $luis->id);
        $this->assertSame($luis->id, $one->barber_id);
        $two = $booking->bookAtShop($this->shop(), $this->cut, $at, ['name' => 'Toño'], $this->owner);
        $this->assertSame($ana->id, $two->barber_id);

        try {
            $booking->bookAtShop($this->shop(), $this->cut, $at, ['name' => 'Raúl'], $this->owner);
            $this->fail('everyone is busy');
        } catch (BookingException $e) {
            $this->assertStringContainsString('Todos los barberos están ocupados', $e->getMessage());
        }
        $extra = $booking->bookAtShop($this->shop(), $this->cut, $at, ['name' => 'Raúl'], $this->owner, overbook: true, barberId: $ana->id);
        $this->assertSame($ana->id, $extra->barber_id);
    }

    public function test_the_owner_builds_the_team_and_the_first_barber_keeps_the_single_agenda(): void
    {
        $existing = $this->book(null, '15:00');
        $this->actingAs($this->owner)->get(route('dashboard.barberia.barberos.index'))->assertOk()
            ->assertSee('¿Trabajas solo? No necesitas agregar nada.');

        $this->post(route('dashboard.barberia.barberos.store'), ['name' => 'Ana', 'specialty' => 'Fades'])->assertSessionHasNoErrors();
        $ana = Barber::firstWhere('name', 'Ana');
        $this->assertSame($ana->id, $existing->fresh()->barber_id, 'upcoming appointments go to the first barber');

        $this->post(route('dashboard.barberia.barberos.store'), ['name' => 'Luis'])->assertSessionHasNoErrors();
        $luis = Barber::firstWhere('name', 'Luis');
        $this->get(route('dashboard.barberia.barberos.index'))->assertOk()->assertSee('Tus clientes eligen con quién reservar');

        // Luis: own hours, Tuesday to Saturday afternoons.
        $days = collect([2, 3, 4, 5, 6])->mapWithKeys(fn ($d) => [$d => ['open' => 1, 'windows' => [['opens' => '14:00', 'closes' => '21:00']]]])->all();
        $this->put(route('dashboard.barberia.barberos.update', $luis), ['name' => 'Luis', 'own_hours' => 1, 'days' => $days])->assertSessionHasNoErrors();
        $this->assertTrue($luis->fresh()->own_hours);
        $this->assertSame(5, $luis->hours()->count());

        // Saving the shop's hours keeps Luis's own schedule.
        $shop = collect([1, 2, 3, 4, 5, 6])->mapWithKeys(fn ($d) => [$d => ['open' => 1, 'windows' => [['opens' => '09:00', 'closes' => '19:00']]]])->all();
        $this->put(route('dashboard.barberia.horario.update'), ['days' => $shop])->assertSessionHasNoErrors();
        $this->assertSame(5, $luis->hours()->count());
        $this->assertSame([], $this->slots($luis->id), 'Monday is not one of Luis\'s days');
        $this->assertSame('09:00', $this->slots($ana->id)[0]);

        // A day off just for Ana from Horario y reservas.
        $this->post(route('dashboard.barberia.horario.blocks.store'), ['kind' => 'closed', 'date' => '2026-12-15', 'all_day' => 1, 'barber_id' => $ana->id])->assertSessionHasNoErrors();
        $this->assertSame([], $this->slots($ana->id, '2026-12-15'));
        $this->assertSame('14:00', $this->slots(null, '2026-12-15')[0], 'Luis still works on Tuesday');

        // Ana has an upcoming appointment: she can't be removed, only paused.
        $this->delete(route('dashboard.barberia.barberos.destroy', $ana))->assertSessionHas('error');
        $this->assertNotNull($ana->fresh());
    }

    public function test_the_agenda_filters_by_barber_books_with_one_and_hands_an_appointment_over(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis', 'sort_order' => 1]);
        $this->actingAs($this->owner)->post(route('dashboard.barberia.citas.store'), [
            'service_id' => $this->cut->id, 'date' => '2026-12-14', 'time' => '16:00', 'name' => 'Pepe', 'source' => 'local', 'deposit' => 'waived', 'barber_id' => $luis->id,
        ])->assertSessionHasNoErrors();
        $cita = Appointment::firstWhere('customer_name', 'Pepe');
        $this->assertSame($luis->id, $cita->barber_id);

        $this->get(route('dashboard.barberia.agenda.index', ['fecha' => '2026-12-14']))->assertOk()
            ->assertSee('Todo el equipo')->assertSee('Tu equipo hoy')->assertSee('Pasar a…');
        $this->get(route('dashboard.barberia.agenda.index', ['fecha' => '2026-12-14', 'barbero' => $ana->id]))->assertOk()
            ->assertSee('Agenda de Ana')->assertDontSee('Pepe');

        $this->getJson(route('dashboard.barberia.agenda.slots', ['servicio' => $this->cut->id, 'fecha' => '2026-12-14', 'barbero' => $luis->id]))
            ->assertOk()->assertJsonMissing(['16:00']);

        $this->patch(route('dashboard.barberia.citas.update', $cita), ['action' => 'reassign', 'barber_id' => $ana->id])->assertSessionHas('success');
        $this->assertSame($ana->id, $cita->fresh()->barber_id);
    }

    public function test_customers_pick_a_barber_or_anyone_on_the_page(): void
    {
        $ana = Barber::create(['store_id' => $this->store->id, 'name' => 'Ana', 'specialty' => 'Fades']);
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis', 'sort_order' => 1]);
        $this->store->update(['status' => 'active']);

        $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('Elige a tu')->assertSee('Reservar con Ana')->assertSee('¿Con quién?');

        $base = '/tienda/' . $this->store->slug . '/reservas';
        $days = $this->getJson("$base/dias?servicio={$this->cut->id}&barbero={$luis->id}")->assertOk()->json('days');
        $this->assertSame('10:00', $days[0]['times'][0]);

        $customer = $this->customer();
        $this->actingAs($customer)->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-14', 'hora' => '15:00', 'barbero' => $luis->id])
            ->assertCreated()->assertJsonPath('appointment.barber', 'Luis');
        $this->actingAs($this->customer('+51911222333'))->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-14', 'hora' => '15:00', 'barbero' => $luis->id])
            ->assertStatus(422)->assertJsonPath('message', 'Ese barbero ya no está libre a esa hora. Elige otra hora o reserva con «Cualquiera».');
        $this->actingAs($this->customer('+51911222444'))->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-14', 'hora' => '15:00'])
            ->assertCreated()->assertJsonPath('appointment.barber', 'Ana');
    }

    public function test_a_single_barber_shop_shows_no_picker(): void
    {
        $this->get(route('store.show', $this->store->slug))->assertOk()->assertDontSee('Reservar con')->assertDontSee('Elige a tu <span class="metal">barbero</span>', false);
        Barber::create(['store_id' => $this->store->id, 'name' => 'Ana']);
        $this->get(route('store.show', $this->store->slug))->assertOk()->assertDontSee('Reservar con Ana');
    }

    public function test_the_whatsapp_notice_says_who_cuts(): void
    {
        $luis = Barber::create(['store_id' => $this->store->id, 'name' => 'Luis']);
        Barber::create(['store_id' => $this->store->id, 'name' => 'Ana', 'sort_order' => 1]);
        $appointment = $this->book($luis->id, '15:00');

        $text = app(\App\Services\Barbershop\LinkedWhatsapp::class)->compose($appointment->fresh(), \App\Services\Barbershop\LinkedWhatsapp::CONFIRMED);
        $this->assertStringContainsString('Corte clásico con Luis', $text);
    }
}
