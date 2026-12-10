<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiAccessToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $token = $request->attributes->get(ApiAccessToken::class);
        abort_unless($request->user()?->hasPermission($permission)
            && (! $token || $token->permits($permission)), 403);

        return $next($request);
    }
}
