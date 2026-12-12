<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberHour;
use App\Models\BarberMembership;
use App\Models\Contact;
use App\Models\GalleryItem;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Availability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The business app: it knows a barbershop at login and runs the barbershop modules through /api/dashboard/barberia. */
class BarbershopMobileApiTest extends TestCase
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
        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER, 'email' => 'dueno@majestic.test', 'password' => Hash::make('secret123')]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber', 'status' => 'active']);
        $this->store->forceFill(['business_type' => Store::BUSINESS_BARBERSHOP])->save();
        $this->store->barberServices()->create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 40, 'deposit_value' => 10]);
        foreach (array_keys(BarberHour::DAYS) as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '09:00', 'closes_at' => '20:00']);
        }
    }

    private function api(): self
    {
        Sanctum::actingAs($this->owner);

        return $this;
    }

    private function tomorrow(): string
    {
        return Availability::now()->addDay()->format('Y-m-d');
    }

    public function test_login_and_user_say_the_store_is_a_barbershop(): void
    {
        $this->postJson('/api/login', ['email' => 'dueno@majestic.test', 'password' => 'secret123'])->assertOk()
            ->assertJsonPath('store.is_barbershop', true)
            ->assertJsonPath('store.business_type', 'barbershop')
            ->assertJsonMissingPath('store.mercadopago_access_token');

        $this->api()->getJson('/api/user')->assertOk()->assertJsonPath('store.is_barbershop', true);

        $this->store->forceFill(['business_type' => null])->save();
        $this->getJson('/api/user')->assertOk()->assertJsonPath('store.is_barbershop', false)->assertJsonPath('store.business_type', 'general');
    }

    public function test_other_businesses_cannot_reach_the_barbershop_api(): void
    {
        $this->store->forceFill(['business_type' => null])->save();
        $this->api()->getJson('/api/dashboard/barberia/agenda')->assertForbidden();
        $this->postJson('/api/dashboard/barberia/citas', [])->assertForbidden();
        auth()->forgetGuards();
        $this->getJson('/api/dashboard/barberia/agenda')->assertUnauthorized();
    }

    public function test_the_barber_books_and_moves_an_appointment_from_the_app(): void
    {
        $service = $this->store->barberServices()->first();
        $this->api()->getJson("/api/dashboard/barberia/agenda/horarios?servicio={$service->id}&fecha={$this->tomorrow()}")
            ->assertOk()->assertJsonFragment(['10:00']);

        $this->postJson('/api/dashboard/barberia/citas', [
            'service_id' => $service->id, 'date' => $this->tomorrow(), 'time' => '10:00',
            'name' => 'Pepe Ramos', 'phone' => '987111222', 'source' => 'local', 'deposit' => 'waived',
        ])->assertOk()->assertJsonPath('message', 'Cita agendada: Pepe Ramos · Corte clásico a las 10:00.');

        $appointment = Appointment::sole();
        $this->assertSame(Appointment::CONFIRMED, $appointment->status);

        // Same slot again: the booking rule answers as an error the app can show.
        $this->postJson('/api/dashboard/barberia/citas', [
            'service_id' => $service->id, 'date' => $this->tomorrow(), 'time' => '10:00', 'name' => 'Otro', 'source' => 'local', 'deposit' => 'waived',
        ])->assertStatus(422)->assertJsonStructure(['message']);
        // Missing fields: the usual validation errors.
        $this->postJson('/api/dashboard/barberia/citas', ['date' => $this->tomorrow()])->assertStatus(422)->assertJsonValidationErrors(['service_id', 'time']);

        $this->getJson("/api/dashboard/barberia/agenda?fecha={$this->tomorrow()}")->assertOk()
            ->assertJsonPath('appointments.0.customer_name', 'Pepe Ramos')
            ->assertJsonPath('appointments.0.time', '10:00')
            ->assertJsonPath('appointments.0.balance', 40)
            ->assertJsonPath('stats.count', 1)
            ->assertJsonPath('services.0.name', 'Corte clásico');

        $this->patchJson("/api/dashboard/barberia/citas/{$appointment->id}", ['action' => 'arrived'])->assertOk()->assertJsonPath('message', 'En atención.');
        $this->patchJson("/api/dashboard/barberia/citas/{$appointment->id}", ['action' => 'complete', 'method' => 'yape'])->assertOk()
            ->assertJsonPath('message', 'Servicio terminado y cobrado: S/ 40.00.');
        $this->assertSame(Appointment::COMPLETED, $appointment->fresh()->status);
        $this->assertSame('yape', $appointment->fresh()->balance_method);

        $this->patchJson("/api/dashboard/barberia/citas/{$appointment->id}", ['action' => 'cancel'])->assertStatus(422)
            ->assertJsonPath('message', 'Esa acción ya no aplica a esta cita.');
    }

    public function test_another_shops_appointment_is_off_limits(): void
    {
        $other = Store::create(['user_id' => User::factory()->create(['role' => User::ROLE_STORE_OWNER])->id, 'name' => 'Otra', 'slug' => 'otra', 'status' => 'active']);
        $appointment = $other->appointments()->create([
            'customer_name' => 'X', 'service_name' => 'Corte', 'duration_minutes' => 30, 'price' => 30, 'status' => Appointment::CONFIRMED,
            'source' => 'local', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(30),
        ]);

        $this->api()->patchJson("/api/dashboard/barberia/citas/{$appointment->id}", ['action' => 'cancel'])->assertForbidden();
        $this->assertSame(Appointment::CONFIRMED, $appointment->fresh()->status);
    }

    public function test_services_team_schedule_and_promotions_from_the_app(): void
    {
        $this->api()->postJson('/api/dashboard/barberia/servicios', [
            'name' => 'Fade', 'icon' => 'clipper', 'duration_minutes' => 45, 'price' => 35, 'deposit_type' => 'fixed', 'deposit_value' => 10, 'is_active' => true,
        ])->assertOk()->assertJsonPath('message', 'Servicio creado. Ya aparece en tu página para reservar.');
        $this->getJson('/api/dashboard/barberia/servicios')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.name', 'Fade');

        $this->postJson('/api/dashboard/barberia/barberos', ['name' => 'Carlos'])->assertOk();
        $this->postJson('/api/dashboard/barberia/barberos', ['name' => 'Luis'])->assertOk()
            ->assertJsonPath('message', 'Luis ya aparece en tu página: tus clientes pueden elegir con quién reservar.');
        $carlos = $this->store->barbers()->firstWhere('name', 'Carlos');
        $this->getJson('/api/dashboard/barberia/barberos')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('team_mode', true);
        $this->getJson("/api/dashboard/barberia/barberos/{$carlos->id}")->assertOk()->assertJsonPath('data.hours.0.windows.0.opens', '09:00');

        $days = collect(array_keys(BarberHour::DAYS))->mapWithKeys(fn ($d) => [$d => ['open' => $d !== 0, 'windows' => [['opens' => '10:00', 'closes' => '19:00']]]])->all();
        $this->putJson('/api/dashboard/barberia/horario', ['days' => $days])->assertOk();
        $this->getJson('/api/dashboard/barberia/horario')->assertOk()
            ->assertJsonPath('hours.0.windows.0.opens', '10:00')
            ->assertJsonPath('hours.6.open', false);

        $this->postJson('/api/dashboard/barberia/horario/bloqueos', ['kind' => 'closed', 'date' => $this->tomorrow(), 'start_time' => '13:00', 'end_time' => '14:00', 'barber_id' => $carlos->id])
            ->assertOk()->assertJsonPath('message', 'Horas bloqueadas para Carlos: nadie podrá reservar con él/ella en ese horario.');
        $this->getJson('/api/dashboard/barberia/horario')->assertJsonPath('blocks.0.barber.name', 'Carlos');

        $service = $this->store->barberServices()->first();
        $this->postJson('/api/dashboard/barberia/promociones', [
            'barber_service_id' => $service->id, 'title' => 'Corte a 30', 'promo_price' => 30,
            'ends_at' => Availability::now()->addDays(7)->format('Y-m-d\TH:i'), 'is_active' => true,
        ])->assertOk();
        $this->getJson('/api/dashboard/barberia/promociones')->assertOk()->assertJsonPath('data.0.discount', 25)->assertJsonPath('data.0.running', true);
        $this->postJson('/api/dashboard/barberia/promociones', ['barber_service_id' => $service->id, 'title' => 'Mal', 'promo_price' => 50, 'ends_at' => '2030-01-01T10:00'])
            ->assertStatus(422)->assertJsonValidationErrors('promo_price');
    }

    public function test_customers_list_detail_note_and_club(): void
    {
        $contact = $this->store->contacts()->create(['name' => 'Juan Pérez', 'phone' => '51987654321']);
        foreach ([40, 20, 5] as $daysAgo) {
            $this->store->appointments()->create([
                'contact_id' => $contact->id, 'customer_name' => 'Juan Pérez', 'service_name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 40,
                'status' => Appointment::COMPLETED, 'source' => 'web', 'starts_at' => now()->subDays($daysAgo), 'ends_at' => now()->subDays($daysAgo)->addMinutes(30),
            ]);
        }
        $away = $this->store->contacts()->create(['name' => 'Ana Lejos', 'phone' => '51911222333']);
        $this->store->appointments()->create([
            'contact_id' => $away->id, 'customer_name' => 'Ana Lejos', 'service_name' => 'Corte clásico', 'duration_minutes' => 30, 'price' => 40,
            'status' => Appointment::COMPLETED, 'source' => 'web', 'starts_at' => now()->subDays(80), 'ends_at' => now()->subDays(80)->addMinutes(30),
        ]);
        $this->store->contacts()->create(['name' => 'Solo pedidos']);   // never booked: not a barbershop customer

        $this->api()->getJson('/api/dashboard/barberia/clientes')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Juan Pérez')->assertJsonPath('data.0.visits', 3);
        $this->getJson('/api/dashboard/barberia/clientes?filtro=frecuentes')->assertJsonCount(1, 'data');
        $this->getJson('/api/dashboard/barberia/clientes?filtro=por_recuperar')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ana Lejos');
        $this->getJson('/api/dashboard/barberia/clientes?q=ana')->assertJsonCount(1, 'data');

        $this->getJson('/api/dashboard/barberia/club')->assertOk()->assertJsonPath('candidates.0.name', 'Juan Pérez');
        $this->postJson('/api/dashboard/barberia/club/miembros', ['contact_id' => $contact->id])->assertOk()->assertJsonPath('message', 'Juan Pérez ya es parte del club.');
        $this->getJson('/api/dashboard/barberia/clientes?filtro=club')->assertJsonCount(1, 'data')->assertJsonPath('data.0.club.status', BarberMembership::ACTIVE);

        $this->getJson("/api/dashboard/barberia/clientes/{$contact->id}")->assertOk()
            ->assertJsonPath('data.stats.visits', 3)
            ->assertJsonPath('data.stats.spent', 120)
            ->assertJsonPath('data.stats.favorite_service', 'Corte clásico')
            ->assertJsonPath('data.club.status', BarberMembership::ACTIVE)
            ->assertJsonCount(3, 'data.history');

        $this->putJson("/api/dashboard/barberia/clientes/{$contact->id}/nota", ['notes' => 'Fade bajo, 2 en los lados'])->assertOk();
        $this->assertSame('Fade bajo, 2 en los lados', $contact->fresh()->notes);

        $foreign = Contact::create(['store_id' => Store::create(['user_id' => $this->owner->id, 'name' => 'Otra', 'slug' => 'otra-2', 'status' => 'active'])->id, 'name' => 'Ajeno']);
        $this->getJson("/api/dashboard/barberia/clientes/{$foreign->id}")->assertNotFound();
    }

    public function test_a_reel_uploaded_from_the_phone(): void
    {
        $video = new UploadedFile(base_path('tests/fixtures/media/reel-3s.mp4'), 'reel.mp4', 'video/mp4', null, true);
        $this->api()->postJson('/api/dashboard/barberia/reels', ['video' => $video, 'poster' => UploadedFile::fake()->image('p.jpg', 405, 720)])
            ->assertCreated()
            ->assertJsonPath('item.is_video', true)
            ->assertJsonPath('item.duration', 3);

        $long = new UploadedFile(base_path('tests/fixtures/media/long-310s.mp4'), 'largo.mp4', 'video/mp4', null, true);
        $this->postJson('/api/dashboard/barberia/reels', ['video' => $long])->assertStatus(422)->assertJsonValidationErrors('video');

        $reel = GalleryItem::sole();
        $this->getJson('/api/dashboard/galeria')->assertOk()->assertJsonPath('data.0.is_video', true)->assertJsonPath('data.0.poster_url', $reel->poster_url);
        $this->deleteJson("/api/dashboard/galeria/{$reel->id}")->assertOk()->assertJsonPath('message', 'Reel eliminado.');
        Storage::disk('public')->assertMissing([$reel->image_path, $reel->poster_path]);
    }
}
