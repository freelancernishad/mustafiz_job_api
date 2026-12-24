# Mustafiz Foundation API (Laravel)

Backend API for the Mustafiz Foundation job portal and admin dashboard.

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan jwt:secret
php artisan migrate
# Optional first admin + allowed origins + starter categories:
# set SEED_ADMIN_EMAIL / SEED_ADMIN_PASSWORD in .env, then:
php artisan db:seed
php artisan serve
```

Required env: database, `JWT_SECRET`, mail, `FRONTEND_URL`,
`DASHBOARD_URL`, `GOOGLE_CLIENT_ID`, Stripe keys + webhook secret,
and S3 (`AWS_*`) for uploads. See `.env.example`.

## Tests

```bash
php artisan test
```

Tests run on in-memory SQLite with array mail/cache (see `phpunit.xml`).
Live Stripe/Google/S3/SMTP are not exercised by the test suite.
