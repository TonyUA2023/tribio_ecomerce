<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Availability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The barbershop panel's own look and its agenda home, plus the owner's notice on a page still in example mode. */
class BarbershopDashboardDesignTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Store $store;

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
        $this->travelTo(Availability::now()->setTime(15, 0)->setTimezone(config('app.timezone')));
        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER, 'name' => 'Jordan Rivas']);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-design-test', 'status' => 'active',
            'template_name' => 'soft-market', 'category' => 'barberia']);
        foreach (range(0, 6) as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
    }

    private function appointment(string $time, string $name, string $status, string $service = 'Corte clásico', int $minutes = 60): Appointment
    {
        [$h, $m] = explode(':', $time);
        $start = Availability::now()->startOfDay()->setTime((int) $h, (int) $m);

        return Appointment::forceCreate([
            'store_id' => $this->store->id, 'customer_name' => $name, 'customer_phone' => '51987654321', 'service_name' => $service,
            'duration_minutes' => $minutes, 'starts_at' => $start->setTimezone(config('app.timezone')),
            'ends_at' => $start->addMinutes($minutes)->setTimezone(config('app.timezone')),
            'status' => $status, 'source' => 'web', 'price' => 30, 'deposit_amount' => 0,
        ]);
    }

    public function test_barbershops_get_their_own_theme_and_other_stores_do_not(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('barber-theme', false)->assertSee('Buenas tardes, Jordan');

        $other = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        Store::create(['user_id' => $other->id, 'name' => 'Tienda', 'slug' => 'tienda-design-test', 'status' => 'active', 'template_name' => 'soft-market']);
        $this->actingAs($other)->get(route('dashboard.productos.index'))->assertOk()->assertDontSee('barber-theme', false);
    }

    public function test_the_agenda_shows_the_day_at_a_glance(): void
    {
        $this->appointment('10:00', 'Mario Díaz', Appointment::COMPLETED);
        $this->appointment('14:30', 'Diego Morales', Appointment::IN_SERVICE, 'Corte + Barba');
        $this->appointment('16:00', 'Carlos Ramos', Appointment::CONFIRMED);
        $this->appointment('17:00', 'Kevin Torres', Appointment::CANCELLED);

        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('Abierto · cierra 20:00')
            // 3 h booked (the cancelled one does not count) out of 10 h open.
            ->assertSee('30%')->assertSee('3 h reservadas de 10 h')
            ->assertSee('En el sillón')->assertSee('Luego: Carlos Ramos a las 16:00')
            ->assertSeeInOrder(['Diego Morales', 'Ahora · 15:00', 'Carlos Ramos'])
            ->assertSee('Servicios del día')->assertSee('S/ 90.00 en citas de hoy')
            ->assertSee('No vinieron');
    }

    public function test_the_next_client_and_an_empty_day(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('Sin citas para este día')->assertSee('Sin más citas');

        $this->appointment('16:00', 'Carlos Ramos', Appointment::CONFIRMED);
        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('Próximo cliente')->assertSee('bbCountdown(', false);
    }

    public function test_no_product_search_for_a_barbershop_that_sells_no_products(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()->assertDontSee('Buscar en tus productos');
    }

    public function test_the_owner_is_told_when_the_page_is_still_in_example_mode(): void
    {
        $page = route('store.show', $this->store->slug);
        $this->get($page)->assertOk()->assertDontSee('Tu página está en modo de ejemplo')->assertDontSee('alert(', false);
        $this->actingAs($this->owner)->get($page)->assertOk()->assertSee('Tu página está en modo de ejemplo');

        $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30]);
        $this->actingAs($this->owner)->get($page)->assertOk()->assertDontSee('Tu página está en modo de ejemplo');
    }

    public function test_the_address_is_set_in_contact_and_shown_with_the_map(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.store.contact'))->assertOk()->assertSee('Dirección del local');
        $this->post(route('dashboard.store.contact.update'), ['whatsapp_phone' => '+51 987 654 321', 'address' => 'Av. Arequipa 1234', 'city' => 'Lima',
            'instagram_url' => '@majesticbarber', 'facebook_url' => 'facebook.com/majestic'])->assertSessionHasNoErrors();
        $store = $this->store->fresh();
        $this->assertSame('Av. Arequipa 1234', $store->address);
        $this->assertSame('51987654321', $store->whatsapp_phone);
        $this->assertSame('https://instagram.com/majesticbarber', $store->instagram_url);
        $this->assertSame('https://facebook.com/majestic', $store->facebook_url);

        $this->get(route('store.show', $this->store->slug))->assertOk()->assertSee('Av. Arequipa 1234, Lima')->assertSee('Cómo llegar');
    }

    public function test_business_details_keep_only_the_basics_and_no_page_wipes_another(): void
    {
        $this->store->update(['whatsapp_phone' => '51911111111', 'address' => 'Jr. Lima 1', 'custom_domain' => 'majestic.pe',
            'enabled_countries' => ['PE', 'US'], 'country_shipping_costs' => ['US' => 30], 'national_shipping_cost' => 12]);

        $this->actingAs($this->owner)->get(route('dashboard.store.edit'))->assertOk()
            ->assertSee('Lo principal')->assertSee('Logo y portada')
            ->assertDontSee('name="whatsapp_phone"', false)->assertDontSee('name="address"', false)
            ->assertDontSee('Pasarela de Pago')->assertDontSee('name="national_shipping_cost"', false)
            ->assertDontSee('name="custom_domain"', false)->assertDontSee('name="build_mode"', false)
            ->assertSee(route('dashboard.store.contact'))->assertSee(route('dashboard.store.advanced'));

        $this->post(route('dashboard.store.update'), ['name' => 'Majestic Barber', 'category' => 'barberia'])->assertSessionHasNoErrors();
        $this->post(route('dashboard.store.contact.update'), ['whatsapp_phone' => '51922222222', 'address' => 'Jr. Lima 1'])->assertSessionHasNoErrors();

        $store = $this->store->fresh();
        $this->assertSame('Majestic Barber', $store->name);
        $this->assertSame('51922222222', $store->whatsapp_phone);
        $this->assertSame('majestic.pe', $store->custom_domain);
        $this->assertSame(['PE', 'US'], $store->enabled_countries);
        $this->assertEquals(['US' => 30], $store->country_shipping_costs);
        $this->assertEquals(12, $store->national_shipping_cost);

        // A barbershop's advanced page is just the domain.
        $this->get(route('dashboard.store.advanced'))->assertOk()->assertSee('Dominio propio')
            ->assertDontSee('Ventas por encargo')->assertDontSee('name="is_multilanguage_enabled"', false);
        $this->post(route('dashboard.store.advanced.update'), ['custom_domain' => 'https://www.majesticbarber.pe/'])->assertSessionHasNoErrors();
        $this->assertSame('www.majesticbarber.pe', $this->store->fresh()->custom_domain);
        $this->assertSame('51922222222', $this->store->fresh()->whatsapp_phone);
    }
}
