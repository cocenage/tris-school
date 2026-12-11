<?php

namespace App\Services\Weather;

/** Visual density, not a meteorological warning or an operational threshold. */
final class AtmosphereIntensity
{
    public static function forCondition(string $scene, int $code): int
    {
        if (! in_array($scene, ['rain', 'snow', 'storm'], true)) {
            return 100;
        }

        return match ($code) {
            // Patchy/light precipitation, drizzle and light showers.
            1063, 1066, 1069, 1072, 1150, 1153, 1168, 1180, 1183,
            1198, 1204, 1210, 1213, 1240, 1249, 1255, 1261 => 25,
            // Moderate precipitation and thunder without confirmed heavy rain.
            1087, 1171, 1186, 1189, 1201, 1207, 1216, 1219, 1237,
            1243, 1252, 1258, 1264, 1273, 1279 => 60,
            // Heavy, torrential precipitation and blizzard.
            1114, 1117, 1192, 1195, 1222, 1225, 1246, 1276, 1282 => 100,
            default => 60,
        };
    }
}
