<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreApiAccessTokenRequest;
use App\Models\ApiAccessToken;
use App\Models\OrganizationMembership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class ApiTokenProfileController extends Controller
{
    public function index(Request $request): View
    {
        $membership = $this->membership($request);

        return view('profile.api-tokens', [
            'permissions' => array_filter(ApiAccessToken::PERMISSIONS, fn (string $permission): bool => $request->user()->hasPermission($permission), ARRAY_FILTER_USE_KEY),
            'tokens' => ApiAccessToken::query()->where('organization_membership_id', $membership->id)
                ->whereNull('revoked_at')->latest()->paginate(20),
        ]);
    }

    public function store(StoreApiAccessTokenRequest $request): Response
    {
        $data = $request->validated();
        $membership = $this->membership($request);
        $secret = 'ltp_'.bin2hex(random_bytes(32));
        ApiAccessToken::query()->create([
            'organization_id' => $membership->organization_id,
            'organization_membership_id' => $membership->id,
            'name' => $data['name'],
            'token_hash' => hash('sha256', $secret),
            'permissions' => array_values($data['permissions']),
            'expires_at' => isset($data['expires_at']) ? Carbon::parse($data['expires_at'])->endOfDay() : null,
        ]);

        return response()->view('profile.api-token-created', ['secret' => $secret], 201, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, string $token): RedirectResponse
    {
        $membership = $this->membership($request);
        $existing = ApiAccessToken::query()->where('organization_membership_id', $membership->id)->findOrFail($token);
        $existing->update(['revoked_at' => $existing->revoked_at ?? now()]);

        return redirect()->route('profile.api-tokens.index')->with('status', 'Token revocado.');
    }

    private function membership(Request $request): OrganizationMembership
    {
        $membership = $request->user()->getRelation('currentMembership');
        abort_unless($membership instanceof OrganizationMembership, 403);

        return $membership;
    }
}
