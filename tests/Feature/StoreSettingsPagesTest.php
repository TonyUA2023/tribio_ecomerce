<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mi tienda is split into short pages that each save only their own fields:
 * basics (Mi tienda), Contacto y redes, Dominio y avanzado, and the shipping rules in Zonas de envío.
 */
class StoreSettingsPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => array_values(array_filter(glob(database_path('migrations/*.php')),
            fn ($path) => !str_ends_with($path, '2026_09_11_182936_update_role_column_in_users_table.php'))), '--realpath' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function shop(array $attributes = []): array
    {
        $owner = User::factory()->create(['role' => 'store_owner']);
        $store = Store::create($attributes + [
            'user_id' => $owner->id, 'name' => 'Tienda Sol', 'slug' => 'tienda-sol', 'status' => 'active',
            'template_name' => 'soft-market', 'category' => 'moda',
        ]);

        return [$owner, $store];
    }

    public function test_shipping_rules_live_in_zonas_de_envio_and_save_without_touching_the_rest(): void
    {
        [$owner, $store] = $this->shop(['whatsapp_phone' => '51911111111', 'made_to_order_enabled' => true, 'is_multilanguage_enabled' => true]);

        $this->actingAs($owner)->get(route('dashboard.shipping.index'))->assertOk()
            ->assertSee('Dónde vendes y cuánto cobras')->assertSee('name="national_shipping_cost"', false)
            ->assertSee('Envío gratis')->assertSee('Descuento por volumen');

        $this->post(route('dashboard.shipping.settings'), [
            'enabled_countries' => ['US', 'MX'],
            'national_shipping_cost' => '10',
            'country_shipping_costs' => ['US' => '25.5', 'MX' => '', 'CO' => '40'],
            'is_express_shipping_enabled' => '1', 'express_shipping_cost' => '15',
            'free_shipping_enabled' => '1', 'free_shipping_min_amount' => '150',
        ])->assertSessionHasNoErrors();

        $store->refresh();
        $this->assertEqualsCanonicalizing(['PE', 'US', 'MX'], $store->enabled_countries);
        $this->assertEquals(['US' => 25.5], $store->country_shipping_costs, 'Only enabled countries with a value keep a rate');
        $this->assertEquals(10, $store->national_shipping_cost);
        $this->assertTrue((bool) $store->is_express_shipping_enabled);
        $this->assertEquals(150, $store->free_shipping_min_amount);
        $this->assertNull($store->free_shipping_min_quantity);
        $this->assertNull($store->bulk_discount_min_quantity);
        // Untouched: they belong to other pages.
        $this->assertSame('51911111111', $store->whatsapp_phone);
        $this->assertTrue((bool) $store->made_to_order_enabled);
        $this->assertTrue((bool) $store->is_multilanguage_enabled);

        // Emptying the national rate means "use the zones" (NULL), not "free" (0).
        $this->post(route('dashboard.shipping.settings'), ['national_shipping_cost' => ''])->assertSessionHasNoErrors();
        $this->assertNull($store->fresh()->national_shipping_cost);
        $this->assertSame(['PE'], $store->fresh()->enabled_countries);
    }

    public function test_saving_the_basics_keeps_shipping_and_advanced_settings(): void
    {
        [$owner, $store] = $this->shop([
            'enabled_countries' => ['PE', 'US'], 'national_shipping_cost' => 9, 'is_express_shipping_enabled' => true,
            'made_to_order_enabled' => true, 'is_multilanguage_enabled' => true, 'custom_domain' => 'sol.pe',
        ]);

        $this->actingAs($owner)->get(route('dashboard.store.edit'))->assertOk()
            ->assertSee('Lo principal')->assertDontSee('Tarifas de Envío')->assertDontSee('Modo de Venta y Pasarela de Pago')
            ->assertDontSee('name="contact_email"', false);

        $this->post(route('dashboard.store.update'), ['name' => 'Tienda Sol 2', 'category' => 'moda'])->assertSessionHasNoErrors();

        $store->refresh();
        $this->assertSame('Tienda Sol 2', $store->name);
        $this->assertSame(['PE', 'US'], $store->enabled_countries);
        $this->assertEquals(9, $store->national_shipping_cost);
        $this->assertTrue((bool) $store->is_express_shipping_enabled);
        $this->assertTrue((bool) $store->made_to_order_enabled);
        $this->assertTrue((bool) $store->is_multilanguage_enabled);
        $this->assertSame('sol.pe', $store->custom_domain);
    }

    public function test_advanced_options_save_only_what_the_page_shows(): void
    {
        [$owner, $store] = $this->shop(['national_shipping_cost' => 9, 'build_mode' => 'builder']);

        $this->actingAs($owner)->get(route('dashboard.store.advanced'))->assertOk()
            ->assertSee('Dominio propio')->assertSee('Ventas por encargo')->assertSee('Español e inglés')
            ->assertDontSee('name="build_mode"', false)->assertDontSee('Distribuidores');

        $this->post(route('dashboard.store.advanced.update'), [
            'custom_domain' => 'http://Sol.pe/inicio', 'made_to_order_enabled' => '1', 'deposit_percent' => '50', 'build_mode' => 'custom_code',
        ])->assertSessionHasNoErrors();

        $store->refresh();
        $this->assertSame('sol.pe', $store->custom_domain);
        $this->assertTrue((bool) $store->made_to_order_enabled);
        $this->assertSame(50, (int) $store->deposit_percent);
        $this->assertFalse((bool) $store->is_multilanguage_enabled);
        $this->assertSame('builder', $store->build_mode, 'Build mode is a developer setting the owner does not see');
        $this->assertEquals(9, $store->national_shipping_cost);
    }

    public function test_contact_and_redes_has_its_own_menu_entry(): void
    {
        [$owner] = $this->shop();

        $this->actingAs($owner)->get(route('dashboard.store.contact'))->assertOk()
            ->assertSee('Contacto y redes')->assertSee('name="whatsapp_phone"', false)->assertSee('name="instagram_url"', false)
            ->assertSee(route('dashboard.store.contact'));

        $this->post(route('dashboard.store.contact.update'), ['instagram_url' => 'no es un enlace válido'])->assertSessionHasErrors('instagram_url');
    }
}
