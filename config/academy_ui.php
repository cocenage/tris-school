<?php

return [
    // Web rollout only. Does not grant access to native login or DEV services.
    'v1_enabled' => (bool) env('TRIS_UI_V1_ENABLED', false),
];
