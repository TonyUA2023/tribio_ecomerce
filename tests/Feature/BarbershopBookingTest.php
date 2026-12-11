<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Availability;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\BookingException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 1 of the barbershop vertical: services, schedule, time off and taking slots without double booking. */
class BarbershopBookingTest extends TestCase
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
        // Monday 14 Dec 2026, 08:00 in Lima (13:00 UTC).
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 8, 0, 0, 'America/Lima'));

        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        // Yape set up in "Cobros en línea": without any way to collect, no deposit is asked.
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP, 'manual_payments' => ['yape' => ['enabled' => true, 'phone' => '987111222', 'holder' => 'Majestic']]])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create([
            'name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30, 'deposit_type' => 'fixed', 'deposit_value' => 10,
        ]);
    }

    private function slots(string $date, ?BarberService $service = null): array
    {
        return app(Availability::class)->slots($this->store->fresh('barberHours'), $service ?? $this->cut, Availability::day($date));
    }

    private function customer(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => '+51987654321']);
        $user->forceFill(['terms_accepted_at' => now()])->save();

        return $user;
    }

    public function test_slots_follow_the_weekly_hours_and_the_minimum_notice(): void
    {
        $monday = $this->slots('2026-12-14');
        $this->assertSame('10:00', $monday[0]);
        $this->assertSame('19:30', end($monday));
        $this->assertCount(20, $monday);
        $this->assertSame([], $this->slots('2026-12-13'), 'Sunday is closed');

        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 12, 10, 0, 'America/Lima'));
        $this->assertSame('13:30', $this->slots('2026-12-14')[0], 'one hour of notice from 12:10');
    }

    public function test_a_long_service_only_fits_where_it_ends_before_closing(): void
    {
        $combo = $this->store->barberServices()->create(['name' => 'Corte + Barba', 'duration_minutes' => 60, 'price' => 45]);

        $this->assertSame('19:00', last($this->slots('2026-12-14', $combo)));
    }

    public function test_time_off_and_extra_hours_change_the_free_slots(): void
    {
        $tz = config('app.timezone');
        $this->store->barberTimeBlocks()->create([
            'kind' => 'closed', 'weekly' => true,
            'starts_at' => Availability::at('2026-12-14', '13:00')->setTimezone($tz), 'ends_at' => Availability::at('2026-12-14', '15:00')->setTimezone($tz),
        ]);
        $this->store->barberTimeBlocks()->create([
            'kind' => 'open',
            'starts_at' => Availability::at('2026-12-20', '10:00')->setTimezone($tz), 'ends_at' => Availability::at('2026-12-20', '12:00')->setTimezone($tz),
        ]);

        foreach (['2026-12-14', '2026-12-21'] as $monday) {
            $slots = $this->slots($monday);
            $this->assertContains('12:30', $slots);
            $this->assertNotContains('13:00', $slots);
            $this->assertNotContains('14:30', $slots);
            $this->assertContains('15:00', $slots);
        }
        $this->assertContains('13:00', $this->slots('2026-12-15'), 'the weekly block is only on Mondays');
        $this->assertSame(['10:00', '10:30', '11:00', '11:30'], $this->slots('2026-12-20'), 'extra hours on a closed Sunday');
    }

    public function test_a_slot_cannot_be_taken_twice_unless_there_is_room_for_two(): void
    {
        $booking = app(Booking::class);
        $first = $booking->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
        $this->assertSame(Appointment::PENDING_PAYMENT, $first->status);
        $this->assertNotContains('16:00', $this->slots('2026-12-15'));

        try {
            $booking->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
            $this->fail('double booking must be refused');
        } catch (BookingException $e) {
            $this->assertStringContainsString('ya no está disponible', $e->getMessage());
        }

        $this->store->update(['booking_settings' => ['capacity' => 2]]);
        $second = $booking->bookOnline($this->store->fresh(), $this->cut, '2026-12-15', '16:00', $this->customer());
        $this->assertSame('2026-12-15 21:00:00', $second->starts_at->format('Y-m-d H:i:s'), 'stored in UTC');
    }

    public function test_an_unpaid_hold_frees_the_slot_when_it_runs_out(): void
    {
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $this->customer());
        $this->assertNotContains('16:00', $this->slots('2026-12-15'));

        $this->travel(16)->minutes();
        $this->assertContains('16:00', $this->slots('2026-12-15'));
    }

    public function test_a_shop_that_cannot_collect_online_confirms_without_deposit(): void
    {
        $this->store->forceFill(['manual_payments' => null])->save();

        $appointment = app(Booking::class)->bookOnline($this->store->fresh(), $this->cut, '2026-12-15', '11:00', $this->customer());

        $this->assertSame(Appointment::CONFIRMED, $appointment->status);
        $this->assertSame('0.00', $appointment->deposit_amount);
    }

    public function test_a_service_without_deposit_is_confirmed_at_once(): void
    {
        $this->cut->update(['deposit_value' => 0]);

        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut->fresh(), '2026-12-15', '11:00', $this->customer());

        $this->assertSame(Appointment::CONFIRMED, $appointment->status);
        $this->assertNull($appointment->hold_expires_at);
    }

    public function test_the_barber_can_book_a_walk_in_and_overbook_on_purpose(): void
    {
        $booking = app(Booking::class);
        $start = Availability::at('2026-12-14', '18:00');
        $booking->bookAtShop($this->store, $this->cut, $start, ['name' => 'Cliente del local', 'phone' => '+51911111111'], $this->owner, deposit: 'paid', depositMethod: 'yape');

        $this->expectException(BookingException::class);
        try {
            $booking->bookAtShop($this->store, $this->cut, $start, ['name' => 'Otro'], $this->owner);
        } finally {
            $extra = $booking->bookAtShop($this->store, $this->cut, $start, ['name' => 'Otro'], $this->owner, overbook: true);
            $this->assertSame(Appointment::CONFIRMED, $extra->status);
            $this->assertSame(2, Appointment::count());
        }
    }

    public function test_the_public_booking_api(): void
    {
        $base = route('store.show', $this->store->slug) . '/reservas';

        $this->getJson("$base/dias?servicio={$this->cut->id}")->assertOk()
            ->assertJsonPath('days.0.date', '2026-12-14')->assertJsonPath('days.0.slots', 20);
        $this->getJson("$base/horarios?servicio={$this->cut->id}&fecha=2026-12-15")->assertOk()->assertJsonCount(20, 'slots');

        $this->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])
            ->assertStatus(401)->assertJsonPath('code', 'login');

        $incomplete = User::factory()->create(['role' => User::ROLE_CLIENTE, 'phone' => null]);
        $this->actingAs($incomplete)->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])
            ->assertStatus(409)->assertJsonPath('code', 'profile');

        $this->actingAs($this->customer())->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])
            ->assertCreated()
            ->assertJsonPath('appointment.status', Appointment::PENDING_PAYMENT)
            ->assertJsonPath('appointment.time', '16:00')
            ->assertJsonPath('appointment.deposit', 10);

        $this->actingAs($this->customer())->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])
            ->assertStatus(422)->assertJsonPath('code', 'slot');
        $this->getJson("$base/horarios?servicio={$this->cut->id}&fecha=2026-12-15")->assertJsonCount(19, 'slots');
    }

    public function test_the_day_picker_brings_every_days_times_in_one_answer_and_few_queries(): void
    {
        $tz = config('app.timezone');
        $this->store->barberTimeBlocks()->create([
            'kind' => 'closed', 'weekly' => true,
            'starts_at' => Availability::at('2026-12-15', '13:00')->setTimezone($tz), 'ends_at' => Availability::at('2026-12-15', '15:00')->setTimezone($tz),
        ]);
        $this->store->barberTimeBlocks()->create([
            'kind' => 'open',
            'starts_at' => Availability::at('2026-12-20', '10:00')->setTimezone($tz), 'ends_at' => Availability::at('2026-12-20', '12:00')->setTimezone($tz),
        ]);
        app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-16', '16:00', $this->customer());

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $days = $this->getJson(route('store.show', $this->store->slug) . "/reservas/dias?servicio={$this->cut->id}")->assertOk()->json('days');
        $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        $this->assertLessThan(15, $queries, 'appointments and time blocks are read once for the 14 days, not once per day');

        $this->assertCount(14, $days);
        foreach ($days as $day) {
            $this->assertSame($this->slots($day['date']), $day['times'], "same times as the single-day lookup on {$day['date']}");
            $this->assertSame(count($day['times']), $day['slots']);
        }
        $byDate = array_column($days, 'times', 'date');
        $this->assertNotContains('16:00', $byDate['2026-12-16']);
        $this->assertNotContains('13:00', $byDate['2026-12-22'], 'the weekly block repeats');
        $this->assertSame(['10:00', '10:30', '11:00', '11:30'], $byDate['2026-12-20']);
    }

    public function test_looking_at_times_never_uses_up_the_booking_limit(): void
    {
        $base = route('store.show', $this->store->slug) . '/reservas';
        $customer = $this->customer();
        for ($i = 0; $i < 25; $i++) {
            $this->actingAs($customer)->getJson("$base/horarios?servicio={$this->cut->id}&fecha=2026-12-15")->assertOk();
        }
        $this->actingAs($customer)->getJson("$base/dias?servicio={$this->cut->id}")->assertOk();
        $this->actingAs($customer)->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])->assertCreated();

        // Booking itself keeps its own limit.
        for ($i = 0; $i < 9; $i++) {
            $this->actingAs($customer)->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])->assertStatus(422);
        }
        $this->actingAs($customer)->postJson($base, ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00'])->assertStatus(429);
    }

    public function test_hidden_services_and_other_kinds_of_store_cannot_be_booked(): void
    {
        $base = route('store.show', $this->store->slug) . '/reservas';
        $this->cut->update(['is_active' => false]);
        $this->getJson("$base/dias?servicio={$this->cut->id}")->assertNotFound();

        $shop = Store::create(['user_id' => $this->owner->id, 'name' => 'Tienda', 'slug' => 'tienda-normal', 'status' => 'active']);
        $other = $shop->barberServices()->create(['name' => 'X', 'duration_minutes' => 30, 'price' => 10]);
        $this->getJson(route('store.show', $shop->slug) . "/reservas/dias?servicio={$other->id}")->assertNotFound();
    }

    public function test_the_owner_manages_services_and_schedule_from_the_dashboard(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.barberia.servicios.index'))->assertOk()->assertSee('Corte clásico');

        $this->actingAs($this->owner)->post(route('dashboard.barberia.servicios.store'), [
            'name' => 'Degradado', 'icon' => 'clipper', 'duration_minutes' => 45, 'price' => 35,
            'deposit_type' => 'percent', 'deposit_value' => 20, 'return_after_days' => 21, 'is_active' => 1,
        ])->assertRedirect(route('dashboard.barberia.servicios.index'));
        $fade = BarberService::where('name', 'Degradado')->firstOrFail();
        $this->assertSame(7.0, $fade->depositAmount());

        $this->actingAs($this->owner)->post(route('dashboard.barberia.servicios.store'), [
            'name' => 'Caro', 'icon' => 'razor', 'duration_minutes' => 30, 'price' => 20, 'deposit_type' => 'fixed', 'deposit_value' => 50,
        ])->assertSessionHasErrors('deposit_value');

        $this->actingAs($this->owner)->get(route('dashboard.barberia.horario.edit'))->assertOk()->assertSee('Mis horas libres');
        $this->actingAs($this->owner)->put(route('dashboard.barberia.horario.update'), ['days' => [
            1 => ['open' => 1, 'windows' => [['opens' => '09:00', 'closes' => '13:00'], ['opens' => '15:00', 'closes' => '21:00']]],
            0 => ['open' => 0],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->store->barberHours()->count());
        $slots = $this->slots('2026-12-14');
        $this->assertContains('12:30', $slots);
        $this->assertNotContains('13:00', $slots);
        $this->assertContains('15:00', $slots);

        $this->actingAs($this->owner)->post(route('dashboard.barberia.horario.blocks.store'), [
            'kind' => 'closed', 'date' => '2026-12-14', 'start_time' => '16:00', 'end_time' => '18:00', 'reason' => 'Trámite',
        ])->assertSessionHasNoErrors();
        $this->assertNotContains('16:30', $this->slots('2026-12-14'));

        $this->actingAs($this->owner)->put(route('dashboard.barberia.horario.settings'), [
            'capacity' => 2, 'slot_minutes' => 15, 'min_notice_minutes' => 30, 'max_days_ahead' => 14, 'hold_minutes' => 20,
        ])->assertSessionHasNoErrors();
        $this->assertSame(15, $this->store->fresh()->bookingSetting('slot_minutes'));
    }

    public function test_barbershop_screens_stay_out_of_regular_stores(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        Store::create(['user_id' => $owner->id, 'name' => 'Tienda', 'slug' => 'tienda-x', 'status' => 'active']);

        $this->actingAs($owner)->get(route('dashboard.barberia.servicios.index'))->assertRedirect(route('dashboard.index'));
    }
}
