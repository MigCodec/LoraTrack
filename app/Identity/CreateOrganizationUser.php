<?php

declare(strict_types=1);

namespace App\Identity;

use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CreateOrganizationUser
{
    public function create(Organization $organization, string $name, string $email, string $password, UserRole $role, ?Carbon $expiresAt): void
    {
        $email = mb_strtolower($email);
        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw $this->duplicateEmail();
        }

        $passwordHash = Hash::make($password);

        DB::transaction(function () use ($organization, $name, $email, $passwordHash, $role, $expiresAt): void {
            try {
                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $passwordHash,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->duplicateEmail();
            }

            $organization->memberships()->create([
                'user_id' => $user->id,
                'role' => $role,
                'expires_at' => $expiresAt,
            ]);
        });
    }

    private function duplicateEmail(): ValidationException
    {
        return ValidationException::withMessages(['email' => 'Ya existe una cuenta con este correo.'])->errorBag('createUser');
    }
}
