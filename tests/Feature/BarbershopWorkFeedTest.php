<?php

namespace Tests\Feature;

use App\Models\BarberService;
use App\Models\GalleryComment;
use App\Models\GalleryItem;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** «Nuestro trabajo»: photos and reels linked to a service, with likes and comments (Tribio Pass). */
class BarbershopWorkFeedTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private BarberService $fade;
    private GalleryItem $photo;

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
        $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 30]);
        $this->fade = $this->store->barberServices()->create(['name' => 'Degradado / Fade', 'duration_minutes' => 45, 'price' => 35]);
        $this->photo = $this->store->galleryItems()->create(['image_path' => 'stores/1/gallery/fade.webp', 'type' => 'photo', 'sort_order' => 0, 'is_active' => true]);
    }

    private function customer(string $name = 'juan pérez'): User
    {
        return User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => $name]);
    }

    private function url(string $path = ''): string
    {
        return "/tienda/majestic-barber/trabajos/{$this->photo->id}{$path}";
    }

    public function test_the_owner_links_a_photo_to_a_service_and_the_page_offers_to_book_that_cut(): void
    {
        $this->actingAs($this->owner)
            ->patch(route('dashboard.galeria.update', $this->photo), ['barber_service_id' => $this->fade->id])
            ->assertSessionHas('success');
        $this->assertSame($this->fade->id, $this->photo->fresh()->barber_service_id);
        $this->get(route('dashboard.galeria.index'))->assertOk()->assertSee('Sin servicio vinculado')->assertSee('Comentarios de tus clientes');
        auth()->logout();

        $this->get(route('store.show', 'majestic-barber'))->assertOk()
            ->assertSee('id="trabajo"', false)
            ->assertSee('Reservar este corte')
            ->assertSee('Degradado / Fade · S/ 35');
    }

    public function test_a_service_of_another_store_cannot_be_linked(): void
    {
        $other = Store::create(['user_id' => User::factory()->create()->id, 'name' => 'Otra', 'slug' => 'otra', 'status' => 'active']);
        $foreign = $other->barberServices()->create(['name' => 'Ajeno', 'duration_minutes' => 30, 'price' => 10]);

        $this->actingAs($this->owner)
            ->patch(route('dashboard.galeria.update', $this->photo), ['barber_service_id' => $foreign->id])
            ->assertSessionHasErrors('barber_service_id');
        $this->assertNull($this->photo->fresh()->barber_service_id);
    }

    public function test_a_reel_can_be_uploaded_already_linked_to_a_service(): void
    {
        $video = new UploadedFile(base_path('tests/fixtures/media/reel-3s.mp4'), 'reel-3s.mp4', 'video/mp4', null, true);
        $this->actingAs($this->owner)->postJson(route('dashboard.galeria.video'), ['video' => $video, 'barber_service_id' => $this->fade->id])->assertCreated();

        $this->assertSame($this->fade->id, GalleryItem::where('media_type', 'video')->sole()->barber_service_id);
    }

    public function test_likes_need_a_tribio_pass_and_toggle(): void
    {
        $this->postJson($this->url('/me-gusta'))->assertStatus(401)->assertJson(['code' => 'login']);

        $juan = $this->customer();
        $this->actingAs($juan)->postJson($this->url('/me-gusta'))->assertOk()->assertExactJson(['liked' => true, 'likes' => 1]);
        $this->actingAs($this->customer('ana'))->postJson($this->url('/me-gusta'))->assertOk()->assertJson(['liked' => true, 'likes' => 2]);
        $this->actingAs($juan)->postJson($this->url('/me-gusta'))->assertOk()->assertExactJson(['liked' => false, 'likes' => 1]);
        $this->assertSame(1, $this->photo->fresh()->likes_count);

        // The page remembers what this customer liked.
        $this->actingAs($juan)->postJson($this->url('/me-gusta'));
        $this->get(route('store.show', 'majestic-barber'))->assertOk()->assertSee('"liked":true', false);
    }

    public function test_comments_are_public_with_a_short_name_and_only_the_author_deletes_them(): void
    {
        $this->postJson($this->url('/comentarios'), ['comentario' => 'Hola'])->assertStatus(401);

        $juan = $this->customer();
        $res = $this->actingAs($juan)->postJson($this->url('/comentarios'), ['comentario' => "  Quedó <b>brutal</b>\n el fade  "])
            ->assertCreated()
            ->assertJsonPath('comment.name', 'Juan P.')
            ->assertJsonPath('comment.body', 'Quedó brutal el fade')
            ->assertJsonPath('comment.mine', true)
            ->assertJsonPath('count', 1);
        $id = $res->json('comment.id');

        $this->actingAs($juan)->postJson($this->url('/comentarios'), ['comentario' => str_repeat('a', 301)])->assertStatus(422);
        $this->actingAs($juan)->postJson($this->url('/comentarios'), ['comentario' => '   '])->assertStatus(422);

        // Anyone can read them; the full name and the phone never leave the server.
        auth()->logout();
        $this->getJson($this->url('/comentarios'))->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('comments.0.name', 'Juan P.')
            ->assertJsonPath('comments.0.mine', false)
            ->assertDontSee('pérez');

        $this->actingAs($this->customer('ana'))->deleteJson($this->url("/comentarios/{$id}"))->assertForbidden();
        $this->actingAs($juan)->deleteJson($this->url("/comentarios/{$id}"))->assertOk()->assertJson(['count' => 0]);
        $this->assertSame(0, GalleryComment::count());
    }

    public function test_the_owner_hides_a_comment_and_the_page_stops_showing_it(): void
    {
        $this->actingAs($this->customer())->postJson($this->url('/comentarios'), ['comentario' => 'Spam aquí']);
        $comment = GalleryComment::sole();

        $this->actingAs($this->owner)->patch(route('dashboard.galeria.comments.moderate', $comment), ['hidden' => 1])->assertSessionHas('success');
        $this->assertNotNull($comment->fresh()->hidden_at);
        $this->assertSame(0, $this->photo->fresh()->comments_count);
        $this->getJson($this->url('/comentarios'))->assertJsonCount(0, 'comments');

        $this->patch(route('dashboard.galeria.comments.moderate', $comment), ['hidden' => 0]);
        $this->getJson($this->url('/comentarios'))->assertJsonCount(1, 'comments');

        // Another business cannot touch it.
        $stranger = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        Store::create(['user_id' => $stranger->id, 'name' => 'Otra', 'slug' => 'otra', 'status' => 'active'])->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
        $this->actingAs($stranger)->patch(route('dashboard.galeria.comments.moderate', $comment), ['hidden' => 1])->assertForbidden();
    }

    public function test_hidden_items_and_other_stores_items_are_not_reachable(): void
    {
        $this->photo->update(['is_active' => false]);
        $this->getJson($this->url('/comentarios'))->assertNotFound();
        $this->actingAs($this->customer())->postJson($this->url('/me-gusta'))->assertNotFound();
    }
}
