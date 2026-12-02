<?php

return [
    'tdlib_base_url' => rtrim((string) env('TDLIB_BASE_URL', 'http://tdlib-service:8000'), '/'),
    'tdlib_internal_token' => (string) env('TDLIB_INTERNAL_TOKEN', ''),
    'tdlib_webhook_secret' => (string) env('TDLIB_WEBHOOK_SECRET', ''),
    'tdlib_timeout_seconds' => (int) env('TDLIB_TIMEOUT_SECONDS', 20),
    'store_bot_username' => (string) env('STORE_BOT_USERNAME', '@rajahemat_bot'),
    'display_timezone' => (string) env('RAJAHEMAT_DISPLAY_TIMEZONE', 'Asia/Jakarta'),
    'preview_draft_ttl_hours' => (int) env('RAJAHEMAT_PREVIEW_DRAFT_TTL_HOURS', 24),
    'preview_history_ttl_days' => (int) env('RAJAHEMAT_PREVIEW_HISTORY_TTL_DAYS', 7),
    'pacing_immediate_min_sec' => (int) env('RAJAHEMAT_PACING_IMMEDIATE_MIN_SEC', 3),
    'pacing_immediate_max_sec' => (int) env('RAJAHEMAT_PACING_IMMEDIATE_MAX_SEC', 7),
    'pacing_scheduled_min_sec' => (int) env('RAJAHEMAT_PACING_SCHEDULED_MIN_SEC', 1),
    'pacing_scheduled_max_sec' => (int) env('RAJAHEMAT_PACING_SCHEDULED_MAX_SEC', 3),
    'join_pacing_min_sec' => (int) env('RAJAHEMAT_JOIN_PACING_MIN_SEC', 30),
    'join_pacing_max_sec' => (int) env('RAJAHEMAT_JOIN_PACING_MAX_SEC', 60),
    'join_error_pacing_min_sec' => (int) env('RAJAHEMAT_JOIN_ERROR_PACING_MIN_SEC', 5),
    'join_error_pacing_max_sec' => (int) env('RAJAHEMAT_JOIN_ERROR_PACING_MAX_SEC', 10),
    'join_max_links_per_batch' => (int) env('RAJAHEMAT_JOIN_MAX_LINKS_PER_BATCH', 30),
];
