<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Mis datos" of the Tribio Pass: name, mobile, permissions and addresses. */
class TribioPassAccountTest extends TestCase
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

    private function customer(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLIENTE, 'name' => 'Juan Pérez', 'phone' => '+51987654321']);
        $user->forceFill(['terms_accepted_at' => now(), 'whatsapp_opt_in_at' => now()->subMonth()])->save();

        return $user;
    }

    public function test_guests_are_sent_to_the_tribio_pass(): void
    {
        $this->get(route('tribio-pass.account'))->assertRedirect(route('tribio-pass'));
        $this->put(route('tribio-pass.account.update'), ['name' => 'X', 'phone' => '987654321'])->assertRedirect();
    }

    public function test_the_page_shows_the_customer_data(): void
    {
        $user = $this->customer();
        $user->customerAddresses()->create(['type' => 'casa', 'title' => 'Casa', 'address' => 'Jr. Lima 123', 'is_default' => true]);

        $this->actingAs($user)->get(route('tribio-pass.account'))->assertOk()
            ->assertSee('Mis datos')->assertSee('value="987654321"', false)->assertSee('Jr. Lima 123')->assertSee('Principal');
    }

    public function test_name_phone_and_permissions_are_updated(): void
    {
        $user = $this->customer();
        $since = $user->whatsapp_opt_in_at;

        $this->actingAs($user)->put(route('tribio-pass.account.update'), ['name' => 'Juan P. Ruiz', 'phone' => '912345678', 'whatsapp' => '1', 'marketing' => '1'])
            ->assertRedirect(route('tribio-pass.account'))->assertSessionHas('status');
        $user->refresh();
        $this->assertSame('Juan P. Ruiz', $user->name);
        $this->assertSame('+51912345678', $user->phone);
        // Keeping a permission keeps the date it was given.
        $this->assertTrue($user->whatsapp_opt_in_at->equalTo($since));
        $this->assertNotNull($user->marketing_opt_in_at);

        // Unticked = withdrawn.
        $this->actingAs($user)->put(route('tribio-pass.account.update'), ['name' => 'Juan P. Ruiz', 'phone' => '912345678']);
        $user->refresh();
        $this->assertNull($user->whatsapp_opt_in_at);
        $this->assertNull($user->marketing_opt_in_at);
    }

    public function test_a_bad_phone_is_rejected(): void
    {
        $user = $this->customer();
        $this->actingAs($user)->from(route('tribio-pass.account'))
            ->put(route('tribio-pass.account.update'), ['name' => 'Juan', 'phone' => '12345'])
            ->assertRedirect(route('tribio-pass.account'))->assertSessionHasErrors('phone');
        $this->assertSame('+51987654321', $user->fresh()->phone);
    }

    public function test_addresses_can_be_added_edited_made_default_and_deleted(): void
    {
        $user = $this->customer();
        $this->actingAs($user);

        $this->post(route('tribio-pass.addresses.store'), ['type' => 'casa', 'address' => 'Jr. Lima 123', 'city' => 'Huancayo', 'phone' => '987000111'])->assertRedirect();
        $this->post(route('tribio-pass.addresses.store'), ['type' => 'trabajo', 'title' => 'Oficina', 'address' => 'Av. Real 456'])->assertRedirect();
        [$home, $work] = $user->customerAddresses()->orderBy('id')->get()->all();
        $this->assertTrue($home->is_default);           // the first one is the default
        $this->assertFalse($work->is_default);
        $this->assertSame('+51987000111', $home->phone);
        $this->assertSame('Casa', $home->title);

        $this->put(route('tribio-pass.addresses.update', $work->id), ['type' => 'trabajo', 'title' => 'Oficina', 'address' => 'Av. Real 789', 'reference' => 'Piso 2'])->assertRedirect();
        $this->assertSame('Av. Real 789', $work->fresh()->address);

        $this->post(route('tribio-pass.addresses.default', $work->id))->assertRedirect();
        $this->assertTrue($work->fresh()->is_default);
        $this->assertFalse($home->fresh()->is_default);

        // Deleting the default one hands it to the next.
        $this->delete(route('tribio-pass.addresses.destroy', $work->id))->assertRedirect();
        $this->assertNull($work->fresh());
        $this->assertTrue($home->fresh()->is_default);
    }

    public function test_someone_elses_address_is_not_reachable(): void
    {
        $other = $this->customer();
        $address = $other->customerAddresses()->create(['type' => 'casa', 'title' => 'Casa', 'address' => 'Jr. Lima 123', 'is_default' => true]);

        $this->actingAs($this->customer());
        $this->put(route('tribio-pass.addresses.update', $address->id), ['type' => 'casa', 'address' => 'Hackeada 1'])->assertNotFound();
        $this->delete(route('tribio-pass.addresses.destroy', $address->id))->assertNotFound();
        $this->assertSame('Jr. Lima 123', $address->fresh()->address);
    }

    public function test_address_validation_stays_with_its_form(): void
    {
        $user = $this->customer();
        $this->actingAs($user)->from(route('tribio-pass.account'))
            ->post(route('tribio-pass.addresses.store'), ['type' => 'casa', 'address' => ''])
            ->assertSessionHasErrors('address', null, 'address');
        $this->assertSame(0, $user->customerAddresses()->count());
    }
}
