<?php

return [
    /*
     * Vue 3 Focus Control is the public entry for active admins/supervisors.
     * The Classic Focus route remains available as a fallback.
     *
     * Emergency rollback without code changes:
     * FOCUS_V2_ENABLED=false, then php artisan optimize:clear.
     * This disables all V2 API endpoints and makes the checks landing page
     * point back to Classic Focus. Never bypass per-user authorization.
     */
    'enabled' => (bool) env('FOCUS_V2_ENABLED', true),

    // Production cleanup is explicit and only targets discarded drafts.
    'production_media_prune' => (bool) env('FOCUS_V2_PRODUCTION_MEDIA_PRUNE', false),

    // Disabled by default: opt in to anonymous timing/size telemetry while
    // profiling slow shared hosting. Never log file names or file contents.
    'media_performance_logs' => (bool) env('FOCUS_V2_MEDIA_PERFORMANCE_LOGS', false),
];
