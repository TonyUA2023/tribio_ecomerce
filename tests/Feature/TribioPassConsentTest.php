<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Terms and privacy are accepted once, when the Tribio Pass is created/completed — never per booking. */
class TribioPassConsentTest extends TestCase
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

    private function customer(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['role' => User::ROLE_CLIENTE, 'phone' => null], $attrs));
    }

    public function test_a_new_account_must_accept_terms_once_and_give_its_mobile(): void
    {
        $user = $this->customer();
        $this->assertFalse($user->hasCompleteProfile());

        $this->actingAs($user)->postJson('/tribio-pass/completar', ['name' => 'Juan Pérez', 'phone' => '987654321'])
            ->assertStatus(422)->assertJsonValidationErrors('terms');

        $this->actingAs($user)->postJson('/tribio-pass/completar', ['name' => 'Juan Pérez', 'phone' => '87654321', 'terms' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->actingAs($user)->postJson('/tribio-pass/completar', [
            'name' => 'Juan Pérez', 'phone' => '987654321', 'terms' => 1, 'whatsapp' => 1, 'marketing' => 0,
        ])->assertOk()->assertJsonPath('user.profile_complete', true);

        $user->refresh();
        $this->assertSame('+51987654321', $user->phone);
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNotNull($user->whatsapp_opt_in_at);
        $this->assertNull($user->marketing_opt_in_at);
        $this->assertTrue($user->hasCompleteProfile());
    }

    public function test_terms_are_never_asked_again_nor_their_date_overwritten(): void
    {
        $accepted = now()->subMonth()->startOfSecond();
        $user = $this->customer(['phone' => null]);
        $user->forceFill(['terms_accepted_at' => $accepted])->save();

        $this->actingAs($user)->postJson('/tribio-pass/completar', ['name' => 'Juan Pérez', 'phone' => '912345678'])
            ->assertOk()->assertJsonPath('user.terms_accepted', true);

        $this->assertTrue($user->refresh()->terms_accepted_at->equalTo($accepted));
    }

    public function test_current_customer_reports_whether_the_profile_is_complete(): void
    {
        $user = $this->customer();

        $this->actingAs($user)->getJson('/customer/current')
            ->assertJsonPath('user.terms_accepted', false)
            ->assertJsonPath('user.profile_complete', false);
    }

    public function test_guests_cannot_complete_a_profile(): void
    {
        $this->postJson('/tribio-pass/completar', ['name' => 'Juan', 'phone' => '987654321', 'terms' => 1])
            ->assertUnauthorized();
    }

    public function test_the_majestic_barber_page_skips_the_terms_for_a_complete_account(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_STORE_OWNER]);
        $store = Store::forceCreate([
            'user_id' => $owner->id, 'name' => 'Majestic Barber', 'slug' => 'majestic-barber',
            'build_mode' => 'custom_code', 'status' => 'active',
        ]);

        $this->get(route('store.show', $store->slug))->assertOk()->assertSee('Crea tu Tribio Pass para confirmar', false);

        $client = $this->customer(['name' => 'Juan Pérez', 'phone' => '+51987654321']);
        $client->forceFill(['terms_accepted_at' => now()])->save();

        $this->actingAs($client)->get(route('store.show', $store->slug))->assertOk()
            ->assertSee('"profile_complete":true', false);
    }
}
