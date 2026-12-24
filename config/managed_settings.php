<?php

use App\Models\SystemSetting;

/*
| The .env values that the dashboard can override. They are kept here so
| `php artisan config:cache` stores them; SystemSettingsManager reads them
| when the configuration is cached.
*/
return array_combine(
    SystemSetting::ALLOWED_KEYS,
    array_map(fn (string $key) => env($key), SystemSetting::ALLOWED_KEYS)
);
