<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiAccessToken extends Model
{
    use BelongsToOrganization;
    use HasUlids;

    public const PERMISSIONS = [
        'assets.view' => 'Consultar catálogo, activos, dispositivos y recorridos',
        'maps.view' => 'Consultar planos, mapa, AP Meraki y exportación de posiciones',
    ];

    protected $fillable = ['organization_membership_id', 'name', 'token_hash', 'permissions', 'expires_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(OrganizationMembership::class, 'organization_membership_id');
    }

    public function permits(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }
}
