<?php

namespace Tests\Feature;

use App\Models\GalleryItem;
use App\Models\Store;
use App\Models\User;
use App\Services\Media\ImageOptimizer;
use App\Services\Media\VideoProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Reels (max 5 min, light, with a cover) and lighter photos. */
class BarbershopReelsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;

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
        Storage::fake('public');
        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
        $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 40]);
    }

    private function fixture(string $name, string $mime = 'video/mp4'): UploadedFile
    {
        return new UploadedFile(base_path("tests/fixtures/media/{$name}"), $name, $mime, null, true);
    }

    private function jpeg(int $width, int $height, string $name = 'foto.jpg'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        for ($i = 0; $i < 4000; $i++) {   // noise, so it weighs like a real photo
            imagefilledrectangle($image, random_int(0, $width), random_int(0, $height), random_int(0, $width), random_int(0, $height), random_int(0, 0xFFFFFF));
        }
        $path = tempnam(sys_get_temp_dir(), 'img') . '.jpg';
        imagejpeg($image, $path, 95);
        imagedestroy($image);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    public function test_a_prepared_reel_is_saved_with_its_cover_length_and_size(): void
    {
        $poster = UploadedFile::fake()->image('portada.jpg', 405, 720);
        $this->actingAs($this->owner)
            ->postJson(route('dashboard.galeria.video'), ['video' => $this->fixture('reel-3s.mp4'), 'poster' => $poster, 'title' => 'Fade con diseño'])
            ->assertCreated()
            ->assertJsonPath('redirect', route('dashboard.galeria.index'));

        $reel = GalleryItem::sole();
        $this->assertTrue($reel->isVideo());
        $this->assertSame(3, $reel->duration);
        $this->assertSame('0:03', $reel->durationLabel());
        $this->assertGreaterThan(0, $reel->size_kb);
        Storage::disk('public')->assertExists([$reel->image_path, $reel->poster_path]);
        $this->assertSame('Reel subido. Ya aparece en tu página.', session('success'));

        // The panel lists it as a reel, not among the photos.
        $this->get(route('dashboard.galeria.index'))->assertOk()
            ->assertSee('Reels de tu trabajo')->assertSee('0:03')->assertSee($reel->poster_url);

        // Deleting removes the video and its cover.
        $this->delete(route('dashboard.galeria.destroy', $reel))->assertSessionHas('success', 'Reel eliminado.');
        Storage::disk('public')->assertMissing([$reel->image_path, $reel->poster_path]);
    }

    public function test_videos_longer_than_five_minutes_are_refused(): void
    {
        $this->assertGreaterThan(300, VideoProbe::inspect(base_path('tests/fixtures/media/long-310s.mp4'))['duration']);

        $this->actingAs($this->owner)
            ->postJson(route('dashboard.galeria.video'), ['video' => $this->fixture('long-310s.mp4')])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Tu video dura 5:10. Los reels pueden durar hasta 5 minutos: elige la parte que quieres mostrar.');

        $this->post(route('dashboard.galeria.video'), ['video' => $this->fixture('long-310s.mp4')])->assertSessionHasErrors('video');
        $this->assertSame(0, GalleryItem::count());
    }

    public function test_heavy_videos_are_refused(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('dashboard.galeria.video'), ['video' => UploadedFile::fake()->create('pesado.mp4', 51 * 1024, 'video/mp4')])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['video' => 'pesa más de 50 MB']);
    }

    public function test_the_page_shows_reels_with_their_cover_and_photos_in_one_grid(): void
    {
        $this->actingAs($this->owner)->post(route('dashboard.galeria.video'), [
            'video' => $this->fixture('reel-3s.mp4'), 'poster' => UploadedFile::fake()->image('p.jpg', 405, 720), 'title' => 'Degradado bajo',
        ]);
        $this->post(route('dashboard.galeria.store'), ['images' => [UploadedFile::fake()->image('local.jpg', 800, 600)]]);
        $reel = GalleryItem::where('media_type', 'video')->sole();
        auth()->logout();

        $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('id="trabajo"', false)
            ->assertSee('Mira cómo')
            ->assertSee('poster="' . $reel->poster_url . '"', false)
            ->assertSee('data-src="' . $reel->image_url . '"', false)   // the video only loads when it's on screen
            ->assertSee('Degradado bajo')
            ->assertSee('class="work-tile"', false);
    }

    public function test_heavy_photos_are_stored_light(): void
    {
        $this->actingAs($this->owner)->post(route('dashboard.galeria.store'), ['images' => [$this->jpeg(3000, 2000)]])->assertSessionHas('success');

        $path = GalleryItem::sole()->image_path;
        $this->assertStringEndsWith('.webp', $path);
        [$width, $height] = getimagesizefromstring(Storage::disk('public')->get($path));
        $this->assertSame([1920, 1280], [$width, $height]);
    }

    public function test_light_photos_and_gifs_are_kept_as_they_are(): void
    {
        $small = UploadedFile::fake()->image('logo.png', 400, 300);
        $this->assertNull(ImageOptimizer::encode($small->getRealPath()));

        $gif = UploadedFile::fake()->image('anim.gif', 2400, 2400);
        $this->assertNull(ImageOptimizer::encode($gif->getRealPath()));

        // Never heavier than what was uploaded.
        $photo = $this->jpeg(1200, 900);
        $path = ImageOptimizer::store($photo, 'x');
        $this->assertLessThanOrEqual($photo->getSize(), Storage::disk('public')->size($path));
    }

    public function test_barber_photos_are_small(): void
    {
        $barber = $this->store->barbers()->create(['name' => 'Luis']);
        $this->actingAs($this->owner)->put(route('dashboard.barberia.barberos.update', $barber), ['name' => 'Luis', 'photo' => $this->jpeg(2000, 2000, 'luis.jpg')])
            ->assertSessionHasNoErrors();

        [$width] = getimagesizefromstring(Storage::disk('public')->get($barber->fresh()->photo_path));
        $this->assertSame(600, $width);
    }
}
