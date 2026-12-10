<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CreateOrganizationUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_a_local_account_that_can_log_in_immediately(): void
    {
        Mail::fake();
        $admin = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Empresa nueva', 'slug' => 'empresa-nueva']);
        $organization->memberships()->create(['user_id' => $admin->id, 'role' => UserRole::Admin]);
        $password = 'Example-passphrase-42';
        $expiration = now()->addWeek()->toDateString();
        $this->actingAs($admin)->get(route('users.index'))
            ->assertOk()
            ->assertSeeInOrder(['Crear usuario', 'Confirmar contraseña', 'Invitar por correo']);

        $this->from(route('users.index'))->post(route('users.store'), [
            'name' => 'Persona de inventario',
            'email' => 'Operador@example.test',
            'role' => UserRole::Operator->value,
            'access_type' => 'until',
            'expires_at' => $expiration,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect(route('users.index'))->assertSessionHasNoErrors();

        $account = User::query()->where('email', 'operador@example.test')->sole();
        $membership = $account->memberships()->sole();
        $this->assertSame($organization->id, $membership->organization_id);
        $this->assertSame(UserRole::Operator, $membership->role);
        $this->assertSame($expiration, $membership->expires_at?->toDateString());
        $this->assertNotSame($password, $account->password);
        $this->assertTrue(Hash::check($password, $account->password));
        $this->assertDatabaseCount('organization_invitations', 0);
        Mail::assertNothingOutgoing();

        $this->post(route('logout'));
        $this->post(route('login'), ['email' => $account->email, 'password' => $password])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($account);
    }

    public function test_direct_creation_does_not_change_an_account_in_another_organization(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $existing = User::factory()->create(['email' => 'Existing@example.test']);
        $other = Organization::query()->create(['name' => 'Otra empresa', 'slug' => 'otra-empresa']);
        $other->memberships()->create(['user_id' => $existing->id, 'role' => UserRole::Viewer]);

        $this->actingAs($admin)->post(route('users.store'), $this->accountDetails('existing@example.test'))
            ->assertSessionHasErrorsIn('createUser', 'email')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');

        $this->assertSame($existing->password, $existing->fresh()->password);
        $this->assertSame($other->id, $existing->memberships()->sole()->organization_id);
    }

    public function test_confirmation_is_required_and_non_admins_cannot_create_users(): void
    {
        $details = $this->accountDetails('new@example.test');
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($admin)->post(route('users.store'), array_replace($details, ['password_confirmation' => 'Mismatched-password']))
            ->assertSessionHasErrorsIn('createUser', 'password');
        $this->actingAs($viewer)->post(route('users.store'), $details)->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
    }

    /** @return array<string, string> */
    private function accountDetails(string $email): array
    {
        return [
            'name' => 'Persona nueva',
            'email' => $email,
            'role' => UserRole::Viewer->value,
            'access_type' => 'permanent',
            'password' => 'Example-passphrase-42',
            'password_confirmation' => 'Example-passphrase-42',
        ];
    }
}
