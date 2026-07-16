# PayLedger — Marketplace Escrow & Multi-Currency Ledger API

Laravel 13 backend for wallet balances, double-entry ledger posting, and marketplace escrow (authorize → capture → release / refund / void). Built for correctness under concurrency: idempotent mutations, deterministic lock ordering, and scheduled reconciliation.

---

## Project Overview

PayLedger models money as **immutable ledger entries** (minor units only). Wallet `cached_balance` is a derived cache; **available balance** is ledger balance minus ACTIVE holds.

The system supports:

- Multi-currency wallets (`USD`, `EUR`, `GBP`, `INR`) — transfers and payments require matching currency
- Marketplace escrow with platform fee on release
- Sanctum API + Livewire operator UI
- OpenAPI (L5-Swagger) at `/api/documentation`

**Balance invariant**

```text
available = ledger_balance − Σ(ACTIVE holds)
ledger_balance = Σ(debits) − Σ(credits)   # per wallet ledger account
```

System-wide conservation: sum of all ledger account balances (per currency) equals **zero** (WORLD / ESCROW / PLATFORM_FEE offset user wallets).

---

## Features

| Area | Capabilities |
|------|----------------|
| **Auth** | Register, login, logout, `/me` (Sanctum PAT) |
| **Wallet** | Deposit, withdraw, transfer, paginated statement |
| **Escrow** | Authorize (hold), capture → escrow, release (seller + fee), refund (full/partial), void, hold expiry |
| **Ledger** | Double-entry posts, transaction reversal |
| **Safety** | Idempotency keys, `lockForUpdate` with ascending ID order, audit logs, domain events/notifications |
| **Ops** | `payments:expire-holds` (every minute), `ledger:reconcile` (daily) |
| **UI** | Livewire dashboard, wallet, statements, payments, authorize form, profile/tokens |
| **Docs** | Swagger UI + reusable OpenAPI schemas |

---

## Architecture

```text
HTTP / Livewire
    ↓
Form Requests (validation + ownership rules)
    ↓
Controllers / Livewire components   ← thin; no money math
    ↓
Domain Services (Deposit, Hold, Capture, Release, …)
    ↓
LedgerService / WalletService       ← posting + balances + locks
    ↓
MySQL (wallets, ledger_*, holds, payments, idempotency_keys, audit_logs)
```

**Layering rules**

- Controllers return `ApiResponse` envelopes via `RespondsWithJson`
- Services own transactions, locking, and posting
- DTOs / Value Objects (`Money`) carry typed amounts
- Enums constrain statuses, currencies, account types
- Events + queued notifications for side effects (not balance truth)

**Ledger account types**

| Type | Role |
|------|------|
| `wallet` | User funds |
| `escrow` | Captured funds pending release/refund |
| `platform_fee` | Fee income on release |
| `world` | External source/sink (deposits/withdrawals) |

---

## Folder Structure

```text
app/
├── Console/Commands/       # expire-holds, ledger:reconcile
├── DTOs/                   # request/result DTOs, AuditContext
├── Enums/                  # Currency, PaymentStatus, AccountType, …
├── Events/ + Listeners/    # domain events
├── Exceptions/             # InsufficientFunds, InvalidPaymentState, …
├── Http/
│   ├── Controllers/Api/    # REST endpoints
│   ├── Middleware/         # idempotency
│   ├── Requests/           # FormRequest validation
│   └── Resources/          # JSON shapes
├── Jobs/                   # ExpireHoldJob, etc.
├── Livewire/               # Operator UI
├── Models/
├── Notifications/
├── OpenApi/                # L5-Swagger component schemas/parameters
├── Repositories/
├── Services/               # Business logic
├── Support/                # ApiResponse, Swagger root annotations
└── ValueObjects/           # Money
database/
├── migrations/
└── seeders/                # UserSeeder (demo actors)
routes/
├── api.php
├── web.php
└── console.php             # schedule definitions
tests/
├── Feature/                # API, concurrency, reconciliation, Livewire
├── Unit/
└── Concerns/               # AssertsFinancialIntegrity, CreatesFinancialActors
```

---

## Tech Stack

| Component | Version / choice |
|-----------|------------------|
| PHP | ^8.3 |
| Laravel | ^13.8 |
| Auth (API) | Laravel Sanctum ^4.3 |
| UI | Livewire 3 + Bootstrap 5 CDN |
| Docs | darkaonline/l5-swagger ^11.1 |
| DB | MySQL (SQLite optional for local app; **tests use MySQL**) |
| Queue | `database` driver (default) |
| Static analysis | PHPStan / Larastan **level 10** |
| Style | Laravel Pint |
| Tests | PHPUnit 12 |

---

## Installation

```bash
git clone <repository-url>
cd urmi_shah

composer install
cp .env.example .env
php artisan key:generate
```

Configure database credentials in `.env`, then:

```bash
php artisan migrate
php artisan db:seed
php artisan serve
```

Or use the Composer setup helper (migrate only; seed separately):

```bash
composer setup
php artisan db:seed
```

**Dev processes** (HTTP + queue + logs):

```bash
composer dev
```

---

## Environment Setup

Key variables (see `.env.example`):

| Variable | Purpose |
|----------|---------|
| `APP_URL` | Base URL (Swagger asset paths, links) |
| `DB_*` | Database connection |
| `QUEUE_CONNECTION` | Prefer `database` (or `redis`) in non-test envs |
| `CACHE_STORE` | Cache / locks backend |
| `PLATFORM_FEE_PERCENT` | Escrow release fee (default `5`) |
| `L5_SWAGGER_*` | Optional Swagger UI toggles |

Payment fee config: `config/payments.php`.

---

## Database

**Application:** configure MySQL (or SQLite for light local use).

**Automated tests** (`phpunit.xml`) expect MySQL:

```text
DB_CONNECTION=mysql
DB_DATABASE=test_10_06
DB_USERNAME=test
DB_PASSWORD=Test@123
```

Create the test database and user before running the suite.

---

## Migrations

```bash
php artisan migrate
php artisan migrate:fresh --seed   # destructive reset
```

Core domain tables:

- `wallets` — one wallet per user (unique `user_id`), currency, `cached_balance`
- `ledger_accounts` / `ledger_transactions` / `ledger_entries`
- `holds` / `payments` (circular FK resolved across two migrations)
- `idempotency_keys`, `audit_logs`, `personal_access_tokens`, `notifications`

Money columns are **BIGINT minor units** (cents / paise). Never store floats.

---

## Seeders

```bash
php artisan db:seed
```

`UserSeeder` creates:

| Email | Currency | Password |
|-------|----------|----------|
| `admin@example.com` | USD | `password` |
| `buyer@example.com` | INR | `password` |
| `seller@example.com` | INR | `password` |

Each user gets a wallet + WALLET ledger account. Buyer/seller share INR for escrow demos.

---

## Queue Worker

Notifications and hold-expiry jobs use the queue.

```bash
php artisan queue:work
# or
php artisan queue:listen --tries=1
```

With `composer dev`, `queue:listen` runs alongside `serve`.

Feature tests set `QUEUE_CONNECTION=sync`.

---

## Scheduler

Registered in `routes/console.php`:

| Command | Cadence | Role |
|---------|---------|------|
| `payments:expire-holds` | every minute | Expire ACTIVE holds past `expires_at` |
| `ledger:reconcile` | daily (`0 0 * * *`) | Read-only integrity report |

```bash
php artisan schedule:work          # local long-running scheduler
# production: cron
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

Manual runs:

```bash
php artisan payments:expire-holds
php artisan ledger:reconcile
```

---

## Running Tests

```bash
composer test
# or
php artisan test
php artisan test --filter=CapturePaymentTest
```

Coverage emphasis:

- Insufficient funds / held-funds insufficiency
- Idempotent replay & payload conflicts
- Access control (buyer/seller/stranger)
- Authorize → capture → void / release / refund
- Reversal, concurrency races, lock order
- Ledger balanced, money conserved, non-negative available
- Reconciliation discrepancy detection & scheduler registration

Helpers: `tests/Concerns/AssertsFinancialIntegrity.php`.

---

## PHPStan

Larastan at **level 10** on `app/`:

```bash
./vendor/bin/phpstan analyse
# or
./vendor/bin/phpstan analyse --memory-limit=1G
```

Config: `phpstan.neon`.

---

## Laravel Pint

```bash
./vendor/bin/pint
./vendor/bin/pint --test    # CI check
./vendor/bin/pint --dirty
```

---

## Swagger

Generate and open UI:

```bash
php artisan l5-swagger:generate
```

- **UI:** `/api/documentation`
- **Spec JSON:** `/docs` (L5-Swagger docs route)

Annotations live under `app/Http/Controllers/Api/*`, `app/Support/Swagger.php`, and `app/OpenApi/*` (schemas/parameters split so swagger-php does not nest Schemas into Parameters).

Authorize in Swagger with:

```text
Bearer {sanctum_token}
```

Mutating wallet/payment routes also require header:

```text
Idempotency-Key: <uuid>
```

---

## API Authentication

1. `POST /api/register` or `POST /api/login` → `{ token, user }`
2. Send `Authorization: Bearer {token}` on protected routes
3. `POST /api/logout` revokes the current token
4. `GET /api/me` returns the user + wallet

Web UI uses session auth (`/login`); API uses Sanctum personal access tokens. Profile UI can create/revoke tokens for API use.

### Endpoint map (prefix `/api`)

| Method | Path | Auth | Idempotency |
|--------|------|------|-------------|
| POST | `/register`, `/login` | — | — |
| POST | `/logout` | Sanctum | — |
| GET | `/me` | Sanctum | — |
| GET | `/wallet/statement` | Sanctum | — |
| POST | `/wallet/deposit\|withdraw\|transfer` | Sanctum | required |
| POST | `/payments/authorize` | Sanctum | required |
| POST | `/payments/{id}/capture\|release\|refund\|void` | Sanctum | required |
| POST | `/ledger/transactions/{id}/reverse` | Sanctum | required |

---

## Important Design Decisions

1. **Ledger is source of truth** — `cached_balance` is updated after posts; reconciliation detects drift.
2. **Authorize does not move money** — only creates an ACTIVE hold reducing available balance.
3. **Capture moves buyer → escrow** — release splits escrow → seller + platform fee; refund returns escrow → buyer.
4. **Minor units only** — integer arithmetic; no floating-point money.
5. **Same-currency operations** — cross-currency FX is out of scope.
6. **Thin controllers** — all financial rules live in services behind FormRequests.
7. **Idempotency on all mutating money paths** — safe client retries.
8. **Deterministic lock order** — wallets/accounts locked by ascending primary key to avoid deadlocks.
9. **Reconciliation is read-only** — reports discrepancies; does not auto-mutate balances.
10. **Strict typing** — PHP 8.3, DTOs, enums, PHPStan level 10.

---

## Double Entry Ledger Explanation

Every money movement posts a **balanced** set of entries on a single `ledger_transactions` row:

```text
Σ(debits) = Σ(credits)   for that transaction
```

Examples:

| Operation | Debit | Credit |
|-----------|-------|--------|
| Deposit | wallet | world |
| Withdraw | world | wallet |
| Transfer | recipient wallet | sender wallet |
| Capture | escrow | buyer wallet |
| Release | seller wallet + platform_fee | escrow |
| Refund | buyer wallet | escrow |
| Reversal | opposite legs of original | |

Balance for an account:

```text
balance = sum(debits) − sum(credits)
```

Reversals create a new `REVERSAL` transaction with inverted legs; the original transaction is marked `reversed` and is not mutated.

---

## Escrow Flow

```text
┌─────────────┐     authorize      ┌────────────┐
│ Buyer funds │ ─────────────────► │ ACTIVE hold│  (no ledger move)
└─────────────┘                    └─────┬──────┘
                                         │
                    ┌────────────────────┼────────────────────┐
                    ▼                    ▼                    ▼
                 capture               void              expire (job)
                    │                    │                    │
                    ▼                    ▼                    ▼
              CAPTURED              VOIDED               EXPIRED
           (buyer→escrow)        (hold released)      (hold released)
                    │
         ┌──────────┴──────────┐
         ▼                     ▼
      release                refund
         │                     │
         ▼                     ▼
     RELEASED            REFUNDED /
  (escrow→seller+fee)   PARTIALLY_REFUNDED
```

- **Authorize:** buyer only; seller wallet must differ and match currency  
- **Capture / Void:** buyer only; hold must be ACTIVE  
- **Release / Refund:** buyer or seller of that payment  
- **Platform fee:** `PLATFORM_FEE_PERCENT` of amount on release  

---

## Idempotency

Middleware `idempotency` applies to mutating `/api/wallet/*`, `/api/payments/*`, and reverse routes.

| Behavior | Result |
|----------|--------|
| New key | Execute, store response body + status |
| Same key + same payload hash | Replay stored response (no second post) |
| Same key + different payload | `409 Conflict` |
| Missing `Idempotency-Key` | Rejected |
| Expired key | May process again (TTL cleanup) |

Keys are scoped per authenticated user. Concurrent duplicates are serialized so only one execution succeeds.

---

## Lock Ordering

To prevent deadlocks under concurrent transfers and multi-account posts:

1. Resolve all wallets / ledger accounts involved  
2. Sort by **ascending primary key**  
3. `lockForUpdate()` in that order inside a DB transaction  

This is enforced in transfer flows and ledger account locking (covered by Feature/Integration tests).

---

## Reconciliation

```bash
php artisan ledger:reconcile
```

Read-only checks (JSON report under storage when persistence is enabled):

- Each transaction: debits = credits  
- Wallet `cached_balance` vs ledger  
- ACTIVE holds vs payment reserved amounts; hold not over-ledger  
- Money conservation (system total ≈ 0 per currency)  
- Orphan ledger entries / payments / missing WALLET accounts  

Exit code `0` when clean, `1` when discrepancies exist. Does **not** auto-repair.

---

## Future Improvements

- Multi-currency FX / conversion ledger with explicit rates and settlement accounts  
- Partial capture and multi-capture against a single authorization  
- Stronger reversal ACL (restrict to owning wallet / privileged roles)  
- Outbox / transactional messaging for notifications  
- Redis-backed locks + idempotency for horizontal scale  
- OpenTelemetry tracing on `X-Request-Id` / `X-Trace-Id`  
- Automated repair playbooks driven by reconciliation report codes  
- Statement CSV/PDF export  
- Webhook delivery for payment lifecycle events  
- Chaos / true parallel process concurrency tests (beyond in-process runners)

---

## License

MIT (Laravel skeleton). Application code follows the same terms unless otherwise noted.
