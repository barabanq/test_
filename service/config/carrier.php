<?php

return [
    'base_url' => env('CARRIER_BASE_URL', 'http://platform-mock:8081'),
    'app_id' => env('CARRIER_APP_ID', ''),
    'password' => env('CARRIER_PASSWORD', ''),
    'daily_amount' => env('CARRIER_DAILY_AMOUNT', '5.00'),
    'currency' => env('CARRIER_CURRENCY', 'XTS'),
    'shortcode' => env('CARRIER_SHORTCODE', '1234'),
    'max_grace_attempts' => (int) env('CARRIER_MAX_GRACE_ATTEMPTS', 3),
    'max_throttle_retries' => (int) env('CARRIER_MAX_THROTTLE_RETRIES', 3),
];
