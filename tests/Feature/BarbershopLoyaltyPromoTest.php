<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberMembership;
use App\Models\BarberPromotion;
use App\Models\BarberService;
use App\Models\Contact;
use App\Models\GalleryItem;
use App\Models\ProductReview;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\Club;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 4: promotions, the loyalty club, reviews after the visit and videos on the page. */
class BarbershopLoyaltyPromoTest extends TestCase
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
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 40, 'deposit_type' => 'percent', 'deposit_value' => 25]);
    }

    private function customer(string $phone = '+51987654321'): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => $phone]);
        $user->forceFill(['terms_accepted_at' => now()])->save();

        return $user;
    }

    private function promotion(array $overrides = []): BarberPromotion
    {
        return $this->store->barberPromotions()->create($overrides + [
            'barber_service_id' => $this->cut->id, 'title' => 'Corte de lanzamiento', 'promo_price' => 30,
            'ends_at' => now()->addDays(10),
        ]);
    }

    private function clubOn(int $stamps = 3, int $autoAfter = 0): void
    {
        $this->actingAs($this->owner)->put(route('dashboard.barberia.club.settings'), [
            'loyalty_enabled' => 1, 'loyalty_stamps' => $stamps, 'loyalty_auto_after' => $autoAfter,
        ])->assertSessionHas('success');
        $this->store->refresh();
    }

    /** A walk-in made by the barber and finished at the shop. */
    private function visit(string $time, string $phone = '911222333', bool $reward = false): Appointment
    {
        $this->actingAs($this->owner)->post(route('dashboard.barberia.citas.store'), [
            'service_id' => $this->cut->id, 'date' => '2026-12-14', 'time' => $time,
            'name' => 'Pedro Gómez', 'phone' => $phone, 'source' => 'local', 'deposit' => 'waived',
        ])->assertSessionHas('success');
        $appointment = Appointment::latest('id')->first();
        $this->actingAs($this->owner)->patch(route('dashboard.barberia.citas.update', $appointment), ['action' => 'complete', 'method' => 'efectivo', 'reward' => $reward ? 1 : 0])
            ->assertSessionHas('success');

        return $appointment->fresh();
    }

    // ── Promociones ─────────────────────────────────────────────

    public function test_the_barber_creates_a_promotion_and_it_shows_under_the_cover(): void
    {
        $this->actingAs($this->owner)->post(route('dashboard.barberia.promociones.store'), [
            'barber_service_id' => $this->cut->id, 'kicker' => 'Solo diciembre', 'title' => 'Corte navideño',
            'promo_price' => 29.9, 'ends_at' => '2026-12-31T23:59', 'is_active' => 1,
        ])->assertRedirect(route('dashboard.barberia.promociones.index'));

        $promo = BarberPromotion::sole();
        // Entered in Lima time, stored in the app's time zone.
        $this->assertSame('2027-01-01 04:59:00', $promo->ends_at->format('Y-m-d H:i:s'));
        $this->actingAs($this->owner)->get(route('dashboard.barberia.promociones.index'))->assertOk()->assertSee('Corte navideño');

        $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('Corte navideño')->assertSee('Solo diciembre')->assertSee('S/ 29.90')->assertSee('-25%')->assertSee('Reservar con esta promo');
    }

    public function test_a_promotion_must_be_cheaper_and_end_in_the_future(): void
    {
        $base = ['barber_service_id' => $this->cut->id, 'title' => 'X', 'is_active' => 1];
        $this->actingAs($this->owner)->post(route('dashboard.barberia.promociones.store'), $base + ['promo_price' => 40, 'ends_at' => '2026-12-31T23:59'])
            ->assertSessionHasErrors('promo_price');
        $this->actingAs($this->owner)->post(route('dashboard.barberia.promociones.store'), $base + ['promo_price' => 30, 'ends_at' => '2026-12-01T10:00'])
            ->assertSessionHasErrors('ends_at');
        $this->assertSame(0, BarberPromotion::count());
    }

    public function test_an_ended_or_paused_promotion_is_not_shown(): void
    {
        $promo = $this->promotion(['ends_at' => now()->addHour()]);
        $this->get(route('store.show', $this->store->slug))->assertSee('Corte de lanzamiento');

        $this->actingAs($this->owner)->post(route('dashboard.barberia.promociones.toggle', $promo));
        $this->assertFalse($promo->fresh()->is_active);
        auth()->logout();
        $this->get(route('store.show', $this->store->slug))->assertDontSee('Corte de lanzamiento');

        $promo->update(['is_active' => true]);
        $this->travel(2)->hours();
        $this->get(route('store.show', $this->store->slug))->assertDontSee('Corte de lanzamiento');
    }

    public function test_booking_with_the_promotion_charges_the_promo_price_and_its_deposit(): void
    {
        $promo = $this->promotion();
        $res = $this->actingAs($this->customer())->postJson(route('store.booking.store', $this->store->slug), [
            'servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00', 'promo' => $promo->id,
        ])->assertCreated();

        $appointment = Appointment::sole();
        $this->assertSame(30.0, (float) $appointment->price);
        $this->assertSame(7.5, (float) $appointment->deposit_amount);
        $this->assertTrue($appointment->promo_applied);
        $this->assertSame($promo->id, $appointment->barber_promotion_id);
        $res->assertJsonPath('appointment.id', $appointment->id);
    }

    public function test_an_expired_or_foreign_promotion_is_refused(): void
    {
        $promo = $this->promotion(['ends_at' => now()->subMinute()]);
        $this->actingAs($this->customer())->postJson(route('store.booking.store', $this->store->slug), [
            'servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00', 'promo' => $promo->id,
        ])->assertStatus(422)->assertJsonPath('message', 'Esa promoción ya no está vigente. Puedes reservar con el precio normal.');

        $other = $this->store->barberServices()->create(['name' => 'Barba', 'duration_minutes' => 30, 'price' => 25]);
        $promo->update(['ends_at' => now()->addDay(), 'barber_service_id' => $other->id]);
        $this->actingAs($this->customer('+51911111111'))->postJson(route('store.booking.store', $this->store->slug), [
            'servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00', 'promo' => $promo->id,
        ])->assertStatus(422);
        $this->assertSame(0, Appointment::count());
    }

    public function test_a_members_only_promotion_needs_an_active_membership(): void
    {
        $this->clubOn();
        $promo = $this->promotion(['members_only' => true]);
        $user = $this->customer();
        $payload = ['servicio' => $this->cut->id, 'fecha' => '2026-12-15', 'hora' => '16:00', 'promo' => $promo->id];

        $this->actingAs($user)->postJson(route('store.booking.store', $this->store->slug), $payload)
            ->assertStatus(422)->assertJsonPath('message', 'Esta promoción es solo para miembros del club.');

        $membership = app(Club::class)->request($this->store, $user);
        app(Club::class)->activate($this->store, $membership->contact);
        $this->actingAs($user)->postJson(route('store.booking.store', $this->store->slug), $payload)->assertCreated();
    }

    // ── Club ────────────────────────────────────────────────────

    public function test_the_club_is_off_until_the_barber_turns_it_on(): void
    {
        $this->get(route('store.show', $this->store->slug))->assertOk()->assertDontSee('id="club"', false);
        $this->actingAs($this->customer())->postJson(route('store.booking.club', $this->store->slug))->assertNotFound();

        $this->clubOn(8);
        auth()->logout();
        $this->get(route('store.show', $this->store->slug))->assertSee('id="club"', false)->assertSee('Al completar 8 sellos');
    }

    public function test_a_customer_requests_to_join_and_the_barber_approves(): void
    {
        $this->clubOn();
        auth()->logout();
        $this->postJson(route('store.booking.club', $this->store->slug))->assertUnauthorized();

        $user = $this->customer();
        $this->actingAs($user)->postJson(route('store.booking.club', $this->store->slug))
            ->assertOk()->assertJsonPath('club.status', 'requested');
        $membership = BarberMembership::sole();
        $this->assertSame('request', $membership->source);
        $contact = Contact::sole();
        $this->assertSame('51987654321', $contact->phone);
        $this->assertSame($contact->id, $membership->contact_id);

        $this->actingAs($this->owner)->get(route('dashboard.barberia.club.index'))->assertOk()->assertSee('Juan Pérez');
        $this->actingAs($this->owner)->patch(route('dashboard.barberia.club.members.update', $membership), ['action' => 'approve'])->assertSessionHas('success');
        $this->assertSame('active', $membership->fresh()->status);

        $this->actingAs($user)->postJson(route('store.booking.club', $this->store->slug))->assertJsonPath('club.status', 'active');
    }

    public function test_the_barber_adds_a_client_manually_and_visits_earn_a_free_cut(): void
    {
        $this->clubOn(3);
        $this->visit('10:00');
        $contact = Contact::sole();
        $this->assertNull(BarberMembership::first(), 'Sin membresía no hay sellos.');

        $this->actingAs($this->owner)->post(route('dashboard.barberia.club.members.store'), ['contact_id' => $contact->id])->assertSessionHas('success');
        $membership = BarberMembership::sole();
        $this->assertSame('manual', $membership->source);

        $this->visit('11:00');
        $this->visit('12:00');
        $this->assertSame(2, $membership->fresh()->stamps);
        $this->visit('13:00');
        $membership->refresh();
        $this->assertSame(0, $membership->stamps);
        $this->assertSame(1, $membership->rewards);

        // The free cut: nothing to charge, no stamp for it, the reward is spent.
        $free = $this->visit('14:00', reward: true);
        $this->assertTrue($free->reward_redeemed);
        $this->assertSame(0.0, $free->balance());
        $this->assertNull($free->balance_paid_at);
        $membership->refresh();
        $this->assertSame(0, $membership->rewards);
        $this->assertSame(1, $membership->rewards_used);
        $this->assertSame(0, $membership->stamps);
    }

    public function test_frequent_clients_join_automatically_unless_declined(): void
    {
        $this->clubOn(10, 2);
        $this->visit('10:00');
        $this->assertSame(0, BarberMembership::count());
        $this->visit('11:00');
        $membership = BarberMembership::sole();
        $this->assertSame('auto', $membership->source);
        $this->assertSame('active', $membership->status);
        $this->assertSame(1, $membership->stamps);

        $membership->update(['status' => BarberMembership::DECLINED]);
        $this->visit('12:00');
        $this->assertSame('declined', $membership->fresh()->status);
    }

    public function test_the_club_page_suggests_frequent_clients(): void
    {
        $this->clubOn(10);
        $this->visit('10:00');
        $this->visit('11:00');
        $this->actingAs($this->owner)->get(route('dashboard.barberia.club.index'))->assertOk()->assertDontSee('Pedro Gómez');
        $this->visit('12:00', '922333444');
        $this->visit('13:00');
        $this->actingAs($this->owner)->get(route('dashboard.barberia.club.index'))->assertOk()->assertSee('Pedro Gómez')->assertSee('3 visitas');
    }

    public function test_a_visit_is_stamped_only_once(): void
    {
        $this->clubOn(5);
        $first = $this->visit('10:00');
        app(Club::class)->activate($this->store, Contact::sole());
        $second = $this->visit('11:00');
        $this->assertNull(app(Club::class)->recordVisit($second));
        $this->assertNull(app(Club::class)->recordVisit($first->fresh()), 'Una visita anterior a la membresía ya quedó registrada.');
        $this->assertSame(1, BarberMembership::sole()->stamps);
    }

    // ── Reseñas ─────────────────────────────────────────────────

    private function attendedBy(User $user): Appointment
    {
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $user);
        $appointment->update(['status' => Appointment::COMPLETED]);

        return $appointment->fresh();
    }

    public function test_a_customer_reviews_an_attended_appointment_once(): void
    {
        $user = $this->customer();
        $appointment = $this->attendedBy($user);
        $this->travelTo(CarbonImmutable::create(2026, 12, 16, 9, 0, 0, 'America/Lima'));

        $this->actingAs($user)->get(route('store.show', $this->store->slug))->assertOk()->assertSee('¿Qué tal tu Corte clásico');

        $url = route('store.booking.review', [$this->store->slug, $appointment->id]);
        $this->actingAs($user)->postJson($url, ['estrellas' => 5, 'comentario' => '  Excelente degradado  '])->assertCreated();
        $review = ProductReview::sole();
        $this->assertSame($appointment->id, $review->appointment_id);
        $this->assertSame('Juan P.', $review->reviewer_name);
        $this->assertSame('Excelente degradado', $review->comment);
        $this->assertNull($review->product_id);

        $this->actingAs($user)->postJson($url, ['estrellas' => 4])->assertStatus(422);
        $this->assertSame(1, ProductReview::count());

        auth()->logout();
        $this->get(route('store.show', $this->store->slug))->assertSee('Lo que dicen')->assertSee('Excelente degradado')->assertSee('5.0');
        $this->actingAs($this->owner)->get(route('dashboard.resenas.index'))->assertOk()->assertSee('Corte clásico');
    }

    public function test_only_the_attended_customer_can_review(): void
    {
        $user = $this->customer();
        $appointment = app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '16:00', $user);

        $url = route('store.booking.review', [$this->store->slug, $appointment->id]);
        $this->actingAs($user)->postJson($url, ['estrellas' => 5])->assertStatus(422);
        $appointment->update(['status' => Appointment::COMPLETED]);
        $this->actingAs($this->customer('+51922222222'))->postJson($url, ['estrellas' => 1])->assertNotFound();

        $this->travel(62)->days();
        $this->actingAs($user)->postJson($url, ['estrellas' => 5])->assertStatus(422);
        $this->assertSame(0, ProductReview::count());
    }

    // ── Videos ──────────────────────────────────────────────────

    public function test_a_barbershop_uploads_a_video_to_its_gallery(): void
    {
        Storage::fake('public');
        $video = UploadedFile::fake()->create('corte.mp4', 2048, 'video/mp4');
        $this->actingAs($this->owner)->post(route('dashboard.galeria.video'), ['video' => $video, 'title' => 'Fade con diseño'])
            ->assertSessionHas('success');

        $item = GalleryItem::sole();
        $this->assertTrue($item->isVideo());
        Storage::disk('public')->assertExists($item->image_path);
        $this->actingAs($this->owner)->post(route('dashboard.galeria.toggle-hero', $item))->assertStatus(422);

        auth()->logout();
        $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('class="work-tile"', false)
            ->assertSee('data-src="' . $item->image_url . '"', false);

        $this->actingAs($this->owner)->post(route('dashboard.galeria.video'), ['video' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('video');
    }

    public function test_only_barbershops_upload_videos(): void
    {
        $this->store->forceFill(['business_type' => null])->save();
        $this->actingAs($this->owner)->post(route('dashboard.galeria.video'), ['video' => UploadedFile::fake()->create('c.mp4', 100, 'video/mp4')])
            ->assertNotFound();
    }

    // ── Página por defecto ──────────────────────────────────────

    public function test_a_barbershop_without_its_own_design_gets_the_default_booking_page(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $shop = Store::create(['user_id' => $owner->id, 'name' => 'Los Pibes Barbería', 'slug' => 'los-pibes', 'status' => 'active']);
        $shop->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
        $shop->barberServices()->create(['name' => 'Fade', 'duration_minutes' => 30, 'price' => 25]);

        $this->get(route('store.show', 'los-pibes'))->assertOk()
            ->assertSee('data-theme="noir"', false)->assertSee('Los Pibes')->assertSee('Fade')->assertDontSee('Majestic')->assertSee('x-data="barberPage()"', false);
    }
}
