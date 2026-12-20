<?php


return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => [
        'https://mustafiz-foundation-job-portal.softwebsys.com',
        'https://mustafiz-foundation-job-dashboard.softwebsys.com',
        'https://job.mustafiz.org',
        'https://job-admin.mustafiz.org',
        'https://mustafiz.org',
        'http://localhost:3000',
        'http://localhost:3001',
    ],
    'allowed_origins_patterns' => [
        '#^https://.*\.vercel\.app$#',
        '#^https://.*\.mustafiz\.org$#',
    ],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 86400,
    'supports_credentials' => true,
];
