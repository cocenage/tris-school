<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return new RedirectResponse(route('landing.page'));
        }

        if (! $user->isApproved()) {
            // Focus V2 API expects a JSON rejection, not an HTML login redirect
            // that fetch could follow and misinterpret as a successful response.
            if ($request->expectsJson() && $request->routeIs('page-checks.control.focus-v2.*')) {
                return response()->json(['message' => 'У вас нет доступа к этому действию.'], 403);
            }
            // Livewire can replace the redirector with a component redirector.
            // Middleware must always return an actual HTTP response.
            return new RedirectResponse(route($user->accessRouteName()));
        }

        return $next($request);
    }
}