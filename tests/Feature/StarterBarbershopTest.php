<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\StarterBarbershop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** A barbershop opened by command or deploy: bookable at once, with the standard (noir) design. */
class StarterBarbershopTest extends TestCase
{
    use RefreshDatabase;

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
    }

    public function test_it_opens_a_bookable_barbershop_for_a_new_owner_with_the_standard_design(): void
    {
        $result = app(StarterBarbershop::class)->provision('JStackInfo@Gmail.com ', 'JStack Barbería', 'jstack-barberia', ['owner_name' => 'JStack']);

        $this->assertTrue($result['user_created']);
        $this->assertTrue($result['store_created']);
        $user = $result['user'];
        $store = $result['store']->fresh();
        $this->assertSame('jstackinfo@gmail.com', $user->email);
        $this->assertSame(User::ROLE_STORE_OWNER, $user->role);
        $this->assertSame($store->id, (int) $user->fresh()->current_store_id);
        $this->assertTrue($store->isBarbershop());
        $this->assertSame('active', $store->status);
        $this->assertSame(6, $store->barberServices()->active()->count());
        $this->assertSame(7, $store->barberHours()->count());

        $this->get(route('store.show', 'jstack-barberia'))->assertOk()
            ->assertSee('data-theme="noir"', false)
            ->assertSee('Playfair+Display', false)
            ->assertDontSee('Bebas+Neue', false)
            ->assertSee('JStack Barbería')
            ->assertSee('Corte + Barba')
            ->assertSee('class="emblem"', false)
            ->assertSee('Llega y luce impecable');

        // Live: the days endpoint offers dates to book.
        $days = $this->getJson(route('store.show', 'jstack-barberia') . '/reservas/dias?servicio=' . $store->barberServices()->first()->id)->assertOk()->json('days');
        $this->assertNotEmpty(array_filter($days, fn ($day) => $day['slots'] > 0));
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $starter = app(StarterBarbershop::class);
        $first = $starter->provision('jstackinfo@gmail.com', 'JStack Barbería', 'jstack-barberia');
        $first['store']->barberServices()->first()->update(['price' => 99]);

        $again = $starter->provision('jstackinfo@gmail.com', 'JStack Barbería', 'jstack-barberia');

        $this->assertFalse($again['store_created']);
        $this->assertFalse($again['user_created']);
        $this->assertSame($first['store']->id, $again['store']->id);
        $this->assertSame(1, Store::where('slug', 'jstack-barberia')->count());
        $this->assertSame(6, $again['store']->barberServices()->count());
        $this->assertSame(99.0, (float) $again['store']->barberServices()->orderBy('sort_order')->first()->price);
    }

    public function test_an_existing_account_keeps_its_data_and_becomes_owner(): void
    {
        $customer = User::factory()->create(['email' => 'jstackinfo@gmail.com', 'role' => User::ROLE_CLIENTE, 'name' => 'Jhon']);

        $result = app(StarterBarbershop::class)->provision('jstackinfo@gmail.com', 'JStack Barbería', 'jstack-barberia');

        $this->assertFalse($result['user_created']);
        $this->assertSame($customer->id, $result['store']->user_id);
        $this->assertSame(User::ROLE_STORE_OWNER, $customer->fresh()->role);
        $this->assertSame('Jhon', $customer->fresh()->name);
    }

    public function test_an_owner_working_in_another_store_stays_there(): void
    {
        $owner = User::factory()->create(['email' => 'jstackinfo@gmail.com', 'role' => User::ROLE_STORE_OWNER]);
        $other = Store::create(['user_id' => $owner->id, 'name' => 'Otra tienda', 'slug' => 'otra-tienda', 'status' => 'active']);
        $owner->forceFill(['current_store_id' => $other->id])->save();

        app(StarterBarbershop::class)->provision('jstackinfo@gmail.com', 'JStack Barbería', 'jstack-barberia');

        $this->assertSame($other->id, (int) $owner->fresh()->current_store_id);
        $this->assertSame(2, $owner->stores()->count());
    }

    public function test_it_refuses_admins_and_slugs_of_other_owners(): void
    {
        User::factory()->create(['email' => 'admin@example.com', 'role' => User::ROLE_SUPER_ADMIN]);
        $someone = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        Store::create(['user_id' => $someone->id, 'name' => 'Ocupada', 'slug' => 'ocupada', 'status' => 'active']);

        try {
            app(StarterBarbershop::class)->provision('admin@example.com', 'Admin Barber');
            $this->fail('An admin account cannot own a store.');
        } catch (RuntimeException) {
        }
        try {
            app(StarterBarbershop::class)->provision('nuevo@example.com', 'Ocupada');
            $this->fail('A slug of another owner is not taken over.');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, Store::where('category', Store::CATEGORY_BARBERSHOP)->count());
        $this->assertNull(User::where('email', 'nuevo@example.com')->first());
    }

    public function test_the_command_creates_it(): void
    {
        $this->artisan('tribio:create-barbershop', ['email' => 'lucho@example.com', 'store_name' => 'Don Lucho Barbería', '--city' => 'Huancayo'])
            ->expectsOutputToContain('Listo: Don Lucho Barbería')
            ->assertSuccessful();

        $store = Store::where('slug', 'don-lucho-barberia')->firstOrFail();
        $this->assertSame('Huancayo', $store->city);
        $this->assertSame('lucho@example.com', $store->user->email);

        $this->artisan('tribio:create-barbershop', ['email' => 'lucho@example.com', 'store_name' => 'Don Lucho Barbería'])
            ->expectsOutputToContain('Nothing to do')
            ->assertSuccessful();
    }

    public function test_the_deploy_migration_opens_the_jstack_barbershop(): void
    {
        $migration = require database_path('migrations/2026_12_16_100000_create_jstack_barbershop.php');

        $migration->up(); // the test suite is skipped
        $this->assertNull(Store::where('slug', 'jstack-barberia')->first());

        $this->app['env'] = 'production';
        $migration->up();
        $migration->up();

        $store = Store::where('slug', 'jstack-barberia')->firstOrFail();
        $this->assertSame('jstackinfo@gmail.com', $store->user->email);
        $this->assertSame(6, $store->barberServices()->count());
    }

    public function test_majestic_keeps_its_own_blue_design(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $store = Store::create(['user_id' => $owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active', 'category' => Store::CATEGORY_BARBERSHOP]);
        $store->forceFill(['build_mode' => 'custom_code'])->save();

        $this->get(route('store.show', 'majestic-barber'))->assertOk()
            ->assertSee('data-theme="majestic"', false)
            ->assertSee('Bebas+Neue', false)
            ->assertDontSee('Playfair+Display', false)
            ->assertSee('MAJESTIC')
            ->assertSee('Llega y luce majestuoso');
    }
}
