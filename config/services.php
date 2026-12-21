<?php

// All new employee applications use one review topic. Keep the existing
// config keys so senders, attachments and decision handlers agree on routing.
$requestsChat = env('TELEGRAM_REQUESTS_CHAT_ID', '-1003877800532');
$requestsThread = env('TELEGRAM_REQUESTS_THREAD_ID', '993');

return [

    'weatherapi' => [
        'key' => env('WEATHERAPI_KEY'),
        'dev_scene' => env('WEATHERAPI_DEV_SCENE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */
    'day_off' => [
        'profile_url' => env('DAY_OFF_PROFILE_URL'),
        'admin_chat_url' => env('DAY_OFF_ADMIN_CHAT_URL'),
    ],

    'vacation' => [
        'admin_chat_url' => env('VACATION_ADMIN_CHAT_URL'),
    ],

    'inventory' => [
        'applications_url' => env('INVENTORY_APPLICATIONS_URL'),
        'admin_chat_url' => env('INVENTORY_ADMIN_CHAT_URL'),
    ],

    'staff_forms' => [
        'chat_id' => $requestsChat,

        'day_off_telegram_review_enabled' => env('STAFF_FORMS_DAY_OFF_TELEGRAM_REVIEW_ENABLED', false),
        'vacation_telegram_review_enabled' => env('STAFF_FORMS_VACATION_TELEGRAM_REVIEW_ENABLED', false),
        'inventory_telegram_review_enabled' => env('STAFF_FORMS_INVENTORY_TELEGRAM_REVIEW_ENABLED', false),
        'inventory_thread_id' => $requestsThread,
        'salary_thread_id' => $requestsThread,
        'salary_telegram_decisions_enabled' => env('STAFF_FORMS_SALARY_TELEGRAM_DECISIONS_ENABLED', false),
        'schedule_telegram_decisions_enabled' => env('STAFF_FORMS_SCHEDULE_TELEGRAM_DECISIONS_ENABLED', false),
        'feedback_telegram_decisions_enabled' => env('STAFF_FORMS_FEEDBACK_TELEGRAM_DECISIONS_ENABLED', false),
        'schedule_thread_id' => $requestsThread,
        // Feedback uses its existing dedicated review topic. The general requests
        // thread can be a shift topic and must not silently capture feedback.
        'feedback_chat_id' => env('TELEGRAM_CHAT_ID_STAFF_FORMS', $requestsChat),
        'feedback_thread_id' => env('STAFF_FORMS_FEEDBACK_THREAD_ID', $requestsThread),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'oks_shift_assignments_enabled' => env('TELEGRAM_OKS_SHIFT_ASSIGNMENTS_ENABLED', false),
        'oks_shift_assignments_send_time' => env('TELEGRAM_OKS_SHIFT_ASSIGNMENTS_SEND_TIME', '06:15'),
        'scheduled_bot_token' => env('TELEGRAM_SCHEDULED_BOT_TOKEN'),
        'scheduled_webhook_secret' => env('TELEGRAM_SCHEDULED_WEBHOOK_SECRET'),
        'scheduled_webhook_allowed_chat_ids' => array_values(array_filter(array_map('trim', explode(',', env('TELEGRAM_SCHEDULED_WEBHOOK_ALLOWED_CHAT_IDS', ''))))),
        'scheduled_response_window_minutes' => env('TELEGRAM_SCHEDULED_RESPONSE_WINDOW_MINUTES', 60),
        'scheduled_summary_buffer_minutes' => env('TELEGRAM_SCHEDULED_SUMMARY_BUFFER_MINUTES', 5),
        'scheduled_summary_cutoff' => env('TELEGRAM_SCHEDULED_SUMMARY_CUTOFF', '22:00'),
        'scheduled_summary_enabled' => env('TELEGRAM_SCHEDULED_SUMMARY_ENABLED', false),
        'scheduled_summary_chat_id' => env('TELEGRAM_SCHEDULED_SUMMARY_CHAT_ID'),
        'weekly_operational_report_enabled' => env('TELEGRAM_WEEKLY_OPERATIONAL_REPORT_ENABLED', false),
        'scheduled_summary_thread_id' => env('TELEGRAM_SCHEDULED_SUMMARY_THREAD_ID'),
        'scheduled_delivery_grace_minutes' => env('TELEGRAM_SCHEDULED_DELIVERY_GRACE_MINUTES', 5),
        'oks_shift_opening_time' => env('TELEGRAM_OKS_SHIFT_OPENING_TIME', '09:00'),
        'oks_current_controls_enabled' => env('TELEGRAM_OKS_CURRENT_CONTROLS_ENABLED', false),
        // Disabled by default until Rich Message delivery is proven reliable in production.
        'rich_messages_enabled' => env('TELEGRAM_RICH_MESSAGES_ENABLED', false),
        'htmlbubbles' => [
            'enabled' => env('TELEGRAM_HTMLBUBBLES_ENABLED', false),
            'test_chat_id' => env('TELEGRAM_HTMLBUBBLES_TEST_CHAT_ID'),
            'test_thread_id' => env('TELEGRAM_HTMLBUBBLES_TEST_THREAD_ID'),
        ],
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'ip_resolve' => in_array(env('TELEGRAM_IP_RESOLVE'), ['v4', 'v6'], true)
            ? env('TELEGRAM_IP_RESOLVE')
            : 'v6',
        'admin_chat_id' => env('TELEGRAM_ADMIN_CHAT_ID'),
        'admin_thread_id' => env('TELEGRAM_ADMIN_THREAD_ID'),
        'apartment_access_chat_id' => env('TELEGRAM_APARTMENT_ACCESS_CHAT_ID', '-1002456236139'),
        'apartment_access_thread_id' => env('TELEGRAM_APARTMENT_ACCESS_THREAD_ID', '31330'),
        'shift_plan_chat_id' => env('TELEGRAM_SHIFT_PLAN_CHAT_ID'),
        'shift_plan_thread_id' => env('TELEGRAM_SHIFT_PLAN_THREAD_ID'),
        'shift_close_chat_id' => env('TELEGRAM_SHIFT_CLOSE_CHAT_ID', env('TELEGRAM_SHIFT_PLAN_CHAT_ID')),
        'shift_close_thread_id' => env('TELEGRAM_SHIFT_CLOSE_THREAD_ID', env('TELEGRAM_SHIFT_PLAN_THREAD_ID')),

        'chat_id_formweekend' => $requestsChat,
        'thread_id_formweekend' => $requestsThread,

        'chat_id_vacation' => $requestsChat,
        'thread_id_vacation' => $requestsThread,

        'chat_id_inventory' => $requestsChat,
        'thread_id_inventory' => $requestsThread,

        'chat_id_calendar' => env('TELEGRAM_TOMORROW_CHAT_ID', '-1002456236139'),
        'thread_id_calendar' => env('TELEGRAM_TOMORROW_THREAD_ID', '28636'),
        'weekly_days_off_enabled' => (bool) env('TELEGRAM_WEEKLY_DAYS_OFF_ENABLED', false),
        'weekly_days_off_time' => env('TELEGRAM_WEEKLY_DAYS_OFF_TIME', '08:00'),
        'weekly_days_off_chat_id' => env('TELEGRAM_CHAT_ID_WEEKLY_DAYS_OFF'),
        'weekly_days_off_thread_id' => env('TELEGRAM_THREAD_ID_WEEKLY_DAYS_OFF'),
        'chat_id_celebrations' => env('TELEGRAM_CHAT_ID_CELEBRATIONS'),
        'thread_id_celebrations' => env('TELEGRAM_THREAD_ID_CELEBRATIONS'),
        'birthday_chat_id' => env('TELEGRAM_BIRTHDAY_CHAT_ID'),
        'birthday_thread_id' => env('TELEGRAM_BIRTHDAY_THREAD_ID'),

        'work_webhook_secret' => env('TELEGRAM_WORK_WEBHOOK_SECRET'),
        'work_polling_enabled' => env('TELEGRAM_WORK_POLLING_ENABLED', false),
        'work_polling_systemd_enabled' => env('TELEGRAM_WORK_POLLING_SYSTEMD_ENABLED', false),
        'oks_recovery_enabled' => env('TELEGRAM_OKS_RECOVERY_ENABLED', false),
        'scheduled_delivery_systemd_enabled' => env('TELEGRAM_SCHEDULED_DELIVERY_SYSTEMD_ENABLED', false),
        'operations_alerts_enabled' => env('TELEGRAM_OPERATIONS_ALERTS_ENABLED', false),
        'work_action_max_age_minutes' => env('TELEGRAM_WORK_ACTION_MAX_AGE_MINUTES', 30),
        'work_backlog_callback_guard_enabled' => env('TELEGRAM_WORK_BACKLOG_CALLBACK_GUARD_ENABLED', false),
        // Save callback actions before acknowledging them; defer only Telegram message edits.
        'work_fast_callbacks_enabled' => env('TELEGRAM_WORK_FAST_CALLBACKS_ENABLED', true),

        'work_allowed_chat_ids' => array_filter(array_map(
            'trim',
            explode(',', env('TELEGRAM_WORK_ALLOWED_CHAT_IDS', ''))

        )),

        'main_bot_auto_replies_enabled' => env('TELEGRAM_MAIN_BOT_AUTO_REPLIES_ENABLED', false),
        'assistant_enabled' => env('TELEGRAM_ASSISTANT_ENABLED', true),
        'assistant_staff_chat_id' => env('TELEGRAM_ASSISTANT_STAFF_CHAT_ID'),
        'assistant_staff_thread_id' => env('TELEGRAM_ASSISTANT_STAFF_THREAD_ID'),
        'operational_observer_enabled' => env('TELEGRAM_OPERATIONAL_OBSERVER_ENABLED', false),
        'operational_chat_ids' => array_values(array_filter(
            array_map(
                'trim',
                explode(',', env('TELEGRAM_OPERATIONAL_CHAT_IDS', ''))
            )
        )),

        // Delivery stays disabled until its selected target has been validated.
        'evening_intelligence_delivery_enabled' => env('TELEGRAM_EVENING_INTELLIGENCE_DELIVERY_ENABLED', false),
        'evening_intelligence_delivery_mode' => env('TELEGRAM_EVENING_INTELLIGENCE_DELIVERY_MODE', 'centralized'),
        'evening_intelligence_central_chat_id' => env('TELEGRAM_EVENING_INTELLIGENCE_CENTRAL_CHAT_ID'),
        'evening_intelligence_central_thread_id' => env('TELEGRAM_EVENING_INTELLIGENCE_CENTRAL_THREAD_ID'),
        // Set only after the atomic morning sender is deployed, before the first eligible 08:00.
        'morning_recovery_from' => env('TELEGRAM_MORNING_RECOVERY_FROM'),
        'digest_districts' => [
            'navigli' => [
                'label' => env('TELEGRAM_DISTRICT_NAVIGLI_LABEL', 'Navigli'),
                'chat_id' => env('TELEGRAM_DISTRICT_NAVIGLI_CHAT_ID'),
                'duty_thread_id' => env('TELEGRAM_DISTRICT_NAVIGLI_DUTY_THREAD_ID'),
                'latitude' => env('TELEGRAM_DISTRICT_NAVIGLI_LATITUDE', 45.4514),
                'longitude' => env('TELEGRAM_DISTRICT_NAVIGLI_LONGITUDE', 9.1749),
            ],
            'lodi' => [
                'label' => env('TELEGRAM_DISTRICT_LODI_LABEL', 'Lodi'),
                'chat_id' => env('TELEGRAM_DISTRICT_LODI_CHAT_ID'),
                'duty_thread_id' => env('TELEGRAM_DISTRICT_LODI_DUTY_THREAD_ID'),
                'latitude' => env('TELEGRAM_DISTRICT_LODI_LATITUDE', 45.4470),
                'longitude' => env('TELEGRAM_DISTRICT_LODI_LONGITUDE', 9.2107),
            ],
            'certosa' => [
                'label' => env('TELEGRAM_DISTRICT_CERTOSA_LABEL', 'Certosa'),
                'chat_id' => env('TELEGRAM_DISTRICT_CERTOSA_CHAT_ID'),
                'duty_thread_id' => env('TELEGRAM_DISTRICT_CERTOSA_DUTY_THREAD_ID'),
                'latitude' => env('TELEGRAM_DISTRICT_CERTOSA_LATITUDE', 45.5040),
                'longitude' => env('TELEGRAM_DISTRICT_CERTOSA_LONGITUDE', 9.1357),
            ],
            'lambrate' => [
                'label' => env('TELEGRAM_DISTRICT_LAMBRATE_LABEL', 'Lambrate'),
                'chat_id' => env('TELEGRAM_DISTRICT_LAMBRATE_CHAT_ID'),
                'duty_thread_id' => env('TELEGRAM_DISTRICT_LAMBRATE_DUTY_THREAD_ID'),
                'latitude' => env('TELEGRAM_DISTRICT_LAMBRATE_LATITUDE', 45.4845),
                'longitude' => env('TELEGRAM_DISTRICT_LAMBRATE_LONGITUDE', 9.2370),
            ],
            'como' => [
                'label' => env('TELEGRAM_DISTRICT_COMO_LABEL', 'Como'),
                'chat_id' => env('TELEGRAM_DISTRICT_COMO_CHAT_ID'),
                'duty_thread_id' => env('TELEGRAM_DISTRICT_COMO_DUTY_THREAD_ID'),
                'latitude' => env('TELEGRAM_DISTRICT_COMO_LATITUDE', 45.8081),
                'longitude' => env('TELEGRAM_DISTRICT_COMO_LONGITUDE', 9.0852),
            ],
        ],

        'analytics_bot_token' => env('TELEGRAM_ANALYTICS_BOT_TOKEN'),
        'analytics_webhook_secret' => env('TELEGRAM_ANALYTICS_WEBHOOK_SECRET'),
        'analytics_polling_enabled' => env('TELEGRAM_ANALYTICS_POLLING_ENABLED', false),

        // Read-only forum digest route. Values are intentionally optional;
        // preview remains usable when no delivery route is configured.
        'digest_target_chat_id' => env('TELEGRAM_DIGEST_TARGET_CHAT_ID'),
        'digest_target_thread_id' => env('TELEGRAM_DIGEST_TARGET_THREAD_ID'),

        'mobility_targets' => env('TELEGRAM_MOBILITY_TARGETS'),
        'mobility_admin_targets' => env('TELEGRAM_MOBILITY_ADMIN_TARGETS'),
        'mobility_strike_chat_id' => env('TELEGRAM_MOBILITY_STRIKE_CHAT_ID'),
        'mobility_strike_thread_id' => env('TELEGRAM_MOBILITY_STRIKE_THREAD_ID'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
