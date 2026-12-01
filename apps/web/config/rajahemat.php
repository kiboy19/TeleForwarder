<?php

return [
    'tdlib_base_url' => rtrim((string) env('TDLIB_BASE_URL', 'http://tdlib-service:8000'), '/'),
    'tdlib_internal_token' => (string) env('TDLIB_INTERNAL_TOKEN', ''),
    'tdlib_webhook_secret' => (string) env('TDLIB_WEBHOOK_SECRET', ''),
    'tdlib_timeout_seconds' => (int) env('TDLIB_TIMEOUT_SECONDS', 20),
    'store_bot_username' => (string) env('STORE_BOT_USERNAME', '@rajahemat_bot'),
    'display_timezone' => (string) env('RAJAHEMAT_DISPLAY_TIMEZONE', 'Asia/Jakarta'),
];
