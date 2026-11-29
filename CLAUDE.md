# PSX Backend (Laravel 10)

REST API for the PSX analysis platform.

## Stack

- **PHP** 8.1+ / **Laravel** 10
- **Database**: PostgreSQL only (single database with two user roles: `postgres` for DDL, `psx_user` for runtime)
- **Auth**: Laravel Sanctum personal access tokens (bearer only; the only cookie is the short-lived Google sign-in state); Google sign-in via Socialite (stateless). The `/admin` panel alone uses a session guard (`admin`)
- **Admin UI**: Filament 3.3 (Livewire 3)
- **HTTP Client**: Guzzle 7
- **Dev tools**: Laravel Pint (linter), Ignition (error pages), Sail (Docker), PHPUnit 10 + Mockery

## Common Commands

```bash
php artisan serve                        # dev server → :8000
php artisan tinker                       # REPL
php artisan pint                         # lint / auto-fix code style
./vendor/bin/phpunit                     # run tests
php artisan test                         # alias for phpunit
php artisan route:list                   # view all routes
php artisan cache:clear                  # clear app cache
```

⚠️ **DO NOT use migrations or seeders.** Database schema is managed externally. See schema.sql in project root.

## Directory Structure

```
app/
├── Http/Controllers/API/   # All API controllers (one per domain)
├── Models/                 # Eloquent models
├── Billing/                # Paddle/ = shared Paddle Billing module (identical in every app); PaddleHooks.php = PSX adapter
├── Http/Middleware/        # incl. AuthenticateMcp (mcp.auth), EnsureUserIsActive (active), VerifyCacheHookSecret (cache.hook)
├── Filament/               # Admin panel resources, pages, widgets
├── Services/               # Business logic services (EntitlementService, McpTokenService, DataIntegrity/*, etc.)
├── Traits/                 # HasUuid
├── Providers/              # Service providers (AppServiceProvider registers the UUID PersonalAccessToken model)
└── Console/Commands/       # Artisan commands (admin:create, user:create)
routes/
├── api.php                 # /api/* (public on top, auth:sanctum web group, cache hooks at the bottom)
└── mcp.php                 # /mcp endpoint + OAuth discovery, /oauth/register, /oauth/token (no /api prefix)
```

There is nothing under `database/`: no migrations, seeders or factories.

## Controllers

All controllers extend `App\Http\Controllers\API\BaseController`. Pattern:

```php
class FooController extends BaseController
{
    public function getData(Request $request)
    {
        // validate, query, return
        return $this->sendResponse($data, 'Success message');
    }
}
```

## Models

Most domain models extend `PgsqlModel`, an empty base class (it sets nothing; everything runs on the default `pgsql` connection). Many tables have no model and are read with `DB::table()` / raw SQL. Core models:

| Model | Table | Notes |
|-------|-------|-------|
| `Stock` | `stocks` | UUID PK; links to exchange, sector, asset |
| `StockPrice` | `stock_prices` | bigint PK; UNIQUE(stock_id, date); OHLC + volume |
| `Index` | `indices` | Market indices (KSE100 etc.) |
| `IndexPrice` | `index_prices` | Daily index OHLC + volume |
| — (no model) | `index_stocks` | M2M with weightage |
| `Sector` | `sectors` | name + total_stocks count |
| `BoardMeeting` | `board_meetings` | bigint PK; UNIQUE(stock_id, date, time) |
| — (no model) | `financial_data` | Flat row/col table: keyed by (symbol, statement, type, table_name, identifier, header) |
| `FinancialRatio` | `financial_ratios` | UUID PK; sector_id nullable (null = universal ratio); metadata JSONB |
| — (no model) | `uin_settlement_data` | UNIQUE(stock_id, settlement_date) |
| — (no model) | `sector_data_points` | dimensions JSONB; UNIQUE(sector_id, dimensions, year); read by `SectorFundamentalsController`, which derives its filters from the distinct dimension keys/values; currently empty. The MCP monthly sector tools (`get_auto_sales`, `get_cement_dispatches`, `get_fertilizer_offtake`, `get_omc_fuel_sales`) do not use it: `SectorMonthlyDataService` reads AskAnalyst (`api.askanalyst.com.pk/api/sector/{autos,cement,fertilizer,omc}`, no login) live, cached 6 h (filter options 24 h) |

### Financial results (newer, JSONB-based)
`financial_results` (owner: `psx_user`) — stores structured results as JSONB per stock+period. Separate from `financial_data` (flat key/value). UNIQUE(stock_id, period_type, period_name).

### Technical indicators
`stock_indicators` (owner: `psx_user`) — JSONB `data` keyed by (stock_id, timeframe, date). Timeframe is a string (e.g. `"1D"`, `"1W"`).

### FIPI/LIPI tables
- `fipi_lipi_trading_data` — sector-level flows; currency defaults to **USD** (note: inconsistency vs market table)
- `fipi_lipi_market_data` — market-type flows; currency defaults to **PKR**
- 7 pre-built database views: `v_sector_view`, `v_investor_type_view`, `v_market_view`, `v_daily_sector_summary`, `v_daily_investor_summary`, `v_fipi_activity`, `v_top_sectors_by_value` (no app code reads them)

### Infrastructure / operational tables
| Table | Purpose |
|-------|---------|
| `jobs_history` | ETL/scraping job runs — status: running/success/failed/skipped |
| `stock_rescrape_queue` | Queue for re-fetching stale stock data (owned by `psx_user`) |
| `stock_share_changes_audit` | Audit trail for shares-outstanding changes |
| `scoring_criteria` | Weighted rules for performance scoring (metric_name UNIQUE) |
| `result_logs` | EPS snapshot log by date + symbol |
| `splits` | Stock splits — keyed by **symbol** string, not stock_id |
| `payout_history` | Raw payout records (dividend/bonus/rights) separate from corporate_actions |

### Legacy tables (no app code)
The Investfolio portfolio/tax/chat/watchlist tables (`portfolios` → `trades` / `buy_lots` → `completed_trades` → `deductions` + `tax_payables` + `dividends`, plus `watchlists`, `ai_chats`, `connected_accounts`, `currency_rates`, …) are still in the schema but nothing in this app reads them; their models were removed. Don't drop them from here: external scrapers may still use some.

### Subscription / billing tables
`subscription_plans` → `subscription_plan_features` / `subscription_plan_prices` (`paddle_price_id`) → `user_subscriptions` (one row per user: the plan it grants now) → `subscription_history` + `subscription_feature_usage`. Paddle's own state is in `paddle_subscriptions`, `paddle_transactions`, `paddle_adjustments` and `paddle_webhook_events` (see Billing).

### DB users
Two Postgres users share the schema: `postgres` (DDL owner of most tables) and `psx_user` (owns scraping/ingestion tables: `financial_results`, `stock_indicators`, `stock_rescrape_queue`). The Laravel app connects as `psx_user` in production.

## Authentication

Authenticated web routes sit in the `['auth:sanctum', 'abilities:web', 'active']` group. Web logins issue `psx-web` tokens (ability `web`, 30-day expiry, newest 5 kept). MCP tokens (ability `mcp`, name `mcp:*`) are accepted only by `/mcp`; never prune or revoke them from auth flows:
- **Manual connections** (MCP Integration page → `POST /api/mcp/connections`) issue a token that does not expire; it can also be put in the URL path (`/mcp/{token}`) for clients that only take an address. Revoke it from the page.
- **OAuth connections** (`McpOAuthController`, `McpTokenService`): OAuth 2.1 code flow with PKCE (S256) and dynamic client registration. Access tokens last 30 days; refresh tokens rotate on every use and the connection ends after 90 idle days. The token endpoint requires the `client_id` and `redirect_uri` of the authorization request. Self-registered client names are cleaned and shown as unverified on the consent screen, and the frontend only redirects to a URL the backend approved (`GET /api/oauth/clients/{id}?redirect_uri=` returns `deny_redirect` only for a registered `redirect_uri`).

Most data-read routes are public.

Email/password signups must verify their email (signed link → `GET /api/auth/email/verify/{id}/{hash}` → frontend `/auth/verify-email?status=`). Google sign-in: `GET /api/auth/google/redirect` creates the OAuth state and binds it to the browser with a 10-minute httpOnly cookie (`google_oauth_state`, path `/api/auth/google`, `Secure` when the request is https: needs `TRUSTED_PROXIES` behind a TLS proxy); the callback checks it before exchanging Google's code (`invalid_state` otherwise), then hands the frontend a one-time code in the URL fragment (`/auth/callback#code=`), exchanged at `POST /api/auth/google/exchange`; tokens never appear in URLs.

Auth rules and emails come from the **shared Authentication module** (`Mansoor\Shared\Authentication` in the shared Composer package `mansoor/laravel-shared` (private repo github.com/muhammad-mansoor9/laravel-shared, source at `D:\Software\shared\laravel-shared`), used by LeadGen, TickerPilot and Investfolio: change it there, tag a version and `composer update mansoor/laravel-shared`, never edit `vendor/`; see its `docs/authentication.md`): case-insensitive email lookup and password checks, Google redirect + account linking (verified email only; an unverified account is taken back from whoever registered it), forgot/reset (never reveals whether an email exists), signed verification links, the reset and verification emails (overridable per app: translations, `authentication.mail.subjects` / `views`, or `AuthenticationHooks::mail`). Investfolio's side: `config/authentication.php` (verification `link`, Google cookie `google_oauth_state` on `/api/auth/google`, reset link `/auth/reset-password`) and `App\Auth\AuthenticationHooks` (psx-web vs mcp:* tokens, `image`/`provider`). `AuthController` keeps the routes, JSON, Sanctum web tokens and the one-time Google code. The Google state cookie now holds JSON (`{"state": …}`). The module also offers phone + password and phone + SMS-code sign-in (Twilio, or any `SmsSender` driver), password recovery by email code or SMS, and a ready JSON account API for mobile apps (`/api/auth/v1/*`, `psx-mobile` tokens with the web ability, ended with psx-web on sign-out / deactivation). All are **off** here (`authentication.methods`, `AUTH_API_ENABLED`); turning phone methods on needs `../upgrade-phone-auth.sql` on existing databases.

Emails (`Mansoor\Shared\Authentication\Notifications\VerifyEmailLink`, `ResetPassword`) implement `ShouldQueue`. With `QUEUE_CONNECTION=sync` (the default here) they are sent during the request; switching to a real queue needs a running `queue:work` worker or no emails go out.

## Cache hooks (daily data jobs)

The external scraping jobs call `POST /api/admin/cache-update`, `POST /api/admin/cache-clear` and `GET /api/admin/cache-stats` (`CacheUpdateController`) with the header `X-Cache-Hook-Secret: <CACHE_HOOK_SECRET>`. The `cache.hook` middleware compares it with `hash_equals` and refuses every request (401) while `CACHE_HOOK_SECRET` is empty. `cache-clear` forgets every per-date key the update writes (`CacheService::forgetByDate`).

## Admin Panel (`/admin`)

Filament 3 panel for back-office work (`app/Filament/`, provider `app/Providers/Filament/AdminPanelProvider.php`). Admins live in `admins` / `admin_roles` and sign in through the session guard `admin` — separate from app users, who only hold Sanctum tokens.

- **First admin**: `php artisan admin:create you@example.com` (prompts for a password, creates a "Super admin" role). Later admins and roles are managed in the panel.
- **Roles**: `admin_roles.module_access` is `*` or a comma list of `App\Support\AdminModules` keys (`market`, `quality`, `customers`, `billing`, `system`). Resources and pages opt in with the `BelongsToAdminModule` trait + `$adminModule`.
- **Data integrity** lives only here (Data quality → Daily coverage / Financial coverage), built on `app/Services/DataIntegrity/*`. There is no public API for it.
- Styling is plain CSS in `public/admin-ui/admin.css` (no theme build). Filament 3 colour variables are comma RGB triplets: write `rgba(var(--primary-500), 0.1)`, not `rgb(var(--x) / 0.1)`.
- The log viewer (`/log-viewer`) opens for a signed-in admin with System access, or HTTP Basic creds from env.
- `composer` runs `filament:upgrade` after autoload dump, which republishes `public/css/filament` and `public/js/filament`.

## Billing (Paddle)

- **Shared module** `Mansoor\Shared\Billing\Paddle` in the Composer package `mansoor/laravel-shared` (installed from github.com/muhammad-mansoor9/laravel-shared by version tag): the same code in every app; change it there, never in `vendor/`. `config/paddle.php` is per app: only `webhook_path` (`api/paddle/webhook`), `user_model` and `hooks` are PSX's.
- `PaddleServiceProvider` (registered by package discovery) adds the webhook route `POST /api/paddle/webhook` (no middleware; authenticated by the `Paddle-Signature` HMAC with `PADDLE_WEBHOOK_SECRET`), the `paddle:reconcile` command and its hourly schedule (needs the `schedule:run` cron).
- Flow: webhook → `paddle_webhook_events` (once per event_id) → `PaddleSync` applies subscriptions/transactions/adjustments to `paddle_subscriptions` / `paddle_transactions` / `paddle_adjustments` (versioned by Paddle's `updated_at`; an unknown user or unmapped price fails the event so it is retried) → `BillingHooks`. `paddle:reconcile` re-reads due and past-due subscriptions (and ends access after period + grace when Paddle can't be reached), cancels refunded/charged-back ones, retries failed events and prunes old ones; `--subscription=sub_…` refreshes one.
- **Adapter** `App\Billing\PaddleHooks`: a price is known when `subscription_plan_prices.paddle_price_id` matches. On every subscription change it recomputes the user's `user_subscriptions` row from `PaddleBilling::current()` (plan/price, Paddle status, period end, `cancel_at_period_end`) and logs `subscription_history`; with no billing subscription left it falls back to the default plan (a plan granted by an admin, with no Paddle id on the row, is left alone). Checkout needs a verified email and a purchasable price.
- Access: `UserSubscription::isPaid()` / `EntitlementService` give the default plan's features while a subscription is paused or lapsed (period end + `PADDLE_GRACE_HOURS` passed without a renewal).
- `BillingController` uses `PaddleBilling` (checkout returns Paddle.js `Checkout.open()` options; sync, portal, cancel, resume, change-plan, transactions, invoice). `BillingException::$reason` becomes `errors.code` with 409 (`subscription_exists`), 403 (`not_yours`) or 422; `PaddleException` → 502. Amounts are stored in minor units and returned as decimals.
- Admin: Billing → Paddle subscriptions ("Sync from Paddle"), Paddle transactions, Paddle events (badge = failed in the last 7 days).
- Env: `PADDLE_ENVIRONMENT`, `PADDLE_API_KEY`, `PADDLE_CLIENT_TOKEN`, `PADDLE_WEBHOOK_SECRET`, `PADDLE_GRACE_HOURS`. Existing databases were moved over with `../upgrade-paddle-billing.sql`.

## Adding a New Endpoint

1. Create controller in `app/Http/Controllers/API/`
2. Add route in `routes/api.php` (public block or the `auth:sanctum` web group)
3. Register controller `use` at top of `api.php`

## Documentation Rules

**Do not create `.md` files unless explicitly asked.** This includes:
- Analysis summaries
- Fix documentation  
- Review findings
- Implementation guides

**Why**: Scattered markdown files become outdated, duplicate information from code/commit messages, and clutter the repo. CLAUDE.md is the single source of truth for project guidance.

**Where documentation belongs**:
- Code comments (for non-obvious WHY)
- Commit messages (for context on changes)
- CLAUDE.md (for project rules and guidelines)
- Code itself (self-documenting names)

## Environment Variables (key ones)

```env
APP_KEY=                    # php artisan key:generate
APP_URL=                    # backend origin (signed links, OAuth metadata)
FRONTEND_URL=               # Next.js origin: email links, Google callback, MCP authorize screen
TRUSTED_PROXIES=            # load balancer IPs or *, so client IPs and https come from X-Forwarded-*
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=psx_db
DB_USERNAME=psx_user
DB_PASSWORD=
QUEUE_CONNECTION=sync       # emails are queued notifications (see Authentication)
CACHE_HOOK_SECRET=          # shared secret for /api/admin/cache-* (closed while empty)
LOG_VIEWER_USERNAME=        # HTTP Basic for /log-viewer; signed-in admins with System access get in without it
LOG_VIEWER_PASSWORD=
GOOGLE_CLIENT_ID=           # Google sign-in
GOOGLE_CLIENT_SECRET=
GOOGLE_REDIRECT_URL=        # ${APP_URL}/api/auth/google/callback
PADDLE_ENVIRONMENT=sandbox  # Paddle Billing, see Billing
PADDLE_API_KEY=
PADDLE_CLIENT_TOKEN=
PADDLE_WEBHOOK_SECRET=
PADDLE_GRACE_HOURS=72
```

## Database Management

**No migrations or seeders.** The database schema is defined in `../schema.sql` and managed externally by the user. The Laravel app connects as the `psx_user` role to an existing PostgreSQL database.

Do not:
- Create migration files
- Use `php artisan migrate` or `php artisan migrate:fresh`
- Create seeder files
- Modify the database structure from the app

## Testing

```bash
php artisan test                    # all tests
php artisan test --filter FooTest   # single test class
```

Tests live in `tests/Feature/` and `tests/Unit/`. Uses Mockery for mocking dependencies.

Tests never use the database in `.env`: `phpunit.xml` points them at a local `psx_test` database (user `psx_user`, password `psx_test`), and `Tests\TestCase` refuses any database whose name does not end in `_test`. Create it once from the schema, as a superuser:

```bash
createuser --login --pwprompt psx_user      # password: psx_test (local only)
createdb psx_test && psql -d psx_test -f ../schema.sql
```

Tests that write (e.g. `tests/Feature/Billing/PaddleBillingTest.php`) use `DatabaseTransactions`, `Http::fake()` and `Http::preventStrayRequests()`.
