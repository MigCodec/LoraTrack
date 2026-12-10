<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiAccessToken;
use App\Tenancy\OrganizationContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateInternalApi
{
    public function __construct(private readonly OrganizationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has('Authorization')) {
            abort_unless($request->user(), 401);

            return $next($request);
        }

        $secret = $request->bearerToken();
        abort_unless(is_string($secret) && preg_match('/\Altp_[a-f0-9]{64}\z/', $secret), 401);
        $token = ApiAccessToken::query()
            ->withoutGlobalScope('organization')
            ->with(['membership.organization', 'membership.user'])
            ->where('token_hash', hash('sha256', $secret))
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();
        $membership = $token?->membership;
        $organization = $membership?->organization;
        $user = $membership?->user;
        abort_unless($user && $organization?->active && $token->organization_id === $organization->id
            && ($membership->expires_at === null || $membership->expires_at->isFuture()), 401);

        foreach ($request->route()->parameters() as $parameter) {
            if ($parameter instanceof Model) {
                abort_unless($parameter->organization_id === $organization->id, 404);
            }
        }

        $previousContext = $this->context->organization();
        $resolver = $request->getUserResolver();
        $this->context->set($organization);
        $user->setRelation('currentMembership', $membership);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set(ApiAccessToken::class, $token);

        try {
            return $next($request);
        } finally {
            $request->attributes->remove(ApiAccessToken::class);
            $request->setUserResolver($resolver);
            $this->context->set($previousContext);
        }
    }
}
