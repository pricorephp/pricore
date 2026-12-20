<?php

namespace App\Http\Middleware;

use App\Domains\Token\Services\TokenScopeRegistry;
use App\Models\AccessToken;
use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class RequireTokenScope
{
    public function __construct(
        protected TokenScopeRegistry $tokenScopeRegistry,
    ) {}

    /**
     * Usage: ->middleware('scope:write:repositories'). Multiple comma-separated
     * scopes are treated as "any of"; chain two scope middlewares for "all of".
     * Within an organization, a personal token only keeps its read-only scopes
     * when its user is a viewer there.
     */
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $accessToken = $request->attributes->get('accessToken');

        if (! $accessToken instanceof AccessToken) {
            return $this->unauthorized();
        }

        foreach ($scopes as $scope) {
            if (! $this->tokenScopeRegistry->exists($scope)) {
                throw new InvalidArgumentException("Unknown token scope '{$scope}'.");
            }
        }

        $organization = $request->route('organization');

        if (is_string($organization)) {
            $organization = Organization::query()->where('slug', $organization)->first();
        }

        $hasScope = $organization instanceof Organization
            ? $accessToken->hasAnyScopeIn($organization, ...$scopes)
            : $accessToken->hasAnyScope(...$scopes);

        if (! $hasScope) {
            return response()->json([
                'message' => 'Insufficient token scope.',
                'required_scope' => $scopes[0] ?? null,
            ], 403);
        }

        return $next($request);
    }

    protected function unauthorized(): Response
    {
        return response()->json([
            'message' => 'Unauthenticated.',
        ], 401, [
            'WWW-Authenticate' => 'Bearer realm="Pricore"',
        ]);
    }
}
