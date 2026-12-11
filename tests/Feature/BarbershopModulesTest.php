<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Configuración → Módulos for a barbershop: the booking page is the base; products, register and Meta's WhatsApp are optional. */
class BarbershopModulesTest extends TestCase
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
        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber-test', 'status' => 'active',
            'template_name' => 'soft-market', 'category' => 'barberia']);
        $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30]);
        Product::create(['store_id' => $this->store->id, 'name' => 'Cera mate', 'slug' => 'cera-mate', 'price' => 25, 'stock' => 10, 'is_active' => true, 'is_featured' => true]);
    }

    private function menu(): string
    {
        return $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()->getContent();
    }

    public function test_a_new_barbershop_starts_with_only_what_it_needs(): void
    {
        $store = $this->store->fresh();
        $this->assertSame([Store::MODE_ONLINE, false, false], [$store->mode(), $store->hasCrm(), $store->sellsProducts()]);

        $menu = $this->menu();
        foreach (['Agenda', 'Servicios', 'Horario y reservas', 'Club', 'Promociones', 'Fotos y videos'] as $item) {
            $this->assertStringContainsString($item, $menu);
        }
        foreach ([route('dashboard.productos.index'), route('dashboard.inventario.index'), route('dashboard.pedidos.index'), route('dashboard.whatsapp.index')] as $hidden) {
            $this->assertStringNotContainsString('href="' . $hidden . '"', $menu);
        }
        $this->get(route('store.show', $this->store->slug))->assertOk()->assertDontSee('Cera mate');
    }

    public function test_the_modules_page_has_the_barbershop_base_and_optional_modules(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard.modules.edit'))->assertOk()
            ->assertSee('Barbería · Reservas y agenda')->assertSee('siempre está encendido')
            ->assertSee('Venta de productos')->assertSee('Caja (punto de venta)')->assertSee('WhatsApp Business (Meta) y seguimientos')
            ->assertDontSee('Abrir tienda virtual');
    }

    public function test_switching_on_products_register_and_whatsapp_business(): void
    {
        $this->actingAs($this->owner)->put(route('dashboard.modules.update'), ['products' => '1', 'pos' => '1', 'crm' => '1'])
            ->assertRedirect(route('dashboard.modules.edit'))->assertSessionHas('success');

        $store = $this->store->fresh();
        $this->assertSame([Store::MODE_BOTH, true, true, true], [$store->mode(), $store->hasCrm(), $store->sellsProducts(), $store->hasStorefront()]);
        $menu = $this->menu();
        $this->assertStringContainsString('href="' . route('dashboard.productos.index') . '"', $menu);
        $this->assertStringContainsString('href="' . route('dashboard.pos.index') . '"', $menu);
        $this->get(route('store.show', $this->store->slug))->assertOk()->assertSee('Cera mate');

        // Everything off again: the booking page stays.
        $this->actingAs($this->owner)->put(route('dashboard.modules.update'), [])->assertSessionHasNoErrors();
        $store = $this->store->fresh();
        $this->assertSame([Store::MODE_ONLINE, false, false, true], [$store->mode(), $store->hasCrm(), $store->sellsProducts(), $store->hasStorefront()]);
        $this->actingAs($this->owner)->get(route('dashboard.pos.index'))->assertRedirect(route('dashboard.index'));
    }

    public function test_saving_the_booking_rules_keeps_the_modules(): void
    {
        $this->actingAs($this->owner)->put(route('dashboard.modules.update'), ['products' => '1']);
        $this->actingAs($this->owner)->put(route('dashboard.barberia.horario.settings'), [
            'capacity' => 2, 'slot_minutes' => 15, 'min_notice_minutes' => 30, 'max_days_ahead' => 14, 'hold_minutes' => 20,
        ])->assertSessionHasNoErrors();

        $store = $this->store->fresh();
        $this->assertTrue($store->sellsProducts());
        $this->assertSame(15, $store->bookingSetting('slot_minutes'));
    }

    public function test_other_stores_are_unchanged(): void
    {
        $store = Store::create(['user_id' => $this->owner->id, 'name' => 'Ferretería', 'slug' => 'ferre-test', 'status' => 'active', 'category' => 'moda']);
        $this->assertSame([Store::MODE_BOTH, true, true], [$store->fresh()->mode(), $store->fresh()->hasCrm(), $store->fresh()->sellsProducts()]);
    }
}
