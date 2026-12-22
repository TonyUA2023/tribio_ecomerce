<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The cover of a barbershop page: photos marked «Usar en portada» in Galería become background slides. */
class BarbershopHeroSlidesTest extends TestCase
{
    use RefreshDatabase;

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
        $owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $owner->id, 'name' => 'Los Pibes', 'slug' => 'los-pibes', 'status' => 'active']);
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
    }

    public function test_without_cover_photos_the_classic_cover_stays(): void
    {
        $this->store->galleryItems()->create(['image_path' => 'stores/1/gallery/fade.webp', 'type' => 'photo', 'is_active' => true]);

        $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertDontSee('class="hero-slides"', false)->assertDontSee('class="hero-bars"', false)->assertSee('class="hero-art"', false);
    }

    public function test_cover_photos_become_slides_in_their_order_up_to_six(): void
    {
        foreach (range(1, 8) as $n) {
            $this->store->galleryItems()->create(['image_path' => "stores/1/gallery/cover-{$n}.webp", 'type' => 'hero', 'sort_order' => 9 - $n, 'is_active' => true]);
        }
        $this->store->galleryItems()->create(['image_path' => 'stores/1/gallery/hidden.webp', 'type' => 'hero', 'sort_order' => 0, 'is_active' => false]);

        $html = $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('has-slides', false)->assertSee('class="hero-bars"', false)->assertSee('Ver foto 6 de 6')
            ->assertDontSee('Ver foto 7 de')->assertDontSee('hidden.webp')->getContent();

        // Only the slides block, in the panel's order (sort_order): cover-8 first, cover-1 and cover-2 left out.
        $start = strpos($html, 'class="hero-slides"');
        $slides = substr($html, $start, strpos($html, 'class="hero-nav', $start) - $start);
        $this->assertSame(6, substr_count($slides, '<img'));
        $this->assertLessThan(strpos($slides, 'cover-7.webp'), strpos($slides, 'cover-8.webp'));
        $this->assertStringNotContainsString('cover-1.webp', $slides);
        $this->assertStringNotContainsString('cover-2.webp', $slides);
    }

    public function test_one_cover_photo_has_no_controls(): void
    {
        $this->store->galleryItems()->create(['image_path' => 'stores/1/gallery/solo.webp', 'type' => 'hero', 'is_active' => true]);

        $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('has-slides', false)->assertSee('solo.webp')->assertDontSee('class="hero-bars"', false);
    }
}
