<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberService;
use App\Models\Store;
use App\Models\User;
use App\Services\Barbershop\Booking;
use App\Services\Barbershop\DepositPayments;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Yape / Plin report: the operation number is required, the screenshot of the payment is optional and private. */
class BarbershopDepositProofTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private User $customer;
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
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 8, 0, 0, 'America/Lima'));

        $this->owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $this->store = Store::create(['user_id' => $this->owner->id, 'name' => 'JStack Barbería', 'slug' => 'jstack-barberia', 'status' => 'active']);
        $this->store->forceFill([
            'business_type' => Store::BUSINESS_BARBERSHOP,
            'manual_payments' => ['yape' => ['enabled' => true, 'phone' => '938808435', 'holder' => 'Tony Ulloa']],
        ])->save();
        $this->owner->forceFill(['current_store_id' => $this->store->id])->save();
        foreach ([1, 2, 3, 4, 5, 6] as $weekday) {
            $this->store->barberHours()->create(['weekday' => $weekday, 'opens_at' => '10:00', 'closes_at' => '20:00']);
        }
        $this->cut = $this->store->barberServices()->create(['name' => 'Corte + Barba', 'duration_minutes' => 60, 'price' => 45, 'deposit_value' => 15]);
        $this->customer = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => '+51987654321']);
        $this->customer->forceFill(['terms_accepted_at' => now()])->save();
    }

    private function report(Appointment $appointment, array $data): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->post(route('store.show', $this->store->slug) . "/reservas/{$appointment->id}/pago-manual", $data, ['Accept' => 'application/json']);
    }

    private function book(): Appointment
    {
        return app(Booking::class)->bookOnline($this->store, $this->cut, '2026-12-15', '12:00', $this->customer);
    }

    public function test_the_customer_can_attach_the_screenshot_and_only_the_barbershop_sees_it(): void
    {
        $appointment = $this->book();

        $this->report($appointment, ['metodo' => 'manual_yape', 'operacion' => '00123456', 'captura' => UploadedFile::fake()->image('yape.png', 600, 1200)])
            ->assertOk()->assertJsonPath('appointment.deposit_reported', true);

        $path = $appointment->fresh()->deposit_proof_path;
        $this->assertNotNull($path);
        $this->assertStringStartsWith("barberia/comprobantes/{$this->store->id}/", $path);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        // The panel shows it in «Pagos por verificar» through a signed link.
        $page = $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('Ver captura del pago')->getContent();
        preg_match('#href="([^"]*barberia/comprobantes/[^"]+)"#', $page, $m);
        $this->assertNotEmpty($m);
        auth()->logout();
        $this->get(html_entity_decode($m[1]))->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        // Without the signature, or once it expired, nobody gets it.
        $this->get("/barberia/comprobantes/{$appointment->id}")->assertForbidden();
        $this->travel(31)->minutes();
        $this->get(html_entity_decode($m[1]))->assertForbidden();
    }

    public function test_the_screenshot_is_optional_but_the_operation_number_is_not(): void
    {
        $appointment = $this->book();

        $this->report($appointment, ['metodo' => 'manual_yape', 'captura' => UploadedFile::fake()->image('yape.png')])
            ->assertUnprocessable()->assertJsonValidationErrors('operacion');
        $this->assertNull($appointment->fresh()->deposit_reported_at);

        $this->report($appointment, ['metodo' => 'manual_yape', 'operacion' => '00123456'])->assertOk();
        $this->assertNull($appointment->fresh()->deposit_proof_path);
        $this->assertNull(DepositPayments::proofUrl($appointment->fresh()));
        $this->actingAs($this->owner)->get(route('dashboard.barberia.agenda.index'))->assertOk()
            ->assertSee('00123456')->assertDontSee('Ver captura del pago');
    }

    public function test_only_images_are_accepted(): void
    {
        $appointment = $this->book();

        $this->report($appointment, ['metodo' => 'manual_yape', 'operacion' => '00123456', 'captura' => UploadedFile::fake()->create('virus.pdf', 20, 'application/pdf')])
            ->assertUnprocessable()->assertJsonValidationErrors('captura');
        $this->assertNull($appointment->fresh()->deposit_reported_at);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_booking_page_offers_the_optional_screenshot(): void
    {
        $this->get(route('store.show', $this->store->slug))->assertOk()
            ->assertSee('Adjuntar captura del pago')->assertSee('Opcional');
    }
}
