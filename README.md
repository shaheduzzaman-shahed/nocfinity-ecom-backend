# Nocfinity Backend — Laravel REST API

The Laravel 13 backend powers the Nocfinity e-commerce platform and serves as the single source of truth for authentication, RBAC permissions, catalog management, cart & checkout calculations, Stripe payment webhooks, inventory locking, and transactional emails.

For full system setup, environment variables, and API specifications, see the root [README.md](../README.md), [API Documentation](../docs/api-documentation.md), and [Architecture & Business Rules](../docs/architecture-and-business-rules.md).

## Tech Stack

- **Framework:** Laravel 13 (PHP 8.2+)
- **Authentication:** Laravel Sanctum (isolated customer & staff tokens)
- **RBAC:** `spatie/laravel-permission` (`guard_name = 'web'`, `Gate::before` for `super-admin`)
- **Database:** MySQL 8 (Eloquent ORM with `SELECT ... FOR UPDATE` transactions)
- **Payments:** `stripe/stripe-php` (PaymentIntents & signed webhook receiver)
- **Mail:** SMTP (`Mailpit` / `Mailhog` on port `1025`)
- **Testing & Linting:** Pest (`php artisan test`), Laravel Pint (`./vendor/bin/pint`)

## Response Envelope

All `/api/v1/*` endpoints return JSON matching `App\Http\Traits\ApiResponse`:

```json
{
  "success": true,
  "message": "Operation completed successfully.",
  "data": {}
}
```

Validation and authorization errors return:

```json
{
  "success": false,
  "message": "Error summary.",
  "errors": {}
}
```

## Quick Start

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
# Update DB_*, STRIPE_*, and MAIL_* variables in .env
php artisan migrate --seed
php artisan storage:link
php artisan serve --port=8000
```

## Verification Commands

```bash
php artisan test
./vendor/bin/pint --dirty
php artisan route:list --path=api
```
