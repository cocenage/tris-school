<?php

namespace App\Http\Controllers;

use App\Services\RolePreviewContext;
use App\Services\StaffDirectory;
use App\Services\Weather\MilanWeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class MenuAtmosphereController extends Controller
{
    public function __invoke(Request $request, RolePreviewContext $preview, MilanWeatherService $weather): JsonResponse
    {
        abort_unless(app()->environment('mobiledev'), 404);
        abort_unless($request->user()?->isApproved() && ! $preview->isActive(), 403);

        // Explicit visual QA only; the existing environment and session guards remain mandatory.
        // Never feed synthetic observations into operational weather services.
        if (config('services.weatherapi.dev_scene') === 'rain') {
            return response()->json([
                'available' => true,
                'city' => 'Милан',
                'scene' => 'rain',
                'night' => false,
                'temperature' => 12,
                'condition' => 'Демо · Дождь',
                'observed_at' => now()->timestamp,
                'demo' => true,
            ])->header('Cache-Control', 'private, no-store');
        }

        // A declared city is not GPS. Only explicitly supported cities are used.
        $city = match (mb_strtolower(StaffDirectory::city($request->user()))) {
            'милан', 'milano', 'milan' => ['milan', 'Милан', 45.4642, 9.1900],
            'комо', 'como' => ['como', 'Комо', 45.8081, 9.0852],
            'рим', 'roma', 'rome' => ['rome', 'Рим', 41.9028, 12.4964],
            default => null,
        };

        $result = ['available' => false, 'reason' => 'unsupported_city'];
        if ($city !== null && ! filled(config('services.weatherapi.key'))) {
            $result = ['available' => false, 'reason' => 'missing_api_key'];
        } elseif ($city !== null) {
            // Cache both successful and failed lookups per city, not per employee.
            // Never make weather a prerequisite for rendering the menu.
            try {
                $result = Cache::remember('menu-atmosphere:v1:'.$city[0], now()->addMinutes(10), function () use ($city, $weather): array {
                    $current = $weather->currentAtmosphere($city[2], $city[3]);
                    return $current === null ? ['available' => false, 'reason' => 'weather_unavailable'] : [
                        'available' => true,
                        'city' => $city[1],
                        ...$current,
                    ];
                });
            } catch (\Throwable) {
                $result = ['available' => false, 'reason' => 'weather_unavailable'];
            }
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
