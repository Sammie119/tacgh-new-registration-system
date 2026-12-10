<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses anything that changes data (any request but GET/HEAD) unless the
 * user has Write on one of the roles the route allows. A route with no
 * role middleware (profile, logout) isn't affected.
 */
class EnsureWriteAccess
{
    public const MESSAGE = 'You have read-only access here. Ask a System Admin for write access.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $request->isMethodSafe()) {
            return $next($request);
        }

        $roles = self::routeRoles($request);
        // Someone without any of these roles is left to the role middleware's 403.
        if ($roles && $user->hasAnyRole($roles) && ! $user->canWriteAs($roles)) {
            return $request->expectsJson()
                ? response()->json(['message' => self::MESSAGE], 403)
                : back()->withInput()->with('error', self::MESSAGE);
        }

        return $next($request);
    }

    /** Role names from the route's role:A|B middleware. */
    public static function routeRoles(Request $request): array
    {
        return collect($request->route()?->gatherMiddleware() ?? [])
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'role:'))
            ->flatMap(fn ($m) => explode('|', explode(',', substr($m, 5))[0]))
            ->unique()->values()->all();
    }
}
