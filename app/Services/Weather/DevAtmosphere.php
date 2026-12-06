<?php

namespace App\Services\Weather;

/** Explicit local visual QA fixture; never consumed by operational forecasts. */
final class DevAtmosphere
{
    public static function snapshot(): ?array
    {
        if (! app()->environment('mobiledev')) {
            return null;
        }
        $scene = config('services.weatherapi.dev_scene');
        $labels = [
            'rain' => ['Дождь', 12], 'storm' => ['Гроза', 15],
            'snow' => ['Снег', -2], 'fog' => ['Туман', 8],
            'cloud' => ['Облачно', 11], 'sun' => ['Ясно', 20],
            'dawn' => ['Рассвет', 9], 'sunset' => ['Закат', 14],
            'night' => ['Ночь', 7],
        ];
        if (! is_string($scene) || ! isset($labels[$scene])) {
            return null;
        }
        return [
            'available' => true, 'city' => 'Милан', 'scene' => $scene,
            'night' => $scene === 'night', 'temperature' => $labels[$scene][1],
            'condition' => 'Демо · '.$labels[$scene][0],
            'observed_at' => now()->timestamp, 'demo' => true,
        ];
    }
}
