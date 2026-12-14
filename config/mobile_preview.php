<?php

return [
    // Explicit, fail-closed production pilot. Never enables mobiledev services.
    'browser_callback' => env('TRIS_BROWSER_OAUTH_CALLBACK', 'https://academy.trisservice.eu/telegram/oauth/callback'),
    // UI rollout is independent of the restricted preview-login pilot.
    'shell_enabled' => env('TRIS_ACADEMY_SHELL_ENABLED', true),
    'enabled' => env('TRIS_MOBILE_PREVIEW_ENABLED', false),
    'user_ids' => env('TRIS_MOBILE_PREVIEW_USER_IDS', ''),
    'telegram_client_id' => env('TRIS_PREVIEW_TELEGRAM_CLIENT_ID', '8702192462'),
    'telegram_client_secret' => env('TRIS_PREVIEW_TELEGRAM_CLIENT_SECRET'),
    'telegram_redirect_uri' => 'https://app188385556-login.tg.dev/tglogin',
];
