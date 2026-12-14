<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\StoreMember;
use App\Models\User;
use App\Services\CustomerIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferStoreOwnerCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => array_values(array_filter(glob(database_path('migrations/*.php')),
            fn ($path) => !str_ends_with($path, '2026_09_11_182936_update_role_column_in_users_table.php'))), '--realpath' => true];
    }

    private function storeOf(User $user, string $slug): Store
    {
        return Store::create(['user_id' => $user->id, 'name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'status' => 'active', 'category' => 'barberia', 'plan' => 'basic']);
    }

    public function test_hands_the_store_to_a_new_gmail_who_signs_in_with_google_and_removes_the_old_owner(): void
    {
        $old = User::create(['name' => 'JStack', 'email' => 'jstack@example.test', 'password' => bcrypt('x12345678'), 'role' => User::ROLE_STORE_OWNER]);
        $majestic = $this->storeOf($old, 'majestic-barber');
        $other = $this->storeOf($old, 'otra-tienda');
        $old->forceFill(['current_store_id' => $majestic->id])->save();
        $old->createToken('mobile-app');

        $this->artisan('tribio:transfer-store', ['store' => 'majestic-barber', 'email' => 'Dueno.Majestic@Gmail.com', '--force' => true])
            ->assertSuccessful();

        $owner = User::where('email', 'dueno.majestic@gmail.com')->firstOrFail();
        $this->assertSame(User::ROLE_STORE_OWNER, $owner->role);
        $this->assertSame($owner->id, $majestic->fresh()->user_id);
        $this->assertSame($majestic->id, $owner->currentStore()?->id);

        $old->refresh();
        $this->assertNull($old->current_store_id);
        $this->assertSame([$other->id], $old->stores()->pluck('id')->all());
        $this->assertSame(0, $old->tokens()->count());

        // "Continuar con Google" with that Gmail lands on the same account, which now has the store.
        $signedIn = app(CustomerIdentityService::class)->findOrCreateFromGoogle('g-123', 'dueno.majestic@gmail.com', 'Dueño', null);
        $this->assertSame($owner->id, $signedIn->id);
        $this->assertTrue($signedIn->hasStore());
    }

    public function test_an_existing_customer_account_becomes_the_owner_and_loses_its_team_seat(): void
    {
        $old = User::create(['name' => 'JStack', 'email' => 'jstack@example.test', 'password' => bcrypt('x12345678'), 'role' => User::ROLE_STORE_OWNER]);
        $store = $this->storeOf($old, 'majestic-barber');
        $client = User::create(['name' => 'Ayrton', 'email' => 'ayrton@example.test', 'password' => bcrypt('x12345678'), 'role' => User::ROLE_CLIENTE]);
        StoreMember::create(['store_id' => $store->id, 'user_id' => $client->id, 'email' => 'ayrton@example.test', 'role' => 'admin', 'is_active' => true]);

        $this->artisan('tribio:transfer-store', ['store' => (string) $store->id, 'email' => 'ayrton@example.test', '--force' => true])
            ->assertSuccessful();

        $this->assertSame($client->id, $store->fresh()->user_id);
        $this->assertSame(User::ROLE_STORE_OWNER, $client->fresh()->role);
        $this->assertSame(0, StoreMember::where('store_id', $store->id)->count());
        $this->assertSame(1, User::where('email', 'ayrton@example.test')->count());
    }

    public function test_changes_nothing_without_confirmation_or_for_bad_input(): void
    {
        $old = User::create(['name' => 'JStack', 'email' => 'jstack@example.test', 'password' => bcrypt('x12345678'), 'role' => User::ROLE_STORE_OWNER]);
        $store = $this->storeOf($old, 'majestic-barber');
        User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => bcrypt('x12345678'), 'role' => User::ROLE_SUPER_ADMIN]);

        $this->artisan('tribio:transfer-store', ['store' => 'majestic-barber', 'email' => 'nuevo@gmail.com'])
            ->expectsConfirmation('¿Transferir el negocio?', 'no')
            ->assertFailed();
        $this->artisan('tribio:transfer-store', ['store' => 'no-existe', 'email' => 'nuevo@gmail.com', '--force' => true])->assertFailed();
        $this->artisan('tribio:transfer-store', ['store' => 'majestic-barber', 'email' => 'no-es-correo', '--force' => true])->assertFailed();
        $this->artisan('tribio:transfer-store', ['store' => 'majestic-barber', 'email' => 'admin@example.test', '--force' => true])->assertFailed();

        $this->assertSame($old->id, $store->fresh()->user_id);
        $this->assertFalse(User::where('email', 'nuevo@gmail.com')->exists());
    }
}
