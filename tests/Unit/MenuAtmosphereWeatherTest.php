<?php

use App\Services\Weather\MilanWeatherService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['services.weatherapi.key' => 'unit-test-key']);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 13:00', 'Europe/Rome'));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('maps observed current weather to a menu scene without changing the shift forecast contract', function (int $code, int $day, string $scene) {
    Http::fake(['api.weatherapi.com/*' => Http::response([
        'current' => ['condition' => ['code' => $code], 'is_day' => $day, 'temp_c' => 8.6,
            'last_updated_epoch' => CarbonImmutable::now('Europe/Rome')->timestamp],
        'forecast' => ['forecastday' => []],
    ])]);

    expect(app(MilanWeatherService::class)->currentAtmosphere(45.4642, 9.1900))
        ->toMatchArray(['scene' => $scene, 'temperature' => 9, 'night' => $day === 0]);
})->with([
    [1000, 1, 'sun'], [1000, 0, 'night'], [1006, 1, 'cloud'],
    [1183, 0, 'rain'], [1030, 1, 'fog'], [1213, 1, 'snow'], [1276, 1, 'storm'],
]);

it('uses provider sunset for twilight and ignores stale observations', function () {
    $now = CarbonImmutable::parse('2026-12-05 16:40', 'Europe/Rome');
    CarbonImmutable::setTestNow($now);
    $response = [
        'current' => ['condition' => ['code' => 1000], 'is_day' => 1, 'temp_c' => 8,
            'last_updated_epoch' => $now->timestamp],
        'forecast' => ['forecastday' => [['date' => '2026-12-05', 'astro' => ['sunrise' => '07:45 AM', 'sunset' => '04:42 PM']]]],
    ];
    $stale = $response;
    $stale['current']['last_updated_epoch'] -= 4 * 3600;
    Http::fake(['api.weatherapi.com/*' => Http::sequence()->push($response)->push($stale)]);
    $weather = app(MilanWeatherService::class);
    expect($weather->currentAtmosphere(45.4642, 9.1900)['scene'])->toBe('sunset')
        ->and($weather->currentAtmosphere(45.4642, 9.1900))->toBeNull();
});
