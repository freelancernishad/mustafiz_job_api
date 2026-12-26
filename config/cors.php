<?php

$origins = [
    'https://mustafiz-foundation-job-portal.softwebsys.com',
    'https://mustafiz-foundation-job-dashboard.softwebsys.com',
    'https://job.mustafiz.org',
    'https://job-admin.mustafiz.org',
    'https://mustafiz.org',
];

// Extra origins (comma separated) without a code change, e.g. a new domain.
foreach (array_filter(array_map('trim', explode(',', (string) env('ALLOWED_ORIGINS', '')))) as $origin) {
    $origins[] = rtrim($origin, '/');
}

if (env('APP_ENV', 'production') !== 'production') {
    $origins[] = 'http://localhost:3000';
    $origins[] = 'http://localhost:3001';
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    // Exact origins only — no *.vercel.app / *.mustafiz.org patterns (#20).
    'allowed_origins' => array_values(array_unique($origins)),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Authorization', 'Accept', 'X-Requested-With'],
    'exposed_headers' => [],
    'max_age' => 3600,
    // Exact origins only (no wildcards), so credentialed CORS is safe for browser clients.
    'supports_credentials' => true,
];
