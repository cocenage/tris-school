<?php

return [
    'enabled' => env('TRIS_ANDROID_DOWNLOAD_ENABLED', false),
    'version' => env('TRIS_ANDROID_DOWNLOAD_VERSION', '1.0'),
    // Keep the APK outside the web root and git. Only this fixed file is served.
    'path' => storage_path('app/releases/TRIS-Academy.apk'),
];
