# TRIS Atmosphere — DEV art-direction prototype

Menu only; existing search, cards, dock, routes and widget layouts stay in place.
Nine scenes: sun, cloud, rain, fog, snow, storm, dawn, sunset, night. No rapid lightning flashes, video, WebGL or proprietary art. Three moving gradient layers and 24 lightweight particles at most. Material iteration 2: broad optical light boundaries in all scenes; wet glass bead trails for rain, three snow particle depths, dark violet-gray pressure masses and a slow internal glow plus wind-driven rain for storms. No flash, live blur, shader, photo assets or per-frame JavaScript. All motion is CSS transform/opacity; actual rendering cost still requires device profiling. Reduced-motion / Save-Data disable motion, visibility and search pause it. Device-level preference in Profile > Interface.

Weather uses the existing WeatherAPI forecast client and the provider's observed current condition, temperature, daylight and sunrise/sunset. A 10-minute per-city cache includes provider failures. Supported declared cities: Milan, Como, Rome. Unknown/missing city, unsupported code, stale data, disabled feature or failed request leaves the original background; never infer GPS or show fabricated live weather. Existing morning forecast outputs are unchanged.

DEV preview only: /menu?atmosphere=rain (or sun, cloud, fog, snow, storm, dawn, sunset, night). Clearly labelled Demo without a made-up temperature. Remove the query to return to live conditions.
Test: node tools/mobile/tests/AtmosphereSmoke.cjs; php artisan test tests/Unit/MenuAtmosphereWeatherTest.php.
Before release verify actual devices, profile toggle, keyboard/search, app suspend/resume, role preview, real provider credentials and cache, compact screens and all nine scenes. No widget migration yet.
