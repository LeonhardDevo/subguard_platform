# SubGuard Platform

SubGuard is a subscription management backend with a web frontend. The backend is a Laravel 12 REST API that stores customers, plans and subscriptions, creates the matching objects in Stripe, records payments from Stripe webhooks, retries failed payments and computes subscription analytics. The frontend is a Next.js application in `frontend/`.

## What it does

- **Accounts**: registration and login for business owners with JWT tokens (`tymon/jwt-auth`). Users have a role, `owner` or `admin`.
- **Customers**: create, read, update, delete and CSV import (`POST /api/customers/import`).
- **Plans**: create, read, update, delete. A plan has a price, a currency, an interval (`monthly`, `yearly` or `weekly`) and optional trial days.
- **Subscriptions**: list, create, show and cancel. There is no endpoint for changing the plan of an existing subscription.
- **Stripe**: when `STRIPE_SECRET` is set, creating a subscription also creates the Stripe customer, product, price and subscription, and canceling cancels it in Stripe. Without `STRIPE_SECRET`, subscriptions are stored locally only. There are also endpoints for a Stripe Checkout session, a Stripe billing portal session and Stripe Connect onboarding.
- **Webhooks**: `POST /api/webhooks/stripe` verifies the Stripe signature and handles `invoice.paid`, `invoice.payment_failed`, `customer.subscription.updated` and `customer.subscription.deleted`.
- **Failed payment retries**: up to three retries per failed payment, then the subscription is canceled.
- **Analytics**: MRR, ARR, active subscribers, churn rate, LTV, revenue by plan, subscriber growth and related figures, with PDF and CSV export.
- **Commission bookkeeping**: every recorded payment stores a commission amount and rate taken from the `platform_commission_rate` setting (1% by default). The code only records these numbers; it does not collect or transfer the commission.
- **Admin API** (`/api/admin/*`): owner list and details, subscriber limit and account lock, creating resources on behalf of an owner, system health, queue status and retry of failed jobs, global settings, webhook event list and reprocessing, optional TOTP two-factor authentication for admins.

The full route list is in `routes/api.php`.

## How it works

### Subscription flow

1. An owner registers (`POST /api/auth/register`) and receives a JWT.
2. The owner creates plans and customers through the API, or imports customers from CSV.
3. `POST /api/subscriptions` creates a subscription for a customer and a plan. If `STRIPE_SECRET` is set, the Stripe customer, product, price and subscription are created first. The local status starts as `trialing` when the plan has trial days and as `active` otherwise.
4. A subscriber limit applies to active and trialing subscriptions: `users.subscriber_limit` (50 by default) or the `default_free_tier_limit` global setting. When the limit is reached, the request is rejected with HTTP 422.

All Stripe API calls use the single key in `STRIPE_SECRET`. The Stripe Connect onboarding endpoints create an Express account and store its ID, but that ID is not used when customers, prices or subscriptions are created.

### Webhooks

- The signature is checked with `STRIPE_WEBHOOK_SECRET`. Requests without a valid signature get HTTP 400.
- Each event is stored in the `webhook_events` table, which has a unique `provider_event_id`. An event already stored with status `processed` is skipped. An event stored as `processing` or `failed` is processed again when Stripe delivers it again.
- `invoice.paid` creates a `Payment` with the commission fields, sets the subscription to `active`, takes `next_billing_date` from the invoice line period end, resolves open failed payments and fires `PaymentSucceeded`. The listener for that event generates an invoice and queues an email.
- `invoice.payment_failed` creates a failed `Payment` and a `FailedPayment` record, sets the subscription to `past_due` and fires `PaymentFailed`.
- `customer.subscription.deleted` sets the subscription to `canceled`. `customer.subscription.updated` copies the Stripe status.

### Failed payment retries

The schedule is defined in `app/Models/FailedPayment.php` (`MAX_RETRIES = 3`, `RETRY_INTERVALS = [24, 48, 72]` hours) and applied in `app/Services/PaymentRetryService.php`:

1. The first retry is due 24 hours after the failure.
2. If it fails, the second retry is due 48 hours after the first.
3. If that fails, the third retry is due 72 hours after the second, which is about 144 hours after the original failure.
4. If the third retry fails, the subscription is set to `canceled` with `cancel_reason = payment_failed_max_retries` and `SubscriptionCanceled` is fired.

A retry asks Stripe to pay the latest invoice of the subscription. If `STRIPE_SECRET` is not set, or the subscription has no Stripe ID, no charge is attempted and the retry is recorded as succeeded.

Retries run as queued jobs (`RetryFailedPaymentJob`), dispatched by the `PaymentFailed` listener and by the hourly `payments:process-retries` command, so the actual time depends on the scheduler and the queue worker.

### Analytics

`GET /api/analytics/dashboard` returns the figures computed in `app/Services/AnalyticsService.php`. The result is cached per user for 5 minutes in the configured cache store.

- **MRR**: sum over subscriptions with status `active` (trialing ones are excluded). Yearly prices are divided by 12, weekly prices are multiplied by 4.33.
- **Churn rate**: subscriptions canceled this month / (active subscriptions + subscriptions canceled this month), as a percentage.
- **LTV**: sum of succeeded payments / number of customers who have at least one succeeded payment.

## Technology stack

- **Backend**: Laravel 12, PHP 8.4. The Docker image is `php:8.4-fpm` and `composer.lock` contains packages that require PHP 8.4.1 or newer, although `composer.json` still declares `^8.2`.
- **Database**: PostgreSQL 16.
- **Cache and queues**: Redis 7.
- **Authentication**: JWT (`tymon/jwt-auth`).
- **Payments**: Stripe PHP SDK.
- **PDF and CSV**: `barryvdh/laravel-dompdf`, `league/csv`.
- **Docker Compose services**: `app` (PHP-FPM), `nginx`, `postgres`, `redis`, `queue-worker`, `scheduler`. The frontend has no container.
- **CI**: `.github/workflows/ci.yml` defines four jobs: `lint` (Pint), `test` (PHPUnit against PostgreSQL with a 70% minimum coverage), `security` (`composer audit`) and `build` (builds the Docker images on pushes to `main`; they are not published to a registry).
- **Frontend**: Next.js 16 (App Router), React 19, TypeScript, Tailwind CSS 4.

## Getting started

### Prerequisites

- Docker with Docker Compose.
- Node.js 20.9 or newer and npm, for the frontend.
- To run PHP commands outside Docker: PHP 8.4.1 or newer with the `pdo_pgsql` and `redis` extensions (plus `pdo_sqlite` for the tests), and Composer.

### Backend

`docker-compose.yml` mounts the project directory into the containers, so the `vendor/` directory and the `.env` file must exist in the project directory itself.

1. Create the environment file:
   ```bash
   cp .env.example .env
   ```
2. Build the image, install the PHP dependencies and generate the keys:
   ```bash
   docker compose build
   docker compose run --rm app composer install
   docker compose run --rm app php artisan key:generate
   docker compose run --rm app php artisan jwt:secret
   ```
3. Start the services and run the migrations:
   ```bash
   docker compose up -d
   docker compose exec app php artisan migrate
   ```
4. Seed the global settings and the admin user. Set `ADMIN_PASSWORD` in `.env` first:
   ```bash
   docker compose exec app php artisan db:seed --class=GlobalSettingSeeder
   docker compose exec app php artisan db:seed --class=AdminSeeder
   ```

The API is then available at `http://localhost:8000/api`, and the health check at `http://localhost:8000/api/health`.

About seeding:

- `AdminSeeder` creates or updates the user `admin@subguard.com` with the password from `ADMIN_PASSWORD`. If the variable is empty, the admin user is not created and a warning is printed. There is no default password.
- `php artisan db:seed` without `--class` runs `DatabaseSeeder`, which also creates a `test@example.com` user with the default password of the user factory. Use it only for local development.

### Environment variables

The variables come from `.env.example`.

| Variable | Purpose |
| --- | --- |
| `APP_KEY` | Set by `php artisan key:generate`. |
| `JWT_SECRET` | Set by `php artisan jwt:secret`. |
| `DB_*` | PostgreSQL connection. |
| `REDIS_*` | Redis connection. `REDIS_CLIENT=phpredis` requires the PHP `redis` extension. |
| `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` | Stripe API keys and the webhook signing secret. |
| `ADMIN_PASSWORD` | Password for the admin user created by `AdminSeeder`. |
| `FRONTEND_URL` | Origin allowed by CORS (`config/cors.php`) and base address of the password reset link (`config/auth.php`). |
| `MAIL_*` | Outgoing mail. |
| `AWS_*` | S3 bucket used for invoice PDFs. |

In Docker Compose, `DB_HOST`, `REDIS_HOST`, `CACHE_STORE`, `QUEUE_CONNECTION` and `SESSION_DRIVER` are set in `docker-compose.yml` and override `.env`. If `DB_DATABASE`, `DB_USERNAME` or `DB_PASSWORD` is empty in `.env`, the default from `docker-compose.yml` is used. The published API port is `APP_PORT` (8000 by default).

### Background processing

- The `scheduler` service runs `php artisan schedule:run` every minute. The schedule (`routes/console.php`) runs `subscriptions:process-trial-expirations` daily and `payments:process-retries` hourly.
- The `queue-worker` service runs `php artisan queue:work redis` without a `--queue` option, so it only reads the `default` queue. Payment retry jobs go to the `payments` queue and emails to the `emails` queue. To process them, run a worker for those queues:
  ```bash
  docker compose exec app php artisan queue:work redis --queue=default,payments,emails
  ```

### Stripe webhook

Point a Stripe webhook endpoint at `/api/webhooks/stripe`, subscribe it to `invoice.paid`, `invoice.payment_failed`, `customer.subscription.updated` and `customer.subscription.deleted`, and put its signing secret in `STRIPE_WEBHOOK_SECRET`.

### Frontend

```bash
cd frontend
npm install
echo "NEXT_PUBLIC_API_URL=http://localhost:8000/api" > .env.local
npm run dev
```

`frontend/lib/api.ts` reads the API address from `NEXT_PUBLIC_API_URL` and falls back to `http://localhost:8004/api` when it is not set, so set it to the address of the backend. The Next.js development server uses port 3000 by default, which matches the default value of `FRONTEND_URL`.

### Running tests

```bash
php artisan test
```

`phpunit.xml` configures an in-memory SQLite database, the `array` cache and the `sync` queue. Environment variables that are already set take precedence over `phpunit.xml`. Do not run the tests in the `app` container without overriding them: `docker-compose.yml` sets `DB_CONNECTION` and `DB_DATABASE` there, and the tests would rebuild the application database.

The suite has 375 tests in `tests/Feature` and `tests/Unit`. They cover authentication, the password reset flow, customers, plans, subscriptions, invoices, analytics, the Stripe webhook endpoint, the admin API, the payment retry logic, checkout, Stripe Connect onboarding, admin two-factor authentication and rate limiting.

## Security

- **Authentication**: all API routes require a JWT, except the health check, the Stripe webhook, registration, login and the password reset routes.
- **Rate limiting**: every route in `routes/api.php` passes through the `throttle:60,1,api` middleware of the `api` group, a general limit of 60 requests per minute for a client. In addition, registration and login share `throttle:5,1,auth`, the two password reset routes declare `throttle:3,1` each, the Stripe webhook `throttle:30,1,webhooks`, and the authenticated and admin routes `throttle:60,1`. The third parameter names a counter, so these limits are counted separately and each applies as declared.
- **Authorization**: policies allow viewing, updating and deleting a customer or a plan, and viewing and canceling a subscription, only for the user who owns it. List endpoints and invoice endpoints are filtered by the authenticated user. Admin routes require the `admin` role and, when the admin has enabled two-factor authentication, a TOTP code in the `X-2FA-Code` header. The two-factor setup, confirm and disable routes are exempt from the header check: disable validates the code sent in the request body, and confirm refuses to replace a secret while two-factor authentication is enabled, so it has to be disabled with the current code first.
- **Webhook verification**: Stripe signatures are verified before an event is processed.
- **Type casting**: money columns are `decimal` in the database and in the model casts; date columns are cast to date objects.

## API quick start

The examples use the default local address.

1. Log in:
   ```http
   POST http://localhost:8000/api/auth/login
   Content-Type: application/json

   {
     "email": "owner@yourcompany.com",
     "password": "your-password"
   }
   ```
   The response contains `data.token`, `data.token_type` and `data.expires_in`. Send the token with every other request as `Authorization: Bearer {token}`.

2. Create a customer:
   ```http
   POST http://localhost:8000/api/customers
   Authorization: Bearer {token}
   Content-Type: application/json

   {
     "name": "John Doe",
     "email": "john@example.com",
     "external_id": "user_12345"
   }
   ```
   `phone`, `external_id` and `status` are optional. The response contains the customer in `data`, including its `id`.

3. List plans:
   ```http
   GET http://localhost:8000/api/plans
   Authorization: Bearer {token}
   ```
   The response is a paginated list of the plans of the authenticated user.

4. Create a subscription:
   ```http
   POST http://localhost:8000/api/subscriptions
   Authorization: Bearer {token}
   Content-Type: application/json

   {
     "customer_id": 15,
     "plan_id": 2
   }
   ```
   The request accepts only `customer_id` and `plan_id`.

5. Check the status of a customer's subscriptions:
   ```http
   GET http://localhost:8000/api/subscriptions?customer_id=15
   Authorization: Bearer {token}
   ```
   The `status` field is one of `active`, `trialing`, `past_due`, `canceled`, `paused` or `incomplete`.

## License

MIT. See [LICENSE](LICENSE).
