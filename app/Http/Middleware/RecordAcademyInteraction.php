<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RecordAcademyInteraction
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();
        $route = $request->route()?->getName();
        if (! $user?->isApproved() || ! $user->is_active || ! $route
            || $response->getStatusCode() >= 400
            || ! preg_match('/^(page-|tea\\.|antigoccia\\.)/', $route)) {
            return $response;
        }

        $kind = $request->isMethod('GET') ? 'view' : (
            in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? 'action' : null
        );
        if ($kind !== null) {
            try {
                DB::connection('analytics')->table('academy_interaction_events')->insert([
                    'user_id' => $user->id,
                    'route' => substr($route, 0, 120),
                    'kind' => $kind,
                    'created_at' => now(),
                ]);
            } catch (Throwable $exception) {
                Log::warning('Academy interaction recording unavailable', ['exception_type' => $exception::class]);
            }
        }

        return $response;
    }
}
