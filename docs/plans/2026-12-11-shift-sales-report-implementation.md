# Shift Sales Report Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Build a Laravel + React app that syncs 30 days of fansapi.com sales into PostgreSQL and shows sales per model per New York shift, totals per shift and the most profitable shift, refreshed every 15 minutes with every sale counted exactly once and as few paid API requests as possible.

**Architecture:** Layered. Thin entry points (one controller, three Artisan commands, one queued job) call services. Services hold the business rules and the transaction boundaries. Repositories are the only classes that build database queries. One `FansApi` interface hides the HTTP API, so tests swap in an in-memory fake. Pure domain classes (shift clock, money, categories) contain no framework code. A Pest architecture test enforces these boundaries. React reads one cached JSON endpoint.

**Tech Stack:** PHP 8.4, Laravel 13, PostgreSQL (Sail), Redis + Horizon, Pest 4 (with arch tests), Larastan, Pint; React + TypeScript + Vite + Tailwind 4 + TanStack Query 5; Vitest + Testing Library.

---

## Read this first

**Sources.** The design is `docs/plans/2026-12-11-1207-feat-shift-sales-report-plan.md` (requirements R1–R15, decisions KTD1–KTD13). Live API behaviour is `docs/research/live-contract.md`. The task as given by Elite Only is `docs/research/original-task.md`. Where this plan and the design disagree, this plan wins on *how*; the task wins on *what*.

**Changes from the design plan**

1. **Services and repositories layers** (user request, 2026-12-11). See Architecture below.
2. **Change detection uses only the free summary endpoint.** Its counts and totals move on every new sale, status change and refund. Each cycle makes one free team-wide call and compares it with the sum of the per-account snapshots that successful syncs committed. Equal means nothing changed and the cycle ends. Otherwise one free call per account finds which accounts moved. No extra cache state exists: a snapshot is committed only by a successful sync, so a failed account is detected again next cycle.
3. **The daily sweep needs no separate schedule.** The analytics range is the report window's first date plus 60 days (the API accepts a future end date, tested). It moves once a day, at 05:00 New York, and when it moves every stored snapshot is out of range, so every account gets one incremental sync. That is KTD12's daily sweep.
4. **No `fansapi:probe` command.** The live probing was done during research (about 150 requests). Fixtures are written from the recorded shapes instead (U2 shrinks to Task 8).
5. **No `WithoutOverlapping` middleware.** `ShouldBeUnique` per account already keeps one job per account queued or running.
6. **New live facts (2026-12-11):** `GET /accounts` returns a bare JSON array. The summary's `succeeded_count` counts only `done` rows. Cloudflare returns 403 to some user agents, so the client sends its own `User-Agent`.

**Unit map.** U1 → Tasks 1–3. U2 → Task 8. U3 → Tasks 4–7. U4 → Tasks 9–12. U5 → Tasks 13–15. U6 → Tasks 16–22. U7 → Tasks 23–26. U8 → Tasks 27–29. U9 → Tasks 30–31.

**How to work**

- Follow @superpowers:test-driven-development in every task: the failing test first, see it fail, minimal code, see it pass, commit.
- Before each commit, review the task's diff with `compound-engineering:ce-code-review` (user rule). Subagent-driven execution covers this with its per-task review.
- Before claiming a task done, follow @superpowers:verification-before-completion.
- The repository is new; commits go straight to `main`, one per task, as the design plan's execution profile says. Never push unless the user says "push".
- Every commit message ends with this trailer line:
  `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- Every PHP file starts with `declare(strict_types=1);`. Classes are `final` unless a framework base requires otherwise. Value objects are `readonly`.
- Money is integer cents. Instants are `CarbonImmutable` in UTC. The database session runs in UTC.
- Tests never touch the network: `Http::preventStrayRequests()` runs before every test, and sync tests use `Tests\Support\FakeFansApi`.
- The API key lives only in `.env` (gitignored). Never print it, log it or commit it. Fan names, usernames and message text are never stored.
- Live API budget: stop and ask before any single command would spend more than 500 requests.

**Commands.** After Task 1, run everything through Sail from the repository root:

```bash
./vendor/bin/sail up -d
```

```bash
./vendor/bin/sail test tests/Unit/Domain/MoneyTest.php
```

`sail test` accepts a file path or `--filter="part of a test name"`.

---

## Architecture

```text
HTTP GET /api/report ──► ShiftReportController ──► ShiftReportService ──► SaleRepository / AccountRepository / SyncRunRepository ──► Eloquent models ──► PostgreSQL
                                   │                       │
                                   ▼                       └──► ShiftReportBuilder (pure) ──► ShiftReport DTO
                          ShiftReportResource (JSON)

Scheduler (every 15 min) ──► sales:sync ──► SalesSyncService ──► ChangeDetectionService ──► FansApi (free analytics)
                                                   │
                                                   └──► SyncAccountSalesJob (Horizon, one per account) ──► AccountSyncService
                                                                                                  ├──► FansApi (paid pages)
                                                                                                  ├──► SaleRowMapper + ShiftClock
                                                                                                  └──► repositories (one DB transaction per page)
```

| Layer | Folder | May use | Must not use |
|---|---|---|---|
| Entry points | `app/Http/Controllers`, `app/Console/Commands`, `app/Jobs` | services, resources, enums, DTOs | repositories, models, `DB` |
| Services | `app/Services/{Sync,Reports,Verification}` | repositories, `FansApi`, domain, models as types, `DB::transaction`, cache | query builders |
| Repositories | `app/Repositories` | models, `DB` | `FansApi`, services, HTTP |
| API gateway | `app/FansApi` | HTTP client, domain | models, repositories, services |
| Domain | `app/Domain` | Carbon | anything in `Illuminate` |

Repositories are concrete classes with no interfaces: each has one implementation and is tested against real PostgreSQL, so an interface would add a file per class and buy nothing (YAGNI). The API gateway gets an interface because tests replace it with `FakeFansApi`.

### File map

```text
app/
  Domain/                Money, Shift, SaleCategory, ShiftSlot, ShiftClock, ReportWindow, DateRange, ShiftTotal
  Enums/                 SyncKind, RunOutcome
  FansApi/               FansApi (interface), HttpFansApi
    Data/                AccountData, TransactionData, TransactionPage, AnalyticsSummary, TypeTotals
    Exceptions/          FansApiException, TransientApiException, RateLimitedException, TeamBlockedException, AccountUnauthenticatedException
  Models/                Account, Sale, SyncRun
  Repositories/          AccountRepository, SaleRepository, SyncRunRepository
  Services/
    Sync/                AccountSyncService, ChangeDetectionService, AccountDirectoryService, SalesSyncService,
                         SyncWindowResolver, SyncPause, SaleRowMapper, SyncRequest
    Reports/             ShiftReportService, ShiftReportBuilder, ReportCache
      Data/              ShiftReport, CurrencyReport, ModelRow, Totals, SyncHealth
    Verification/        SalesVerificationService, VerificationResult, Mismatch
  Jobs/                  SyncAccountSalesJob
  Http/Controllers/      ShiftReportController
  Http/Resources/        ShiftReportResource
  Console/Commands/      RefreshAccountsCommand, SyncSalesCommand, VerifySalesCommand
  Providers/             AppServiceProvider (bindings)
config/fansapi.php
database/migrations/     accounts, sales, sync_runs
database/factories/      AccountFactory, SaleFactory
routes/                  web.php, api.php, console.php (schedule)
resources/js/            app.tsx, App.tsx, api/, hooks/, lib/, components/, pages/, test/
tests/
  Arch/                  LayersTest
  Unit/                  Domain/, FansApi/, Reports/, Support/
  Feature/               Repositories/, Sync/, Reports/, Console/
  Support/               FakeFansApi, Fixture
  Fixtures/fansapi/      *.json
```

---

## Phase A — Scaffold (U1)

### Task 1: Laravel skeleton with Sail, Horizon, Pest and Larastan

**Files:**
- Create: the Laravel 13 skeleton, `compose.yaml` (Sail), `config/horizon.php`, `app/Providers/HorizonServiceProvider.php`, `phpstan.neon`, `pint.json`, `tests/Feature/HealthTest.php`
- Modify: `.gitignore`, `.env`, `.env.example`, `phpunit.xml`, `tests/Pest.php`, `config/database.php`, `config/horizon.php`, `app/Providers/AppServiceProvider.php`
- Delete: `tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php`

**Step 1: Create the skeleton beside the repository and copy it in**

The repository already holds `docs/`, `.gitignore`, `.env.local` and `.git`, so `composer create-project` cannot target it directly.

```bash
cd ~/Desktop
composer create-project laravel/laravel shift-report-skeleton "^13.0"
rsync -a --exclude .git --exclude .gitignore shift-report-skeleton/ elite-only-shift-report/
rm -rf shift-report-skeleton
cd elite-only-shift-report
```

Expected: `artisan`, `app/`, `composer.json` now sit next to `docs/`.

**Step 2: Replace `.gitignore`**

```gitignore
/.phpunit.cache
/bootstrap/ssr
/node_modules
/public/build
/public/hot
/public/storage
/storage/*.key
/storage/pail
/vendor
.env*
!.env.example
.phpunit.result.cache
/auth.json
/.fleet
/.idea
/.nova
/.vscode
/.zed
npm-debug.log
docs/research/samples/
```

**Step 3: Install Sail with PostgreSQL and Redis, then start it**

```bash
php artisan sail:install --with=pgsql,redis
./vendor/bin/sail up -d
```

Expected: the first build takes several minutes; `./vendor/bin/sail ps` then shows `laravel.test`, `pgsql` and `redis` running.

**Step 4: Install Horizon, Pest and Larastan**

```bash
./vendor/bin/sail composer require laravel/horizon
./vendor/bin/sail artisan horizon:install
./vendor/bin/sail composer remove --dev phpunit/phpunit
./vendor/bin/sail composer require --dev pestphp/pest pestphp/pest-plugin-laravel larastan/larastan --with-all-dependencies
./vendor/bin/sail pest --init
rm -f tests/Feature/ExampleTest.php tests/Unit/ExampleTest.php
```

**Step 5: Environment**

In `.env` set or add these lines (keep the Sail database values `sail:install` wrote). Copy the key value from `.env.local`; do not echo it to the terminal.

```dotenv
APP_NAME="Shift Sales Report"
QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_QUEUE_RETRY_AFTER=330
FANSAPI_KEY=
FANSAPI_BASE_URL=https://app.fansapi.com/api
FANSAPI_ACCOUNTS=
SYNC_OVERLAP_MINUTES=120
SYNC_PAUSE_MINUTES=60
```

Add the same lines to `.env.example` with `FANSAPI_KEY=` left empty.

`REDIS_QUEUE_RETRY_AFTER` must exceed the job timeout (300 s, Task 19), or Redis hands a running job to a second worker.

**Step 6: Run the database session in UTC**

In `config/database.php`, inside the `pgsql` connection array, add:

```php
'timezone' => 'UTC',
```

**Step 7: Horizon worker limits**

In `config/horizon.php`, under `defaults` → `supervisor-1`, set `'timeout' => 300`. Under `environments` → `production` and `local` → `supervisor-1`, set `'maxProcesses' => 5`.

**Step 8: Test environment in `phpunit.xml`**

Replace the `<testsuites>` and `<php>` blocks with:

```xml
<testsuites>
    <testsuite name="Unit">
        <directory>tests/Unit</directory>
    </testsuite>
    <testsuite name="Feature">
        <directory>tests/Feature</directory>
    </testsuite>
    <testsuite name="Arch">
        <directory>tests/Arch</directory>
    </testsuite>
</testsuites>
<php>
    <env name="APP_ENV" value="testing"/>
    <env name="APP_MAINTENANCE_DRIVER" value="file"/>
    <env name="BCRYPT_ROUNDS" value="4"/>
    <env name="CACHE_STORE" value="array"/>
    <env name="DB_CONNECTION" value="pgsql"/>
    <env name="DB_DATABASE" value="testing"/>
    <env name="MAIL_MAILER" value="array"/>
    <env name="QUEUE_CONNECTION" value="sync"/>
    <env name="SESSION_DRIVER" value="array"/>
    <env name="FANSAPI_KEY" value="test-key-not-real"/>
    <env name="FANSAPI_BASE_URL" value="https://fansapi.test/api"/>
    <env name="FANSAPI_ACCOUNTS" value=""/>
</php>
```

Sail's PostgreSQL container creates the `testing` database on first start.

**Step 9: `tests/Pest.php`**

```php
<?php

declare(strict_types=1);

use App\FansApi\FansApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeFansApi;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Unit', 'Feature');

pest()->use(RefreshDatabase::class)->in('Feature');

/** Replace the API gateway with an in-memory fake for this test. */
function fakeFansApi(): FakeFansApi
{
    $fake = new FakeFansApi();
    app()->instance(FansApi::class, $fake);

    return $fake;
}
```

`FakeFansApi` arrives in Task 15; nothing calls `fakeFansApi()` before then.

**Step 10: Immutable dates and strict models**

`app/Providers/AppServiceProvider.php`:

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        Date::use(CarbonImmutable::class);
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
```

**Step 11: Static analysis and style config**

`phpstan.neon`:

```neon
includes:
    - vendor/larastan/larastan/extension.neon

parameters:
    level: 6
    paths:
        - app
        - tests/Support
```

`pint.json`:

```json
{
    "preset": "laravel",
    "rules": {
        "declare_strict_types": true
    }
}
```

**Step 12: Write the smoke test**

`tests/Feature/HealthTest.php`:

```php
<?php

declare(strict_types=1);

it('reports healthy', function () {
    $this->get('/up')->assertOk();
});
```

**Step 13: Run tests and quality gates**

```bash
./vendor/bin/sail test
./vendor/bin/sail bin pint
./vendor/bin/sail php vendor/bin/phpstan analyse --memory-limit=1G
```

Expected: `Tests: 1 passed`. Pint rewrites skeleton files to add `declare(strict_types=1)`; PHPStan reports `[OK] No errors`.

**Step 14: Commit**

```bash
git add -A
git status --short | grep -E '\.env($|\.)' && echo "STOP: env file staged" || true
git commit -m "chore: scaffold Laravel 13 with Sail, Horizon, Pest and Larastan"
```

Expected: the grep prints nothing except possibly `.env.example`.

---

### Task 2: React + TypeScript shell

**Files:**
- Create: `vite.config.ts`, `tsconfig.json`, `eslint.config.js`, `resources/js/app.tsx`, `resources/js/App.tsx`, `resources/js/App.test.tsx`, `resources/js/test/setup.ts`, `resources/views/app.blade.php`, `tests/Feature/HomePageTest.php`
- Modify: `package.json`, `routes/web.php`
- Delete: `vite.config.js`, `resources/js/app.js`, `resources/js/bootstrap.js`, `resources/views/welcome.blade.php`

**Step 1: Install front-end packages**

```bash
./vendor/bin/sail npm uninstall axios
./vendor/bin/sail npm install react react-dom @tanstack/react-query
./vendor/bin/sail npm install --save-dev typescript @types/react @types/react-dom @vitejs/plugin-react vitest jsdom @testing-library/react @testing-library/jest-dom @testing-library/user-event eslint @eslint/js typescript-eslint eslint-plugin-react-hooks globals
rm -f vite.config.js resources/js/app.js resources/js/bootstrap.js resources/views/welcome.blade.php
```

In `package.json`, set `"scripts"` to:

```json
"scripts": {
    "dev": "vite",
    "build": "vite build",
    "typecheck": "tsc --noEmit",
    "lint": "eslint resources/js",
    "test": "vitest run"
}
```

**Step 2: Write the failing component test**

`resources/js/test/setup.ts`:

```ts
import '@testing-library/jest-dom/vitest';
```

`resources/js/App.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react';
import App from './App';

it('shows the report title', () => {
    render(<App />);
    expect(screen.getByRole('heading', { name: 'Shift Sales Report' })).toBeInTheDocument();
});
```

**Step 3: Tooling config**

`vite.config.ts`:

```ts
/// <reference types="vitest/config" />
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.tsx'], refresh: true }),
        react(),
        tailwindcss(),
    ],
    test: {
        environment: 'jsdom',
        globals: true,
        setupFiles: ['resources/js/test/setup.ts'],
        include: ['resources/js/**/*.test.{ts,tsx}'],
    },
});
```

`tsconfig.json`:

```json
{
    "compilerOptions": {
        "target": "ES2022",
        "lib": ["ES2022", "DOM", "DOM.Iterable"],
        "module": "ESNext",
        "moduleResolution": "Bundler",
        "jsx": "react-jsx",
        "strict": true,
        "noUncheckedIndexedAccess": true,
        "noEmit": true,
        "isolatedModules": true,
        "skipLibCheck": true,
        "types": ["vite/client", "vitest/globals", "@testing-library/jest-dom"]
    },
    "include": ["resources/js"]
}
```

`eslint.config.js`:

```js
import js from '@eslint/js';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import tseslint from 'typescript-eslint';

export default tseslint.config(
    { ignores: ['public/**', 'vendor/**', 'node_modules/**', 'bootstrap/ssr/**'] },
    {
        files: ['resources/js/**/*.{ts,tsx}'],
        extends: [js.configs.recommended, ...tseslint.configs.recommended],
        languageOptions: { globals: { ...globals.browser, ...globals.node } },
        plugins: { 'react-hooks': reactHooks },
        rules: {
            'react-hooks/rules-of-hooks': 'error',
            'react-hooks/exhaustive-deps': 'error',
        },
    },
);
```

**Step 4: Run it to see it fail**

```bash
./vendor/bin/sail npm test
```

Expected: FAIL — `Failed to resolve import "./App"`.

**Step 5: Minimal implementation**

`resources/js/App.tsx`:

```tsx
export default function App() {
    return (
        <main className="mx-auto max-w-6xl p-6">
            <h1 className="text-2xl font-semibold">Shift Sales Report</h1>
        </main>
    );
}
```

`resources/js/app.tsx`:

```tsx
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import App from './App';

const root = document.getElementById('root');

if (root) {
    createRoot(root).render(
        <StrictMode>
            <App />
        </StrictMode>,
    );
}
```

`resources/views/app.blade.php`:

```blade
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }}</title>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
</head>
<body class="bg-slate-50 text-slate-900 antialiased">
    <div id="root"></div>
</body>
</html>
```

`routes/web.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::view('/', 'app');
```

`tests/Feature/HomePageTest.php`:

```php
<?php

declare(strict_types=1);

it('serves the single-page shell', function () {
    $this->withoutVite();

    $this->get('/')->assertOk()->assertSee('id="root"', escape: false);
});
```

**Step 6: Run everything**

```bash
./vendor/bin/sail npm test
./vendor/bin/sail npm run typecheck
./vendor/bin/sail npm run lint
./vendor/bin/sail npm run build
./vendor/bin/sail test tests/Feature/HomePageTest.php
```

Expected: all pass; `public/build/manifest.json` exists.

**Step 7: Commit**

```bash
git add -A
git commit -m "feat: add React and TypeScript page shell"
```

---

### Task 3: Settings, background services, Makefile and CI

**Files:**
- Create: `config/fansapi.php`, `Makefile`, `.github/workflows/ci.yml`, `tests/Feature/ConfigTest.php`
- Modify: `compose.yaml`

**Step 1: Write the failing test**

`tests/Feature/ConfigTest.php`:

```php
<?php

declare(strict_types=1);

it('reads the fansapi settings from the environment with safe defaults', function () {
    expect(config('fansapi.base_url'))->toBe('https://fansapi.test/api')
        ->and(config('fansapi.page_size'))->toBe(100)
        ->and(config('fansapi.timezone'))->toBe('America/New_York')
        ->and(config('fansapi.report_days'))->toBe(30)
        ->and(config('fansapi.accounts'))->toBe([])
        ->and(config('fansapi.retry_backoff_seconds'))->toBe([10, 60, 300]);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/ConfigTest.php
```

Expected: FAIL — `Failed asserting that null is identical to 'https://fansapi.test/api'`.

**Step 3: `config/fansapi.php`**

```php
<?php

declare(strict_types=1);

return [
    // Connection. The key is read from .env only and never logged.
    'base_url' => env('FANSAPI_BASE_URL', 'https://app.fansapi.com/api'),
    'key' => env('FANSAPI_KEY'),
    'timeout_seconds' => (int) env('FANSAPI_TIMEOUT', 30),

    // 100 is the API's maximum page size (live test: 101 returns 422).
    'page_size' => 100,

    // Optional comma-separated allow-list of account ids. Empty means every connected account.
    'accounts' => array_values(array_filter(array_map('trim', explode(',', (string) env('FANSAPI_ACCOUNTS', ''))))),

    // Report rules.
    'timezone' => 'America/New_York',
    'report_days' => 30,
    'stale_after_minutes' => 30,

    // Sync rules.
    'overlap_minutes' => (int) env('SYNC_OVERLAP_MINUTES', 120),
    'analytics_span_days' => 60,
    'summary_concurrency' => 20,
    'pause_minutes' => (int) env('SYNC_PAUSE_MINUTES', 60),
    'retry_backoff_seconds' => [10, 60, 300],
];
```

**Step 4: Run the test**

```bash
./vendor/bin/sail test tests/Feature/ConfigTest.php
```

Expected: PASS.

**Step 5: Horizon and scheduler containers**

In `compose.yaml`, under `services:`, add the two services below. Use the same `image:` value as the `laravel.test` service (for example `sail-8.4/app`). Sail's entrypoint runs the given command instead of the web server when a command is set (see `vendor/laravel/sail/runtimes/*/start-container`).

```yaml
    horizon:
        image: 'sail-8.4/app'
        command: ['php', 'artisan', 'horizon']
        restart: unless-stopped
        environment:
            WWWUSER: '${WWWUSER}'
            LARAVEL_SAIL: 1
        volumes:
            - '.:/var/www/html'
        networks:
            - sail
        depends_on:
            - laravel.test
            - pgsql
            - redis
    scheduler:
        image: 'sail-8.4/app'
        command: ['php', 'artisan', 'schedule:work']
        restart: unless-stopped
        environment:
            WWWUSER: '${WWWUSER}'
            LARAVEL_SAIL: 1
        volumes:
            - '.:/var/www/html'
        networks:
            - sail
        depends_on:
            - laravel.test
            - pgsql
            - redis
```

**Step 6: `Makefile`** (recipe lines start with a tab character; macOS make 3.81 needs real tabs)

```make
SAIL := ./vendor/bin/sail

.PHONY: up down test test-js lint check sync verify

up:
	$(SAIL) up -d
	$(SAIL) artisan migrate --force
	$(SAIL) npm ci
	$(SAIL) npm run build

down:
	$(SAIL) down

test:
	$(SAIL) test

test-js:
	$(SAIL) npm run typecheck
	$(SAIL) npm run lint
	$(SAIL) npm test
	$(SAIL) npm run build

lint:
	$(SAIL) bin pint --test
	$(SAIL) php vendor/bin/phpstan analyse --memory-limit=1G

check: lint test test-js

sync:
	$(SAIL) artisan sales:sync

verify:
	$(SAIL) artisan sales:verify
```

**Step 7: `.github/workflows/ci.yml`**

```yaml
name: CI

on:
  push:
  pull_request:

jobs:
  php:
    runs-on: ubuntu-latest
    services:
      postgres:
        image: postgres:17
        env:
          POSTGRES_USER: sail
          POSTGRES_PASSWORD: password
          POSTGRES_DB: testing
        ports: ['5432:5432']
        options: >-
          --health-cmd "pg_isready -U sail"
          --health-interval 5s
          --health-timeout 5s
          --health-retries 10
    env:
      DB_HOST: 127.0.0.1
      DB_USERNAME: sail
      DB_PASSWORD: password
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: pdo_pgsql
          coverage: none
      - run: composer install --no-interaction --prefer-dist
      - run: cp .env.example .env && php artisan key:generate
      - run: vendor/bin/pint --test
      - run: vendor/bin/phpstan analyse --memory-limit=1G
      - run: php artisan test

  js:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: actions/setup-node@v4
        with:
          node-version: 22
          cache: npm
      - run: npm ci
      - run: npm run typecheck
      - run: npm run lint
      - run: npm test
      - run: npm run build
```

**Step 8: Verify the stack**

```bash
./vendor/bin/sail up -d
./vendor/bin/sail ps
make check
```

Expected: `horizon` and `scheduler` show as running; `make check` passes. Horizon's dashboard loads at `http://localhost/horizon` (local environment only, Horizon's default gate).

**Step 9: Commit**

```bash
git add config/fansapi.php compose.yaml Makefile .github/workflows/ci.yml tests/Feature/ConfigTest.php
git commit -m "chore: add fansapi settings, Horizon and scheduler containers, Makefile and CI"
```

---

## Phase B — Domain rules (U3)

All domain classes live in `app/Domain` and use nothing from `Illuminate`.

### Task 4: Money in integer cents

**Files:**
- Create: `app/Domain/Money.php`
- Test: `tests/Unit/Domain/MoneyTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\Money;

it('converts API amounts to integer cents', function (int|float|string $amount, int $cents) {
    expect(Money::toCents($amount))->toBe($cents);
})->with([
    'decimal string' => ['19.99', 1999],
    'one decimal' => ['0.1', 10],
    'whole string' => ['7', 700],
    'float' => [19.99, 1999],
    'float with binary error' => [0.1 + 0.2, 30],
    'integer' => [30, 3000],
    'negative' => ['-3.50', -350],
    'third decimal rounds half up' => ['1928.485', 192849],
    'third decimal rounds down' => ['6.334', 633],
]);

it('rejects text that is not a decimal amount', function () {
    Money::toCents('12,50');
})->throws(InvalidArgumentException::class, 'Not a decimal amount: [12,50]');
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/Domain/MoneyTest.php
```

Expected: FAIL — `Class "App\Domain\Money" not found`.

**Step 3: Minimal implementation**

`app/Domain/Money.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

/** Converts the API's decimal amounts (JSON numbers or strings) to integer cents. */
final class Money
{
    public static function toCents(int|float|string $amount): int
    {
        $decimal = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);

        if (preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', $decimal, $parts) !== 1) {
            throw new InvalidArgumentException("Not a decimal amount: [{$decimal}]");
        }

        $fraction = str_pad($parts[3] ?? '', 3, '0');
        $cents = (int) $parts[2] * 100 + (int) substr($fraction, 0, 2) + ((int) $fraction[2] >= 5 ? 1 : 0);

        return $parts[1] === '-' ? -$cents : $cents;
    }
}
```

**Step 4: Run the test**

Expected: PASS (10 tests).

**Step 5: Commit**

```bash
git add app/Domain/Money.php tests/Unit/Domain/MoneyTest.php
git commit -m "feat: parse API amounts into integer cents"
```

---

### Task 5: Shifts and sale categories

**Files:**
- Create: `app/Domain/Shift.php`, `app/Domain/SaleCategory.php`
- Test: `tests/Unit/Domain/ShiftTest.php`, `tests/Unit/Domain/SaleCategoryTest.php`

**Step 1: Write the failing tests**

`tests/Unit/Domain/ShiftTest.php`:

```php
<?php

declare(strict_types=1);

use App\Domain\Shift;

it('maps each New York hour to its shift', function (int $hour, Shift $shift) {
    expect(Shift::forHour($hour))->toBe($shift);
})->with([
    [0, Shift::Three], [4, Shift::Three], [5, Shift::One], [12, Shift::One],
    [13, Shift::Two], [20, Shift::Two], [21, Shift::Three], [23, Shift::Three],
]);

it('describes each shift in New York hours', function () {
    expect(array_map(fn (Shift $shift) => $shift->hours(), Shift::cases()))
        ->toBe(['5am–1pm', '1pm–9pm', '9pm–5am']);
});
```

`tests/Unit/Domain/SaleCategoryTest.php`:

```php
<?php

declare(strict_types=1);

use App\Domain\SaleCategory;

it('maps API transaction types to report categories', function (string $type, SaleCategory $category) {
    expect(SaleCategory::fromApiType($type))->toBe($category);
})->with([
    ['new_subscription', SaleCategory::Subscriptions],
    ['recurring_subscription', SaleCategory::Subscriptions],
    ['tip', SaleCategory::Tips],
    ['message', SaleCategory::PpvMessages],
    ['post', SaleCategory::Other],
    ['stream', SaleCategory::Other],
    ['other', SaleCategory::Other],
    ['something_new', SaleCategory::Other],
]);
```

**Step 2: Run them to see them fail**

```bash
./vendor/bin/sail test tests/Unit/Domain
```

Expected: FAIL — `Class "App\Domain\Shift" not found`.

**Step 3: Minimal implementation**

`app/Domain/Shift.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

/** The three chatter shifts, in New York wall-clock time. Each starts inclusive and ends exclusive. */
enum Shift: int
{
    case One = 1;
    case Two = 2;
    case Three = 3;

    public static function forHour(int $hour): self
    {
        return match (true) {
            $hour >= 5 && $hour < 13 => self::One,
            $hour >= 13 && $hour < 21 => self::Two,
            default => self::Three,
        };
    }

    public function hours(): string
    {
        return match ($this) {
            self::One => '5am–1pm',
            self::Two => '1pm–9pm',
            self::Three => '9pm–5am',
        };
    }
}
```

`app/Domain/SaleCategory.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

enum SaleCategory: string
{
    case Subscriptions = 'subscriptions';
    case Tips = 'tips';
    case PpvMessages = 'ppv_messages';
    case Other = 'other';

    /** An unrecognised type counts as other and is never dropped (R3). */
    public static function fromApiType(string $type): self
    {
        return match ($type) {
            'new_subscription', 'recurring_subscription' => self::Subscriptions,
            'tip' => self::Tips,
            'message' => self::PpvMessages,
            default => self::Other,
        };
    }
}
```

**Step 4: Run the tests**

Expected: PASS.

**Step 5: Commit**

```bash
git add app/Domain/Shift.php app/Domain/SaleCategory.php tests/Unit/Domain/ShiftTest.php tests/Unit/Domain/SaleCategoryTest.php
git commit -m "feat: add shift and sale category rules"
```

---

### Task 6: ShiftClock assigns each sale to one shift and shift date

**Files:**
- Create: `app/Domain/ShiftSlot.php`, `app/Domain/ShiftClock.php`
- Test: `tests/Unit/Domain/ShiftClockTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\Shift;
use App\Domain\ShiftClock;
use Carbon\CarbonImmutable;

it('puts each UTC instant in one New York shift and shift date', function (string $utc, Shift $shift, string $date) {
    $slot = (new ShiftClock('America/New_York'))->slotFor(CarbonImmutable::parse($utc, 'UTC'));

    expect([$slot->shift, $slot->date])->toBe([$shift, $date]);
})->with([
    'Shift 1 starts at 05:00' => ['2026-12-11 10:00:00', Shift::One, '2026-12-11'],
    '04:59:59 is still the night before' => ['2026-12-11 09:59:59', Shift::Three, '2026-12-10'],
    'Shift 2 starts at 13:00' => ['2026-12-11 18:00:00', Shift::Two, '2026-12-11'],
    '12:59:59 is Shift 1' => ['2026-12-11 17:59:59', Shift::One, '2026-12-11'],
    'Shift 3 starts at 21:00' => ['2026-12-12 02:00:00', Shift::Three, '2026-12-11'],
    '20:59:59 is Shift 2' => ['2026-12-12 01:59:59', Shift::Two, '2026-12-11'],
    '23:30 belongs to the night that started that day' => ['2026-12-12 04:30:00', Shift::Three, '2026-12-11'],
    '02:30 next morning belongs to the same night' => ['2026-12-12 07:30:00', Shift::Three, '2026-12-11'],
    'winter: 06:00 UTC is 01:00 New York' => ['2027-01-15 06:00:00', Shift::Three, '2027-01-14'],
    'summer: 06:00 UTC is 02:00 New York' => ['2026-07-15 06:00:00', Shift::Three, '2026-07-14'],
    'spring forward: 03:30 EDT is the night before' => ['2026-03-08 07:30:00', Shift::Three, '2026-03-07'],
    'spring forward: the 7-hour night ends at 04:59:59 EDT' => ['2026-03-08 08:59:59', Shift::Three, '2026-03-07'],
    'spring forward: Shift 1 starts at 05:00 EDT' => ['2026-03-08 09:00:00', Shift::One, '2026-03-08'],
    'fall back: first 01:30 (EDT)' => ['2026-11-01 05:30:00', Shift::Three, '2026-10-31'],
    'fall back: second 01:30 (EST)' => ['2026-11-01 06:30:00', Shift::Three, '2026-10-31'],
]);
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/Domain/ShiftClockTest.php
```

Expected: FAIL — `Class "App\Domain\ShiftClock" not found`.

**Step 3: Minimal implementation**

`app/Domain/ShiftSlot.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

/** Where one sale lands: a shift and the New York date that shift started on. */
final readonly class ShiftSlot
{
    public function __construct(
        public Shift $shift,
        public string $date,
    ) {}
}
```

`app/Domain/ShiftClock.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

use Carbon\CarbonImmutable;

/**
 * The single place that turns an instant into a shift (KTD5).
 * Shift dates start at 05:00 New York, so a Shift 3 sale after midnight belongs to the previous date.
 */
final class ShiftClock
{
    private const DAY_STARTS_AT_HOUR = 5;

    public function __construct(private readonly string $timezone) {}

    public function slotFor(CarbonImmutable $instant): ShiftSlot
    {
        $local = $instant->setTimezone($this->timezone);
        $date = $local->format('Y-m-d');

        if ($local->hour < self::DAY_STARTS_AT_HOUR) {
            // Calendar arithmetic on a plain date, so daylight saving cannot shift it.
            $date = CarbonImmutable::parse($date, 'UTC')->subDay()->format('Y-m-d');
        }

        return new ShiftSlot(Shift::forHour($local->hour), $date);
    }
}
```

**Step 4: Run the test**

Expected: PASS (15 cases).

**Step 5: Commit**

```bash
git add app/Domain/ShiftSlot.php app/Domain/ShiftClock.php tests/Unit/Domain/ShiftClockTest.php
git commit -m "feat: assign sales to New York shifts across midnight and daylight saving"
```

---

### Task 7: Report window and date ranges

**Files:**
- Create: `app/Domain/ReportWindow.php`, `app/Domain/DateRange.php`
- Modify: `app/Domain/ShiftClock.php`
- Test: `tests/Unit/Domain/ReportWindowTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\Domain\ShiftClock;
use Carbon\CarbonImmutable;

it('covers the 30 most recent shift dates, starting at 05:00 New York on the oldest', function (string $nowUtc, string $first, string $last, string $startsAt) {
    $window = (new ShiftClock('America/New_York'))->window(CarbonImmutable::parse($nowUtc, 'UTC'), 30);

    expect([$window->firstDate, $window->lastDate, $window->startsAt->toIso8601String()])
        ->toBe([$first, $last, $startsAt]);
})->with([
    '10:00 New York' => ['2026-12-11 15:00:00', '2026-11-12', '2026-12-11', '2026-11-12T10:00:00+00:00'],
    '02:00 New York is still the previous shift date' => ['2026-12-11 07:00:00', '2026-11-11', '2026-12-10', '2026-11-11T10:00:00+00:00'],
    'window that starts before the clocks went back' => ['2026-11-20 15:00:00', '2026-10-22', '2026-11-20', '2026-10-22T09:00:00+00:00'],
]);

it('gives the analytics range: the first window date plus a fixed span', function () {
    $window = (new ShiftClock('America/New_York'))->window(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'), 30);

    expect($window->analyticsRange(60))->toEqual(new DateRange('2026-11-12', '2027-01-10'));
});

it('turns a date range into UTC bounds, end exclusive', function () {
    $range = new DateRange('2026-12-01', '2026-12-10');

    expect($range->startsAt()->toIso8601String())->toBe('2026-12-01T00:00:00+00:00')
        ->and($range->endsBefore()->toIso8601String())->toBe('2026-12-11T00:00:00+00:00')
        ->and($range->equals(new DateRange('2026-12-01', '2026-12-10')))->toBeTrue()
        ->and($range->equals(new DateRange('2026-12-02', '2026-12-10')))->toBeFalse();
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/Domain/ReportWindowTest.php
```

Expected: FAIL — `Call to undefined method App\Domain\ShiftClock::window()`.

**Step 3: Minimal implementation**

`app/Domain/DateRange.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

use Carbon\CarbonImmutable;

/** Whole UTC days, both ends inclusive — how the fansapi analytics read dates (A11). */
final readonly class DateRange
{
    public function __construct(
        public string $from,
        public string $to,
    ) {}

    public static function startingAt(string $from, int $days): self
    {
        return new self($from, CarbonImmutable::parse($from, 'UTC')->addDays($days - 1)->format('Y-m-d'));
    }

    public function equals(self $other): bool
    {
        return $this->from === $other->from && $this->to === $other->to;
    }

    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->from, 'UTC');
    }

    public function endsBefore(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->to, 'UTC')->addDay();
    }
}
```

`app/Domain/ReportWindow.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

use Carbon\CarbonImmutable;

/** The report covers shift dates firstDate..lastDate; startsAt is 05:00 New York on firstDate, in UTC (R4). */
final readonly class ReportWindow
{
    public function __construct(
        public string $firstDate,
        public string $lastDate,
        public CarbonImmutable $startsAt,
    ) {}

    /**
     * The range the change detector asks the analytics about. Its end is fixed relative to its start,
     * so it moves once a day (when firstDate moves) and that move triggers the daily sweep.
     */
    public function analyticsRange(int $spanDays): DateRange
    {
        return DateRange::startingAt($this->firstDate, $spanDays);
    }
}
```

Add to `app/Domain/ShiftClock.php`:

```php
    public function window(CarbonImmutable $now, int $days): ReportWindow
    {
        $lastDate = $this->slotFor($now)->date;
        $firstDate = CarbonImmutable::parse($lastDate, 'UTC')->subDays($days - 1)->format('Y-m-d');
        $startsAt = CarbonImmutable::parse("{$firstDate} 05:00:00", $this->timezone)->utc();

        return new ReportWindow($firstDate, $lastDate, $startsAt);
    }
```

**Step 4: Run the domain tests**

```bash
./vendor/bin/sail test tests/Unit/Domain
```

Expected: PASS.

**Step 5: Commit**

```bash
git add app/Domain tests/Unit/Domain/ReportWindowTest.php
git commit -m "feat: compute the 30-shift-date report window and analytics ranges"
```

---

## Phase C — API data objects and fixtures (U2)

### Task 8: Data objects, exception types and sanitised fixtures

The client boundary keeps only what the report needs (KTD10). Fan objects and descriptions never get past `fromApi`.

**Files:**
- Create: `app/FansApi/Data/AccountData.php`, `TransactionData.php`, `TransactionPage.php`, `AnalyticsSummary.php`, `TypeTotals.php`
- Create: `app/FansApi/Exceptions/FansApiException.php`, `TransientApiException.php`, `RateLimitedException.php`, `TeamBlockedException.php`, `AccountUnauthenticatedException.php`
- Create: `tests/Fixtures/fansapi/transactions-page.json`, `transactions-empty.json`, `accounts.json`, `summary.json`, `by-type.json`
- Create: `tests/Support/Fixture.php`
- Test: `tests/Unit/FansApi/DataObjectsTest.php`

**Step 1: Fixtures** (shapes recorded from the live API on 2026-12-11; ids and people replaced)

`tests/Fixtures/fansapi/transactions-page.json`:

```json
{
    "data": {
        "list": [
            {
                "amount": 30,
                "vatAmount": 6.33,
                "taxAmount": 0,
                "mediaTaxAmount": 0,
                "net": 24,
                "fee": 6,
                "createdAt": "2026-12-11T09:01:41+00:00",
                "currency": "USD",
                "description": "Payment for message from <a href=\"https://onlyfans.com/u0000001\">FAN NAME</a>",
                "descriptionDetails": {"name": "FAN NAME", "url": "https://onlyfans.com/u0000001"},
                "status": "loading",
                "user": {"id": 1, "name": "FAN NAME", "username": "u0000001"},
                "payoutPendingDays": 7,
                "id": "00000000000000000000000000000001",
                "type": "message"
            },
            {
                "amount": 19.99,
                "vatAmount": 0,
                "taxAmount": 0,
                "net": 15.99,
                "fee": 4,
                "createdAt": "2026-12-10T22:15:00+00:00",
                "currency": "USD",
                "description": "Tip from <a href=\"https://onlyfans.com/u0000002\">FAN NAME</a>",
                "status": "done",
                "user": {"id": 2, "name": "FAN NAME", "username": "u0000002"},
                "id": "00000000000000000000000000000002",
                "type": "tip"
            },
            {
                "amount": 10,
                "net": 8,
                "fee": 2,
                "createdAt": "2026-12-01T04:30:00+00:00",
                "currency": "USD",
                "status": "undo",
                "somethingNew": true,
                "id": "00000000000000000000000000000003",
                "type": "new_subscription"
            }
        ],
        "marker": 1796979701,
        "hasMore": true,
        "nextMarker": 1796090000
    },
    "_meta": {
        "_credits": {"used": 1, "balance": 1000000},
        "_rate_limits": {"limit_minute": 100000, "remaining_minute": 99990}
    }
}
```

`tests/Fixtures/fansapi/transactions-empty.json`:

```json
{
    "data": {"list": [], "marker": null, "hasMore": false, "nextMarker": null},
    "_meta": {"_credits": {"used": 1}}
}
```

`tests/Fixtures/fansapi/accounts.json` (the live endpoint returns a bare array):

```json
[
    {
        "id": "acct_00000000000000000000000000000001",
        "display_name": "Model One",
        "is_authenticated": true,
        "onlyfans_email": "model.one@example.test",
        "onlyfans_username": "modelone",
        "created_at": "2026-12-07T15:32:50.000000Z"
    },
    {
        "id": "acct_00000000000000000000000000000002",
        "display_name": "Model Two",
        "is_authenticated": false,
        "onlyfans_email": "model.two@example.test",
        "created_at": "2026-12-07T13:13:34.000000Z"
    }
]
```

`tests/Fixtures/fansapi/summary.json`:

```json
{
    "data": {
        "succeeded_count": 207,
        "refunded_count": 9,
        "disputed_count": 25,
        "total_gross": "9642.33",
        "total_net": "7713.85",
        "total_fees": "1928.48"
    },
    "_meta": {"_credits": {"used": 0}}
}
```

`tests/Fixtures/fansapi/by-type.json`:

```json
{
    "data": {
        "tip": {"count": 11, "gross": "163.00", "net": "130.40"},
        "message": {"count": 64, "gross": "3439.99", "net": "2751.99"}
    },
    "_meta": {"_credits": {"used": 0}}
}
```

`tests/Support/Fixture.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Support;

final class Fixture
{
    /** @return array<mixed> */
    public static function json(string $name): array
    {
        $path = __DIR__."/../Fixtures/fansapi/{$name}.json";

        return (array) json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
```

**Step 2: Write the failing test**

`tests/Unit/FansApi/DataObjectsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use Tests\Support\Fixture;

it('maps a transaction page to cents, UTC times, the cursor and the cost', function () {
    $page = TransactionPage::fromApi(Fixture::json('transactions-page'));
    $first = $page->items[0];

    expect($page->items)->toHaveCount(3)
        ->and($page->hasMore)->toBeTrue()
        ->and($page->nextMarker)->toBe(1796090000)
        ->and($page->creditsUsed)->toBe(1)
        ->and($page->newestSoldAt()?->toIso8601String())->toBe('2026-12-11T09:01:41+00:00')
        ->and([$first->externalId, $first->grossCents, $first->netCents, $first->feeCents, $first->vatCents])
        ->toBe(['00000000000000000000000000000001', 3000, 2400, 600, 633])
        ->and([$first->currency, $first->type, $first->status])->toBe(['USD', 'message', 'loading'])
        ->and($page->items[1]->grossCents)->toBe(1999);
});

it('tolerates missing optional fields and unknown extra fields', function () {
    $third = TransactionPage::fromApi(Fixture::json('transactions-page'))->items[2];

    expect([$third->vatCents, $third->taxCents, $third->status, $third->type])->toBe([0, 0, 'undo', 'new_subscription']);
});

it('keeps no fan data', function () {
    $encoded = json_encode(TransactionPage::fromApi(Fixture::json('transactions-page'))->items, JSON_THROW_ON_ERROR);

    expect($encoded)->not->toContain('FAN NAME')->not->toContain('u0000001')->not->toContain('onlyfans.com');
});

it('maps an empty page', function () {
    $page = TransactionPage::fromApi(Fixture::json('transactions-empty'));

    expect($page->items)->toBe([])
        ->and($page->hasMore)->toBeFalse()
        ->and($page->nextMarker)->toBeNull()
        ->and($page->newestSoldAt())->toBeNull();
});

it('maps accounts without their email', function () {
    $accounts = array_map(AccountData::fromApi(...), Fixture::json('accounts'));

    expect($accounts)->toEqual([
        new AccountData('acct_00000000000000000000000000000001', 'Model One', true),
        new AccountData('acct_00000000000000000000000000000002', 'Model Two', false),
    ]);
});

it('maps the free summary and compares snapshots', function () {
    $range = new DateRange('2026-11-12', '2027-01-10');
    $summary = AnalyticsSummary::fromApi(Fixture::json('summary')['data'], $range);

    expect([$summary->succeeded, $summary->refunded, $summary->disputed, $summary->grossCents, $summary->netCents])
        ->toBe([207, 9, 25, 964233, 771385])
        ->and(AnalyticsSummary::fromArray($summary->toArray()))->toEqual($summary)
        ->and($summary->sameAs(AnalyticsSummary::fromArray($summary->toArray())))->toBeTrue();

    $refunded = new AnalyticsSummary($range, 206, 10, 25, 964233, 771385);
    $newSale = new AnalyticsSummary($range, 207, 9, 25, 965233, 772185);

    expect($summary->reversalsDiffer($refunded))->toBeTrue()
        ->and($summary->reversalsDiffer($newSale))->toBeFalse()
        ->and($summary->sameAs($newSale))->toBeFalse()
        ->and(AnalyticsSummary::sum($range, [$summary, $newSale])->grossCents)->toBe(1929466);
});

it('maps totals per transaction type', function () {
    $tip = TypeTotals::fromApi(Fixture::json('by-type')['data']['tip']);

    expect($tip)->toEqual(new TypeTotals(11, 16300, 13040))
        ->and($tip->equals(new TypeTotals(11, 16300, 13040)))->toBeTrue()
        ->and($tip->equals(new TypeTotals(10, 16300, 13040)))->toBeFalse();
});
```

**Step 3: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/FansApi/DataObjectsTest.php
```

Expected: FAIL — `Class "App\FansApi\Data\TransactionPage" not found`.

**Step 4: Exceptions**

`app/FansApi/Exceptions/FansApiException.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

use RuntimeException;

/** Base type. Used directly for a request the API rejected that retrying cannot fix. */
class FansApiException extends RuntimeException
{
}
```

`app/FansApi/Exceptions/TransientApiException.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** A 5xx, a timeout or a dropped connection: worth retrying (R11). */
final class TransientApiException extends FansApiException
{
}
```

`app/FansApi/Exceptions/RateLimitedException.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** HTTP 429. Not charged by fansapi; the job waits and resumes without counting a failure. */
final class RateLimitedException extends FansApiException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct("fansapi rate limit reached; retry in {$retryAfterSeconds}s");
    }
}
```

`app/FansApi/Exceptions/TeamBlockedException.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** The whole team cannot use the API: out of credits or the key was rejected. All syncing pauses (R13). */
final class TeamBlockedException extends FansApiException
{
    public static function outOfCredits(): self
    {
        return new self('fansapi credits are exhausted (HTTP 402)');
    }

    public static function keyRejected(int $status): self
    {
        return new self("fansapi rejected the API key (HTTP {$status})");
    }
}
```

`app/FansApi/Exceptions/AccountUnauthenticatedException.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** One OnlyFans account lost its session. That account is skipped until it is authenticated again (R13). */
final class AccountUnauthenticatedException extends FansApiException
{
}
```

**Step 5: Data objects**

`app/FansApi/Data/AccountData.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Data;

final readonly class AccountData
{
    public function __construct(
        public string $externalId,
        public string $displayName,
        public bool $isAuthenticated,
    ) {}

    /** @param array<string, mixed> $item */
    public static function fromApi(array $item): self
    {
        $id = (string) $item['id'];

        return new self($id, (string) ($item['display_name'] ?? $id), (bool) ($item['is_authenticated'] ?? false));
    }
}
```

`app/FansApi/Data/TransactionData.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use App\Domain\Money;
use App\FansApi\Exceptions\FansApiException;
use Carbon\CarbonImmutable;

/** One sale as the sync needs it. The fan object and description are dropped here (R14, KTD10). */
final readonly class TransactionData
{
    public function __construct(
        public string $externalId,
        public int $grossCents,
        public int $netCents,
        public int $feeCents,
        public int $vatCents,
        public int $taxCents,
        public string $currency,
        public string $type,
        public string $status,
        public CarbonImmutable $soldAt,
    ) {}

    /** @param array<string, mixed> $item */
    public static function fromApi(array $item): self
    {
        if (! isset($item['id'], $item['createdAt'])) {
            throw new FansApiException('fansapi returned a transaction without an id or createdAt');
        }

        return new self(
            externalId: (string) $item['id'],
            grossCents: Money::toCents($item['amount'] ?? 0),
            netCents: Money::toCents($item['net'] ?? 0),
            feeCents: Money::toCents($item['fee'] ?? 0),
            vatCents: Money::toCents($item['vatAmount'] ?? 0),
            taxCents: Money::toCents($item['taxAmount'] ?? 0),
            currency: strtoupper((string) ($item['currency'] ?? 'USD')),
            type: (string) ($item['type'] ?? 'other'),
            status: (string) ($item['status'] ?? 'unknown'),
            soldAt: CarbonImmutable::parse((string) $item['createdAt'])->utc(),
        );
    }
}
```

`app/FansApi/Data/TransactionPage.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use Carbon\CarbonImmutable;

final readonly class TransactionPage
{
    /** @param list<TransactionData> $items newest first */
    public function __construct(
        public array $items,
        public bool $hasMore,
        public ?int $nextMarker,
        public int $creditsUsed,
    ) {}

    /** @param array<mixed> $body */
    public static function fromApi(array $body): self
    {
        $data = (array) ($body['data'] ?? []);
        $items = array_values(array_filter((array) ($data['list'] ?? []), 'is_array'));

        return new self(
            items: array_map(TransactionData::fromApi(...), $items),
            hasMore: (bool) ($data['hasMore'] ?? false),
            nextMarker: isset($data['nextMarker']) ? (int) $data['nextMarker'] : null,
            // Every transaction page is charged; the API reports the cost in _meta.
            creditsUsed: (int) ($body['_meta']['_credits']['used'] ?? 1),
        );
    }

    public function newestSoldAt(): ?CarbonImmutable
    {
        $newest = null;
        foreach ($this->items as $item) {
            if ($newest === null || $item->soldAt->gt($newest)) {
                $newest = $item->soldAt;
            }
        }

        return $newest;
    }
}
```

`app/FansApi/Data/AnalyticsSummary.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use App\Domain\DateRange;
use App\Domain\Money;

/**
 * The free summary for one or more accounts over a range. Totals include reversed sales (A12).
 * A new sale moves the totals, a payout moves succeeded, a refund moves refunded.
 */
final readonly class AnalyticsSummary
{
    public function __construct(
        public DateRange $range,
        public int $succeeded,
        public int $refunded,
        public int $disputed,
        public int $grossCents,
        public int $netCents,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromApi(array $data, DateRange $range): self
    {
        return new self(
            range: $range,
            succeeded: (int) ($data['succeeded_count'] ?? 0),
            refunded: (int) ($data['refunded_count'] ?? 0),
            disputed: (int) ($data['disputed_count'] ?? 0),
            grossCents: Money::toCents($data['total_gross'] ?? 0),
            netCents: Money::toCents($data['total_net'] ?? 0),
        );
    }

    /** @param iterable<self> $summaries */
    public static function sum(DateRange $range, iterable $summaries): self
    {
        [$succeeded, $refunded, $disputed, $gross, $net] = [0, 0, 0, 0, 0];
        foreach ($summaries as $summary) {
            $succeeded += $summary->succeeded;
            $refunded += $summary->refunded;
            $disputed += $summary->disputed;
            $gross += $summary->grossCents;
            $net += $summary->netCents;
        }

        return new self($range, $succeeded, $refunded, $disputed, $gross, $net);
    }

    public function sameAs(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    public function reversalsDiffer(self $other): bool
    {
        return $this->refunded !== $other->refunded || $this->disputed !== $other->disputed;
    }

    /** @return array{from: string, to: string, succeeded: int, refunded: int, disputed: int, gross_cents: int, net_cents: int} */
    public function toArray(): array
    {
        return [
            'from' => $this->range->from,
            'to' => $this->range->to,
            'succeeded' => $this->succeeded,
            'refunded' => $this->refunded,
            'disputed' => $this->disputed,
            'gross_cents' => $this->grossCents,
            'net_cents' => $this->netCents,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            new DateRange((string) $data['from'], (string) $data['to']),
            (int) $data['succeeded'],
            (int) $data['refunded'],
            (int) $data['disputed'],
            (int) $data['gross_cents'],
            (int) $data['net_cents'],
        );
    }
}
```

`app/FansApi/Data/TypeTotals.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use App\Domain\Money;

final readonly class TypeTotals
{
    public function __construct(
        public int $sales,
        public int $grossCents,
        public int $netCents,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromApi(array $data): self
    {
        return new self((int) ($data['count'] ?? 0), Money::toCents($data['gross'] ?? 0), Money::toCents($data['net'] ?? 0));
    }

    public function equals(self $other): bool
    {
        return $this->sales === $other->sales
            && $this->grossCents === $other->grossCents
            && $this->netCents === $other->netCents;
    }
}
```

**Step 6: Run the test**

```bash
./vendor/bin/sail test tests/Unit/FansApi/DataObjectsTest.php
```

Expected: PASS (7 tests).

**Step 7: Commit**

```bash
git add app/FansApi tests/Fixtures tests/Support/Fixture.php tests/Unit/FansApi/DataObjectsTest.php
git commit -m "feat: map fansapi responses to data objects without fan data"
```

---

## Phase D — Storage: schema, models, repositories (U4)

### Task 9: Schema, enums, models and factories

**Files:**
- Create: `database/migrations/2026_12_11_000001_create_accounts_table.php`, `..._000002_create_sales_table.php`, `..._000003_create_sync_runs_table.php`
- Create: `app/Enums/SyncKind.php`, `app/Enums/RunOutcome.php`
- Create: `app/Models/Account.php`, `app/Models/Sale.php`, `app/Models/SyncRun.php`
- Create: `database/factories/AccountFactory.php`, `database/factories/SaleFactory.php`
- Modify: `app/Providers/AppServiceProvider.php` (bind `ShiftClock`)
- Test: `tests/Feature/Models/SaleModelTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\SaleCategory;
use App\Domain\Shift;
use App\Models\Account;
use App\Models\Sale;

it('stores a sale with its shift slot, in UTC, with typed attributes', function () {
    $sale = Sale::factory()->soldAt('2026-12-12 02:30:00')->create()->fresh();

    expect($sale->shift)->toBe(Shift::Three)
        ->and($sale->shift_date->format('Y-m-d'))->toBe('2026-12-11')
        ->and($sale->sold_at->utc()->toIso8601String())->toBe('2026-12-12T02:30:00+00:00')
        ->and($sale->category)->toBe(SaleCategory::PpvMessages)
        ->and($sale->gross_cents)->toBeInt();
});

it('removes an account\'s sales with the account', function () {
    $account = Account::factory()->create();
    Sale::factory()->for($account)->count(2)->create();

    $account->delete();

    expect(Sale::count())->toBe(0);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Models/SaleModelTest.php
```

Expected: FAIL — `Class "App\Models\Sale" not found`.

**Step 3: Migrations**

`database/migrations/2026_12_11_000001_create_accounts_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('external_id', 64)->unique();
            $table->string('display_name');
            $table->boolean('is_authenticated')->default(true);
            $table->boolean('in_scope')->default(true);
            // Newest sale time from the last completed walk; only moves forward (KTD3).
            $table->timestampTz('watermark')->nullable();
            // The walk in progress, saved with every page so a retry resumes at the failed page (KTD3).
            $table->timestampTz('walk_from')->nullable();
            $table->bigInteger('walk_marker')->nullable();
            $table->timestampTz('walk_newest_at')->nullable();
            $table->timestampTz('backfilled_at')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->string('last_error', 500)->nullable();
            // The analytics summary committed by the last successful sync (KTD11).
            $table->jsonb('analytics_snapshot')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
```

`database/migrations/2026_12_11_000002_create_sales_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->bigInteger('gross_cents');
            $table->bigInteger('net_cents');
            $table->bigInteger('fee_cents');
            $table->bigInteger('vat_cents');
            $table->bigInteger('tax_cents');
            $table->char('currency', 3);
            $table->string('type', 40);
            $table->string('category', 20);
            $table->string('status', 20);
            $table->timestampTz('sold_at');
            $table->date('shift_date');
            $table->unsignedSmallInteger('shift');
            $table->timestampsTz();

            // The database enforces "stored once" (KTD2).
            $table->unique(['account_id', 'external_id']);
            // The report scans a range of shift dates and groups by account.
            $table->index(['shift_date', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
```

`database/migrations/2026_12_11_000003_create_sync_runs_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            // Null for a change-detection run, which covers all accounts.
            $table->foreignId('account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('outcome', 20);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedInteger('credits_used')->default(0);
            $table->unsignedInteger('rows_upserted')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();

            $table->index(['kind', 'outcome', 'finished_at']);
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_runs');
    }
};
```

**Step 4: Enums**

`app/Enums/SyncKind.php`:

```php
<?php

declare(strict_types=1);

namespace App\Enums;

enum SyncKind: string
{
    /** Whole report window; runs until the account's first walk completes. */
    case Backfill = 'backfill';
    /** From the watermark minus the overlap. */
    case Incremental = 'incremental';
    /** Whole report window again, after refunds or disputes changed. */
    case Reconcile = 'reconcile';
    /** The free change-detection cycle across all accounts. */
    case Detect = 'detect';
}
```

`app/Enums/RunOutcome.php`:

```php
<?php

declare(strict_types=1);

namespace App\Enums;

enum RunOutcome: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case RateLimited = 'rate_limited';
}
```

**Step 5: Models**

`app/Models/Account.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $external_id
 * @property string $display_name
 * @property bool $is_authenticated
 * @property bool $in_scope
 * @property CarbonImmutable|null $watermark
 * @property CarbonImmutable|null $walk_from
 * @property int|null $walk_marker
 * @property CarbonImmutable|null $walk_newest_at
 * @property CarbonImmutable|null $backfilled_at
 * @property CarbonImmutable|null $last_synced_at
 * @property string|null $last_error
 * @property array<string, mixed>|null $analytics_snapshot
 */
final class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected $fillable = [
        'external_id', 'display_name', 'is_authenticated', 'in_scope',
        'watermark', 'walk_from', 'walk_marker', 'walk_newest_at',
        'backfilled_at', 'last_synced_at', 'last_error', 'analytics_snapshot',
    ];

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    protected function casts(): array
    {
        return [
            'is_authenticated' => 'boolean',
            'in_scope' => 'boolean',
            'watermark' => 'immutable_datetime',
            'walk_from' => 'immutable_datetime',
            'walk_marker' => 'integer',
            'walk_newest_at' => 'immutable_datetime',
            'backfilled_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
            'analytics_snapshot' => 'array',
        ];
    }
}
```

`app/Models/Sale.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\SaleCategory;
use App\Domain\Shift;
use Carbon\CarbonImmutable;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $account_id
 * @property string $external_id
 * @property int $gross_cents
 * @property int $net_cents
 * @property int $fee_cents
 * @property int $vat_cents
 * @property int $tax_cents
 * @property string $currency
 * @property string $type
 * @property SaleCategory $category
 * @property string $status
 * @property CarbonImmutable $sold_at
 * @property CarbonImmutable $shift_date
 * @property Shift $shift
 */
final class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use HasFactory;

    /** Refunds and chargebacks both arrive as this status (A6). Excluded from every total (R15). */
    public const STATUS_REVERSED = 'undo';

    /** @var list<string> */
    public const KNOWN_STATUSES = ['loading', 'done', 'undo'];

    protected $fillable = [
        'account_id', 'external_id', 'gross_cents', 'net_cents', 'fee_cents', 'vat_cents', 'tax_cents',
        'currency', 'type', 'category', 'status', 'sold_at', 'shift_date', 'shift',
    ];

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    protected function casts(): array
    {
        return [
            'gross_cents' => 'integer',
            'net_cents' => 'integer',
            'fee_cents' => 'integer',
            'vat_cents' => 'integer',
            'tax_cents' => 'integer',
            'category' => SaleCategory::class,
            'sold_at' => 'immutable_datetime',
            'shift_date' => 'immutable_date',
            'shift' => Shift::class,
        ];
    }
}
```

`app/Models/SyncRun.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $account_id
 * @property SyncKind $kind
 * @property RunOutcome $outcome
 * @property int $requests
 * @property int $credits_used
 * @property int $rows_upserted
 * @property string|null $error
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 */
final class SyncRun extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'account_id', 'kind', 'outcome', 'requests', 'credits_used', 'rows_upserted', 'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => SyncKind::class,
            'outcome' => RunOutcome::class,
            'requests' => 'integer',
            'credits_used' => 'integer',
            'rows_upserted' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
```

**Step 6: Bind the shift clock**

In `AppServiceProvider::register()`:

```php
        $this->app->singleton(ShiftClock::class, fn () => new ShiftClock(config()->string('fansapi.timezone')));
```

with `use App\Domain\ShiftClock;` at the top.

**Step 7: Factories**

`database/factories/AccountFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Account> */
final class AccountFactory extends Factory
{
    protected $model = Account::class;

    public function definition(): array
    {
        return [
            'external_id' => 'acct_'.Str::lower(Str::random(32)),
            'display_name' => fake()->firstName(),
            'is_authenticated' => true,
            'in_scope' => true,
        ];
    }

    public function backfilled(): static
    {
        return $this->state(fn () => ['backfilled_at' => now()->subDay()]);
    }
}
```

`database/factories/SaleFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\SaleCategory;
use App\Domain\ShiftClock;
use App\Models\Account;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Sale> */
final class SaleFactory extends Factory
{
    protected $model = Sale::class;

    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'external_id' => Str::lower(Str::random(32)),
            'gross_cents' => 1000,
            'net_cents' => 800,
            'fee_cents' => 200,
            'vat_cents' => 0,
            'tax_cents' => 0,
            'currency' => 'USD',
            'type' => 'message',
            'category' => SaleCategory::PpvMessages,
            'status' => 'done',
            ...$this->slot(CarbonImmutable::now()->subHours(3)),
        ];
    }

    public function soldAt(string $utc): static
    {
        return $this->state(fn () => $this->slot(CarbonImmutable::parse($utc, 'UTC')));
    }

    public function gross(int $grossCents, ?int $netCents = null): static
    {
        $net = $netCents ?? intdiv($grossCents * 4, 5);

        return $this->state(['gross_cents' => $grossCents, 'net_cents' => $net, 'fee_cents' => $grossCents - $net]);
    }

    public function ofType(string $type): static
    {
        return $this->state(['type' => $type, 'category' => SaleCategory::fromApiType($type)]);
    }

    /** @return array{sold_at: CarbonImmutable, shift_date: string, shift: \App\Domain\Shift} */
    private function slot(CarbonImmutable $instant): array
    {
        $slot = app(ShiftClock::class)->slotFor($instant);

        return ['sold_at' => $instant, 'shift_date' => $slot->date, 'shift' => $slot->shift];
    }
}
```

**Step 8: Run the test and check rollback**

```bash
./vendor/bin/sail test tests/Feature/Models/SaleModelTest.php
./vendor/bin/sail artisan migrate:fresh
./vendor/bin/sail artisan migrate:rollback --step=3
./vendor/bin/sail artisan migrate
```

Expected: tests PASS; rollback and migrate run without errors.

**Step 9: Commit**

```bash
git add database app/Enums app/Models app/Providers/AppServiceProvider.php tests/Feature/Models
git commit -m "feat: add accounts, sales and sync_runs schema with models and factories"
```

---

### Task 10: SaleRepository — idempotent upsert

**Files:**
- Create: `app/Repositories/SaleRepository.php`
- Test: `tests/Feature/Repositories/SaleRepositoryUpsertTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Sale;
use App\Repositories\SaleRepository;

beforeEach(function () {
    $this->repo = app(SaleRepository::class);
    $this->row = fn (Account $account, string $id, string $status = 'loading') => [
        'account_id' => $account->id,
        'external_id' => $id,
        'gross_cents' => 3000,
        'net_cents' => 2400,
        'fee_cents' => 600,
        'vat_cents' => 633,
        'tax_cents' => 0,
        'currency' => 'USD',
        'type' => 'message',
        'category' => 'ppv_messages',
        'status' => $status,
        'sold_at' => '2026-12-11 09:01:41+00:00',
        'shift_date' => '2026-12-10',
        'shift' => 3,
    ];
});

it('stores a sale once however many times it is written', function () {
    $account = Account::factory()->create();
    $rows = [($this->row)($account, 'tx1'), ($this->row)($account, 'tx2')];

    expect($this->repo->upsert($rows))->toBe(2);
    $this->repo->upsert($rows);

    expect(Sale::count())->toBe(2);
});

it('updates a stored sale whose status changed', function () {
    $account = Account::factory()->create();
    $this->repo->upsert([($this->row)($account, 'tx1', 'loading')]);

    $this->repo->upsert([($this->row)($account, 'tx1', 'undo')]);

    expect(Sale::count())->toBe(1)->and(Sale::sole()->status)->toBe('undo');
});

it('lets two accounts hold the same transaction id', function () {
    [$a, $b] = Account::factory()->count(2)->create();

    $this->repo->upsert([($this->row)($a, 'same'), ($this->row)($b, 'same')]);

    expect(Sale::count())->toBe(2);
});

it('accepts a batch that repeats one id, keeping the last copy', function () {
    $account = Account::factory()->create();

    $this->repo->upsert([($this->row)($account, 'tx1', 'loading'), ($this->row)($account, 'tx1', 'done')]);

    expect(Sale::sole()->status)->toBe('done');
});

it('does nothing for an empty batch', function () {
    expect($this->repo->upsert([]))->toBe(0);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Repositories/SaleRepositoryUpsertTest.php
```

Expected: FAIL — `Target class [App\Repositories\SaleRepository] does not exist`.

**Step 3: Minimal implementation**

`app/Repositories/SaleRepository.php`:

```php
<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Sale;

final class SaleRepository
{
    private const UPDATABLE = [
        'gross_cents', 'net_cents', 'fee_cents', 'vat_cents', 'tax_cents',
        'currency', 'type', 'category', 'status', 'sold_at', 'shift_date', 'shift',
    ];

    /**
     * Insert new sales and update changed ones in one statement (KTD2).
     *
     * @param  list<array<string, int|string>>  $rows
     * @return int rows written
     */
    public function upsert(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        // PostgreSQL refuses to touch one row twice in one statement, so keep the last copy of each id.
        $unique = array_values(array_column($rows, null, 'external_id'));

        Sale::query()->upsert($unique, ['account_id', 'external_id'], self::UPDATABLE);

        return count($unique);
    }
}
```

Note: `array_column(..., null, 'external_id')` keys by external id only, which is right inside one call because one call always carries one account's rows (Task 17 saves one page of one account per call).

**Step 4: Run the test**

Expected: PASS (5 tests).

**Step 5: Commit**

```bash
git add app/Repositories/SaleRepository.php tests/Feature/Repositories/SaleRepositoryUpsertTest.php
git commit -m "feat: store sales idempotently with a single upsert"
```

---

### Task 11: AccountRepository — scope, directory and walk markers

**Files:**
- Create: `app/Repositories/AccountRepository.php`
- Test: `tests/Feature/Repositories/AccountRepositoryTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\Models\Account;
use App\Repositories\AccountRepository;
use Carbon\CarbonImmutable;

beforeEach(fn () => $this->repo = app(AccountRepository::class));

it('lists syncable accounts: in scope and authenticated, by id', function () {
    $first = Account::factory()->create();
    Account::factory()->create(['in_scope' => false]);
    Account::factory()->create(['is_authenticated' => false]);
    $second = Account::factory()->create();

    expect($this->repo->syncable()->pluck('id')->all())->toBe([$first->id, $second->id]);
});

it('lists in-scope accounts by name for the report', function () {
    Account::factory()->create(['display_name' => 'Zoe']);
    Account::factory()->create(['display_name' => 'Ava', 'is_authenticated' => false]);
    Account::factory()->create(['display_name' => 'Out', 'in_scope' => false]);

    expect($this->repo->inScope()->pluck('display_name')->all())->toBe(['Ava', 'Zoe']);
});

it('finds accounts by external id and knows whether any exist', function () {
    expect($this->repo->any())->toBeFalse();

    $account = Account::factory()->create(['external_id' => 'acct_a']);

    expect($this->repo->any())->toBeTrue()
        ->and($this->repo->findByExternalId('acct_a')?->id)->toBe($account->id)
        ->and($this->repo->findByExternalId('acct_missing'))->toBeNull();
});

it('applies the directory: names, authentication, allow-list and removed accounts', function () {
    Account::factory()->create(['external_id' => 'acct_gone', 'display_name' => 'Gone']);
    Account::factory()->create(['external_id' => 'acct_a', 'display_name' => 'Old name']);

    $this->repo->syncDirectory([
        new AccountData('acct_a', 'Ava', true),
        new AccountData('acct_b', 'Bea', false),
        new AccountData('acct_c', 'Cleo', true),
    ], ['acct_a', 'acct_b']);

    $lines = Account::query()->orderBy('external_id')->get()
        ->map(fn (Account $a) => sprintf('%s|%s|%d|%d', $a->external_id, $a->display_name, $a->is_authenticated, $a->in_scope))
        ->all();

    expect($lines)->toBe(['acct_a|Ava|1|1', 'acct_b|Bea|0|1', 'acct_c|Cleo|1|0', 'acct_gone|Gone|1|0']);
});

it('keeps the newest sale seen across the pages of a walk', function () {
    $account = Account::factory()->create();
    $from = CarbonImmutable::parse('2026-11-12 10:00:00', 'UTC');

    $this->repo->saveWalkProgress($account, $from, 1796900000, CarbonImmutable::parse('2026-12-11 14:00:00', 'UTC'));
    $this->repo->saveWalkProgress($account, $from, null, CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'));

    $account->refresh();
    expect($account->walk_from?->toIso8601String())->toBe('2026-11-12T10:00:00+00:00')
        ->and($account->walk_marker)->toBeNull()
        ->and($account->walk_newest_at?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00');
});

it('completes a walk: watermark only forward, walk cleared, backfill stamped once, snapshot stored', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $account = Account::factory()->create([
        'watermark' => '2026-12-11 12:00:00+00',
        'walk_from' => '2026-12-11 10:00:00+00',
        'walk_marker' => 123,
        'walk_newest_at' => '2026-12-11 11:00:00+00',
        'backfilled_at' => '2026-12-01 00:00:00+00',
        'last_error' => 'fansapi returned 502',
    ]);
    $snapshot = new AnalyticsSummary(new DateRange('2026-11-12', '2027-01-10'), 1, 0, 0, 1000, 800);

    $this->repo->completeWalk($account, now(), $snapshot);

    $account->refresh();
    expect($account->watermark?->toIso8601String())->toBe('2026-12-11T12:00:00+00:00')
        ->and([$account->walk_from, $account->walk_marker, $account->walk_newest_at])->toBe([null, null, null])
        ->and($account->backfilled_at?->toIso8601String())->toBe('2026-12-01T00:00:00+00:00')
        ->and($account->last_synced_at?->toIso8601String())->toBe('2026-12-11T15:00:00+00:00')
        ->and($account->last_error)->toBeNull()
        ->and($account->analytics_snapshot)->toBe($snapshot->toArray());
});

it('moves the watermark to the newest sale of the walk and keeps the old snapshot when none is given', function () {
    $account = Account::factory()->create([
        'watermark' => '2026-12-11 08:00:00+00',
        'walk_newest_at' => '2026-12-11 14:00:00+00',
        'analytics_snapshot' => ['kept' => true],
    ]);

    $this->repo->completeWalk($account, now(), null);

    $account->refresh();
    expect($account->watermark?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00')
        ->and($account->backfilled_at)->not->toBeNull()
        ->and($account->analytics_snapshot)->toBe(['kept' => true]);
});

it('records errors and lost authentication', function () {
    $account = Account::factory()->create();

    $this->repo->recordError($account, 'fansapi returned 502');
    expect($account->fresh()->last_error)->toBe('fansapi returned 502');

    $this->repo->markUnauthenticated($account, 'Account acct_x needs re-authentication');
    expect($account->fresh()->is_authenticated)->toBeFalse()
        ->and($account->fresh()->last_error)->toBe('Account acct_x needs re-authentication');
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Repositories/AccountRepositoryTest.php
```

Expected: FAIL — `Target class [App\Repositories\AccountRepository] does not exist`.

**Step 3: Minimal implementation**

`app/Repositories/AccountRepository.php`:

```php
<?php

declare(strict_types=1);

namespace App\Repositories;

use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccountRepository
{
    public function find(int $id): ?Account
    {
        return Account::query()->find($id);
    }

    public function findByExternalId(string $externalId): ?Account
    {
        return Account::query()->where('external_id', $externalId)->first();
    }

    public function any(): bool
    {
        return Account::query()->exists();
    }

    /** Accounts the sync may call: in scope and authenticated. @return Collection<int, Account> */
    public function syncable(): Collection
    {
        return Account::query()->where('in_scope', true)->where('is_authenticated', true)->orderBy('id')->get();
    }

    /** Accounts the report shows, quiet or not (R6). @return Collection<int, Account> */
    public function inScope(): Collection
    {
        return Account::query()->where('in_scope', true)->orderBy('display_name')->orderBy('id')->get();
    }

    /**
     * Mirror the API's account list. Accounts the API no longer returns leave the scope but keep their sales.
     *
     * @param  list<AccountData>  $remote
     * @param  list<string>  $allowlist  empty means every account
     */
    public function syncDirectory(array $remote, array $allowlist): void
    {
        $rows = array_map(fn (AccountData $account) => [
            'external_id' => $account->externalId,
            'display_name' => $account->displayName,
            'is_authenticated' => $account->isAuthenticated,
            'in_scope' => $allowlist === [] || in_array($account->externalId, $allowlist, true),
        ], $remote);

        DB::transaction(function () use ($rows): void {
            Account::query()->upsert($rows, ['external_id'], ['display_name', 'is_authenticated', 'in_scope']);
            Account::query()->whereNotIn('external_id', array_column($rows, 'external_id'))->update(['in_scope' => false]);
        });
    }

    public function saveWalkProgress(Account $account, CarbonImmutable $from, ?int $marker, ?CarbonImmutable $newestOnPage): void
    {
        $account->update([
            'walk_from' => $from,
            'walk_marker' => $marker,
            'walk_newest_at' => self::later($account->walk_newest_at, $newestOnPage),
        ]);
    }

    /** Close a fully walked window (KTD3). The snapshot is kept when none is given. */
    public function completeWalk(Account $account, CarbonImmutable $now, ?AnalyticsSummary $snapshot): void
    {
        $account->update([
            'watermark' => self::later($account->watermark, $account->walk_newest_at),
            'walk_from' => null,
            'walk_marker' => null,
            'walk_newest_at' => null,
            'backfilled_at' => $account->backfilled_at ?? $now,
            'last_synced_at' => $now,
            'last_error' => null,
            'analytics_snapshot' => $snapshot?->toArray() ?? $account->analytics_snapshot,
        ]);
    }

    public function recordError(Account $account, string $error): void
    {
        $account->update(['last_error' => Str::limit($error, 480)]);
    }

    public function markUnauthenticated(Account $account, string $error): void
    {
        $account->update(['is_authenticated' => false, 'last_error' => Str::limit($error, 480)]);
    }

    private static function later(?CarbonImmutable $a, ?CarbonImmutable $b): ?CarbonImmutable
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return $a->max($b);
    }
}
```

`syncDirectory` is only called with a non-empty list (Task 20 guards it), so `whereNotIn` never receives an empty array.

**Step 4: Run the test**

Expected: PASS (8 tests).

**Step 5: Commit**

```bash
git add app/Repositories/AccountRepository.php tests/Feature/Repositories/AccountRepositoryTest.php
git commit -m "feat: add account repository for scope, directory and walk markers"
```

---

### Task 12: SyncRunRepository — cost and freshness records

**Files:**
- Create: `app/Repositories/SyncRunRepository.php`
- Test: `tests/Feature/Repositories/SyncRunRepositoryTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\Models\Account;
use App\Repositories\SyncRunRepository;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->repo = app(SyncRunRepository::class);
});

it('starts, counts and finishes a run', function () {
    $run = $this->repo->start(Account::factory()->create(), SyncKind::Backfill);
    expect($run->outcome)->toBe(RunOutcome::Running);

    $this->repo->recordRequests($run, requests: 1, credits: 1, rows: 100);
    $this->repo->recordRequests($run, requests: 1, credits: 1, rows: 40);
    $this->repo->finish($run, RunOutcome::Failed, str_repeat('x', 600));

    $run->refresh();
    expect([$run->requests, $run->credits_used, $run->rows_upserted])->toBe([2, 2, 140])
        ->and($run->outcome)->toBe(RunOutcome::Failed)
        ->and(strlen((string) $run->error))->toBeLessThanOrEqual(500)
        ->and($run->finished_at?->toIso8601String())->toBe('2026-12-11T15:00:00+00:00');
});

it('knows when a kind of run last succeeded', function () {
    expect($this->repo->lastSuccessAt(SyncKind::Detect))->toBeNull();

    $old = $this->repo->start(null, SyncKind::Detect);
    $this->repo->finish($old, RunOutcome::Succeeded);
    $this->travel(15)->minutes();
    $failed = $this->repo->start(null, SyncKind::Detect);
    $this->repo->finish($failed, RunOutcome::Failed, 'boom');

    expect($this->repo->lastSuccessAt(SyncKind::Detect)?->toIso8601String())->toBe('2026-12-11T15:00:00+00:00');
});

it('sums requests and credits since a moment', function () {
    $this->repo->recordRequests($this->repo->start(null, SyncKind::Detect), requests: 4);
    $this->repo->recordRequests($this->repo->start(null, SyncKind::Incremental), requests: 3, credits: 3);

    expect($this->repo->usageSince(now()->subDay()))->toBe(['requests' => 7, 'credits' => 3])
        ->and($this->repo->usageSince(now()->addMinute()))->toBe(['requests' => 0, 'credits' => 0]);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Repositories/SyncRunRepositoryTest.php
```

Expected: FAIL — `Target class [App\Repositories\SyncRunRepository] does not exist`.

**Step 3: Minimal implementation**

`app/Repositories/SyncRunRepository.php`:

```php
<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\Models\Account;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class SyncRunRepository
{
    public function start(?Account $account, SyncKind $kind): SyncRun
    {
        return SyncRun::query()->create([
            'account_id' => $account?->id,
            'kind' => $kind,
            'outcome' => RunOutcome::Running,
            'requests' => 0,
            'credits_used' => 0,
            'rows_upserted' => 0,
            'started_at' => now(),
        ]);
    }

    public function recordRequests(SyncRun $run, int $requests, int $credits = 0, int $rows = 0): void
    {
        $run->update([
            'requests' => $run->requests + $requests,
            'credits_used' => $run->credits_used + $credits,
            'rows_upserted' => $run->rows_upserted + $rows,
        ]);
    }

    public function finish(SyncRun $run, RunOutcome $outcome, ?string $error = null): SyncRun
    {
        $run->update([
            'outcome' => $outcome,
            'error' => $error === null ? null : Str::limit($error, 480),
            'finished_at' => now(),
        ]);

        return $run;
    }

    public function lastSuccessAt(SyncKind $kind): ?CarbonImmutable
    {
        $finishedAt = SyncRun::query()
            ->where('kind', $kind)
            ->where('outcome', RunOutcome::Succeeded)
            ->max('finished_at');

        return $finishedAt === null ? null : CarbonImmutable::parse((string) $finishedAt)->utc();
    }

    /** @return array{requests: int, credits: int} */
    public function usageSince(CarbonImmutable $since): array
    {
        $totals = SyncRun::query()
            ->where('started_at', '>=', $since)
            ->selectRaw('coalesce(sum(requests), 0) as requests, coalesce(sum(credits_used), 0) as credits')
            ->toBase()
            ->first();

        return ['requests' => (int) ($totals->requests ?? 0), 'credits' => (int) ($totals->credits ?? 0)];
    }
}
```

**Step 4: Run the test**

Expected: PASS (3 tests).

**Step 5: Commit**

```bash
git add app/Repositories/SyncRunRepository.php tests/Feature/Repositories/SyncRunRepositoryTest.php
git commit -m "feat: record request and credit cost of every sync run"
```

---

## Phase E — API gateway (U5)

### Task 13: `FansApi` interface and the HTTP client

**Files:**
- Create: `app/FansApi/FansApi.php`, `app/FansApi/HttpFansApi.php`
- Test: `tests/Unit/FansApi/HttpFansApiTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Exceptions\AccountUnauthenticatedException;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\FansApi\HttpFansApi;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Fixture;

beforeEach(function () {
    $this->api = new HttpFansApi('https://fansapi.test/api', 'secret-key', timeoutSeconds: 5, pageSize: 100, concurrency: 2);
    $this->from = CarbonImmutable::parse('2026-11-12 10:00:00', 'UTC');
    $this->range = new DateRange('2026-11-12', '2027-01-10');
    $this->failureOf = fn (callable $call) => rescue($call, fn (Throwable $e) => $e, report: false);
});

it('asks for one page from the window start, at the largest page size, from the marker', function () {
    Http::fake(['fansapi.test/api/acct_1/transactions*' => Http::response(Fixture::json('transactions-page'))]);

    $page = $this->api->transactions('acct_1', $this->from, 1796979701);

    expect($page->items)->toHaveCount(3);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://fansapi.test/api/acct_1/transactions?')
        && (int) $request['limit'] === 100
        && $request['startDate'] === '2026-11-12 10:00:00'
        && (int) $request['marker'] === 1796979701
        && $request->hasHeader('Authorization', 'Bearer secret-key')
        && $request->hasHeader('User-Agent', 'elite-only-shift-report/1.0'));
});

it('leaves the marker out on the first page', function () {
    Http::fake(['fansapi.test/*' => Http::response(Fixture::json('transactions-empty'))]);

    $this->api->transactions('acct_1', $this->from, null);

    Http::assertSent(fn (Request $request) => ! isset($request['marker']));
});

it('classifies failures so the sync knows what to do', function (int $status, string $body, string $type) {
    Http::fake(['fansapi.test/*' => Http::response($body, $status)]);

    expect(($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null)))->toBeInstanceOf($type);
})->with([
    'out of credits' => [402, '{"message":"Insufficient credits"}', TeamBlockedException::class],
    'key rejected' => [401, '{"message":"Unauthenticated."}', TeamBlockedException::class],
    'account session expired' => [401, '{"error":"SESSION_EXPIRED:NEEDS_REAUTHENTICATION"}', AccountUnauthenticatedException::class],
    'server error' => [500, 'oops', TransientApiException::class],
    'bad gateway' => [502, 'oops', TransientApiException::class],
    'timeout' => [408, '', TransientApiException::class],
]);

it('passes on the Retry-After delay, defaulting to 60 seconds', function (array $headers, int $seconds) {
    Http::fake(['fansapi.test/*' => Http::response('', 429, $headers)]);

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure)->toBeInstanceOf(RateLimitedException::class)
        ->and($failure->retryAfterSeconds)->toBe($seconds);
})->with([
    'header given' => [['Retry-After' => '30'], 30],
    'no header' => [[], 60],
]);

it('does not mark a rejected request as worth retrying', function () {
    Http::fake(['fansapi.test/*' => Http::response('{"message":"The limit may not be greater than 100."}', 422)]);

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure)->toBeInstanceOf(FansApiException::class)
        ->not->toBeInstanceOf(TransientApiException::class)
        ->and($failure->getMessage())->toContain('HTTP 422')->toContain('limit may not be greater');
});

it('treats a dropped connection as transient', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    expect(fn () => $this->api->transactions('acct_1', $this->from, null))->toThrow(TransientApiException::class);
});

it('never puts the API key in an error message', function (int $status) {
    Http::fake(['fansapi.test/*' => Http::response('{"message":"nope"}', $status)]);

    $failure = ($this->failureOf)(fn () => $this->api->transactions('acct_1', $this->from, null));

    expect($failure->getMessage())->not->toContain('secret-key');
})->with([401, 402, 422, 429, 500]);

it('lists accounts from the bare array the API returns', function () {
    Http::fake(['fansapi.test/api/accounts' => Http::response(Fixture::json('accounts'))]);

    $accounts = $this->api->accounts();

    expect($accounts)->toHaveCount(2)
        ->and($accounts[0]->externalId)->toBe('acct_00000000000000000000000000000001')
        ->and($accounts[1]->isAuthenticated)->toBeFalse();
});

it('asks the free summary for a set of accounts and a date range', function () {
    Http::fake(['fansapi.test/api/analytics/financial/transactions/summary' => Http::response(Fixture::json('summary'))]);

    $summary = $this->api->summary(['acct_1', 'acct_2'], $this->range);

    expect($summary->grossCents)->toBe(964233)->and($summary->range)->toBe($this->range);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request['account_ids'] === ['acct_1', 'acct_2']
        && $request['start_date'] === '2026-11-12'
        && $request['end_date'] === '2027-01-10');
});

it('asks for one summary per account in parallel and skips accounts whose call failed', function () {
    Http::fake(fn (Request $request) => $request['account_ids'] === ['acct_2']
        ? Http::response('{"message":"One or more selected accounts are invalid"}', 422)
        : Http::response(Fixture::json('summary')));

    $summaries = $this->api->summaries(['acct_1', 'acct_2', 'acct_3'], $this->range);

    expect(array_keys($summaries))->toBe(['acct_1', 'acct_3']);
    Http::assertSentCount(3);
});

it('reads totals per transaction type', function () {
    Http::fake(['fansapi.test/api/analytics/financial/transactions/by-type' => Http::response(Fixture::json('by-type'))]);

    $totals = $this->api->totalsByType('acct_1', $this->range);

    expect(array_keys($totals))->toBe(['tip', 'message'])
        ->and($totals['message']->grossCents)->toBe(343999);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/FansApi/HttpFansApiTest.php
```

Expected: FAIL — `Class "App\FansApi\HttpFansApi" not found`.

**Step 3: The interface**

`app/FansApi/FansApi.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi;

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use App\FansApi\Exceptions\FansApiException;
use Carbon\CarbonImmutable;

/** The only door to fansapi.com. Every failure surfaces as a FansApiException subtype (KTD7). */
interface FansApi
{
    /**
     * @return list<AccountData>
     *
     * @throws FansApiException
     */
    public function accounts(): array;

    /**
     * One paid page of an account's transactions, newest first, no older than $from, starting at $marker.
     *
     * @throws FansApiException
     */
    public function transactions(string $accountId, CarbonImmutable $from, ?int $marker): TransactionPage;

    /**
     * Free. One summary for all the given accounts together.
     *
     * @param  list<string>  $accountIds
     *
     * @throws FansApiException
     */
    public function summary(array $accountIds, DateRange $range): AnalyticsSummary;

    /**
     * Free. One summary per account, asked in parallel. Accounts whose call failed are left out.
     *
     * @param  list<string>  $accountIds
     * @return array<string, AnalyticsSummary>
     */
    public function summaries(array $accountIds, DateRange $range): array;

    /**
     * Free. Count and totals per transaction type, reversed sales included.
     *
     * @return array<string, TypeTotals>
     *
     * @throws FansApiException
     */
    public function totalsByType(string $accountId, DateRange $range): array;
}
```

**Step 4: The HTTP implementation**

`app/FansApi/HttpFansApi.php`:

```php
<?php

declare(strict_types=1);

namespace App\FansApi;

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use App\FansApi\Exceptions\AccountUnauthenticatedException;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class HttpFansApi implements FansApi
{
    private const SUMMARY = 'analytics/financial/transactions/summary';

    private const BY_TYPE = 'analytics/financial/transactions/by-type';

    // Cloudflare in front of fansapi blocks some default user agents (live test, 2026-12-11).
    private const USER_AGENT = 'elite-only-shift-report/1.0';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $key,
        private readonly int $timeoutSeconds,
        private readonly int $pageSize,
        private readonly int $concurrency,
    ) {}

    public function accounts(): array
    {
        $items = $this->send(fn (PendingRequest $http) => $http->get('accounts'))->json();

        return array_map(
            AccountData::fromApi(...),
            array_values(array_filter(is_array($items) ? $items : [], 'is_array')),
        );
    }

    public function transactions(string $accountId, CarbonImmutable $from, ?int $marker): TransactionPage
    {
        $query = ['limit' => $this->pageSize, 'startDate' => $from->utc()->format('Y-m-d H:i:s')];
        if ($marker !== null) {
            $query['marker'] = $marker;
        }

        $response = $this->send(
            fn (PendingRequest $http) => $http->get(rawurlencode($accountId).'/transactions', $query),
            $accountId,
        );

        return TransactionPage::fromApi((array) $response->json());
    }

    public function summary(array $accountIds, DateRange $range): AnalyticsSummary
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post(self::SUMMARY, self::analyticsBody($accountIds, $range)));

        return AnalyticsSummary::fromApi((array) $response->json('data'), $range);
    }

    public function summaries(array $accountIds, DateRange $range): array
    {
        $summaries = [];

        foreach (array_chunk($accountIds, max(1, $this->concurrency)) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $id) => $this->configure($pool->as($id))->post(self::SUMMARY, self::analyticsBody([$id], $range)),
                $chunk,
            ));

            foreach ($chunk as $id) {
                $response = $responses[$id] ?? null;

                if ($response instanceof Response && $response->successful()) {
                    $summaries[$id] = AnalyticsSummary::fromApi((array) $response->json('data'), $range);

                    continue;
                }

                Log::warning('fansapi.summary_unavailable', [
                    'account' => $id,
                    'status' => $response instanceof Response ? $response->status() : 'no response',
                ]);
            }
        }

        return $summaries;
    }

    public function totalsByType(string $accountId, DateRange $range): array
    {
        $data = (array) $this->send(
            fn (PendingRequest $http) => $http->post(self::BY_TYPE, self::analyticsBody([$accountId], $range)),
            $accountId,
        )->json('data');

        $totals = [];
        foreach ($data as $type => $row) {
            if (is_array($row)) {
                $totals[(string) $type] = TypeTotals::fromApi($row);
            }
        }

        return $totals;
    }

    /**
     * @param  list<string>  $accountIds
     * @return array{account_ids: list<string>, start_date: string, end_date: string}
     */
    private static function analyticsBody(array $accountIds, DateRange $range): array
    {
        return ['account_ids' => $accountIds, 'start_date' => $range->from, 'end_date' => $range->to];
    }

    /** @param Closure(PendingRequest): Response $call */
    private function send(Closure $call, ?string $accountId = null): Response
    {
        try {
            $response = $call($this->configure(Http::baseUrl($this->baseUrl)));
        } catch (ConnectionException $e) {
            throw new TransientApiException('Could not reach fansapi: '.$e->getMessage(), previous: $e);
        }

        if ($response->successful()) {
            return $response;
        }

        throw $this->classify($response, $accountId);
    }

    private function configure(PendingRequest $request): PendingRequest
    {
        return $request
            ->baseUrl($this->baseUrl)
            ->withToken($this->key)
            ->withUserAgent(self::USER_AGENT)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout($this->timeoutSeconds);
    }

    private function classify(Response $response, ?string $accountId): FansApiException
    {
        $status = $response->status();
        $where = $accountId === null ? '' : " for account {$accountId}";

        return match (true) {
            $status === 429 => new RateLimitedException(max(1, (int) ($response->header('Retry-After') ?: 60))),
            $status === 402 => TeamBlockedException::outOfCredits(),
            $status === 401 && $accountId !== null && self::isSessionError($response) => new AccountUnauthenticatedException("Account {$accountId} needs re-authentication in fansapi"),
            $status === 401, $status === 403 => TeamBlockedException::keyRejected($status),
            $status === 408, $status >= 500 => new TransientApiException("fansapi returned HTTP {$status}{$where}"),
            default => new FansApiException("fansapi rejected the request with HTTP {$status}{$where}: ".self::detail($response)),
        };
    }

    /** Laravel's own bad-token answer is "Unauthenticated.", so only session wording marks one account. */
    private static function isSessionError(Response $response): bool
    {
        $body = strtolower($response->body());

        return str_contains($body, 'session') || str_contains($body, 'reauth');
    }

    private static function detail(Response $response): string
    {
        $message = $response->json('message');

        return Str::limit(is_string($message) ? $message : $response->body(), 200);
    }
}
```

The OnlyFans-specific error for an expired session was not observed live (all 96 accounts were authenticated). The rule above follows the documented Fanvue shape (`SESSION_EXPIRED:NEEDS_REAUTHENTICATION`, HTTP 401); the daily account refresh (Task 20) is the second line of defence because it reads `is_authenticated`.

**Step 5: Run the test**

```bash
./vendor/bin/sail test tests/Unit/FansApi/HttpFansApiTest.php
```

Expected: PASS (all cases).

**Step 6: Commit**

```bash
git add app/FansApi/FansApi.php app/FansApi/HttpFansApi.php tests/Unit/FansApi/HttpFansApiTest.php
git commit -m "feat: add fansapi HTTP client with typed failures and pooled free analytics"
```

---

### Task 14: Bind the client in the container

**Files:**
- Modify: `app/Providers/AppServiceProvider.php`
- Test: `tests/Unit/FansApi/FansApiBindingTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\FansApi\FansApi;
use App\FansApi\HttpFansApi;

it('resolves the HTTP client from the settings', function () {
    expect(app(FansApi::class))->toBeInstanceOf(HttpFansApi::class);
});

it('refuses to build the client without an API key', function () {
    config(['fansapi.key' => '']);
    app()->forgetInstance(FansApi::class);

    expect(fn () => app(FansApi::class))->toThrow(RuntimeException::class, 'FANSAPI_KEY is not set');
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/FansApi/FansApiBindingTest.php
```

Expected: FAIL — `Target [App\FansApi\FansApi] is not instantiable.`

**Step 3: Minimal implementation**

In `AppServiceProvider::register()` add (with `use App\FansApi\FansApi;`, `use App\FansApi\HttpFansApi;`, `use RuntimeException;`):

```php
        $this->app->singleton(FansApi::class, function (): FansApi {
            $key = (string) config('fansapi.key');

            if ($key === '') {
                throw new RuntimeException('FANSAPI_KEY is not set. Add it to .env.');
            }

            return new HttpFansApi(
                baseUrl: config()->string('fansapi.base_url'),
                key: $key,
                timeoutSeconds: config()->integer('fansapi.timeout_seconds'),
                pageSize: config()->integer('fansapi.page_size'),
                concurrency: config()->integer('fansapi.summary_concurrency'),
            );
        });
```

**Step 4: Run the test**

Expected: PASS (2 tests).

**Step 5: Commit**

```bash
git add app/Providers/AppServiceProvider.php tests/Unit/FansApi/FansApiBindingTest.php
git commit -m "feat: bind the fansapi client and fail fast without a key"
```

---

### Task 15: In-memory `FakeFansApi` for sync tests

The sync tests need an API that pages, fails and reports analytics like the real one. The fake is test code, so it gets its own small test.

**Files:**
- Create: `tests/Support/FakeFansApi.php`
- Test: `tests/Unit/Support/FakeFansApiTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Data\TransactionData;
use App\FansApi\Exceptions\TransientApiException;
use Carbon\CarbonImmutable;
use Tests\Support\FakeFansApi;

beforeEach(function () {
    $this->from = CarbonImmutable::parse('2026-12-01', 'UTC');
    $this->ids = fn (array $items) => array_map(fn (TransactionData $sale) => $sale->externalId, $items);
});

it('pages newest first with an inclusive timestamp cursor, like the live API', function () {
    $api = (new FakeFansApi())
        ->addSale('a', 'old', '2026-12-09 10:00')
        ->addSale('a', 'mid', '2026-12-10 10:00')
        ->addSale('a', 'new', '2026-12-11 10:00');

    $first = $api->transactions('a', $this->from, null);
    $second = $api->transactions('a', $this->from, $first->nextMarker);

    expect(($this->ids)($first->items))->toBe(['new', 'mid'])
        ->and($first->hasMore)->toBeTrue()
        ->and(($this->ids)($second->items))->toBe(['old'])
        ->and($second->hasMore)->toBeFalse()
        ->and($api->transactionRequests)->toBe(2);
});

it('returns nothing older than the start date', function () {
    $api = (new FakeFansApi())->addSale('a', 'old', '2026-11-30 23:59')->addSale('a', 'in', '2026-12-01 00:00');

    expect(($this->ids)($api->transactions('a', $this->from, null)->items))->toBe(['in']);
});

it('fails the chosen call and then recovers', function () {
    $api = (new FakeFansApi())
        ->addSale('a', 'x', '2026-12-11 10:00')
        ->failNextTransactions('a', new TransientApiException('502'), afterPages: 1);

    $api->transactions('a', $this->from, null);

    expect(fn () => $api->transactions('a', $this->from, null))->toThrow(TransientApiException::class)
        ->and($api->transactions('a', $this->from, null)->items)->toHaveCount(1);
});

it('computes its analytics from its own sales, reversals included', function () {
    $api = (new FakeFansApi())
        ->addSale('a', 'x', '2026-12-11 10:00', grossCents: 1000)
        ->addSale('a', 'y', '2026-12-11 11:00', grossCents: 500, status: 'undo')
        ->addSale('b', 'z', '2026-12-11 12:00', grossCents: 700, type: 'tip');
    $range = new DateRange('2026-12-01', '2026-12-31');

    $team = $api->summary(['a', 'b'], $range);
    $perAccount = $api->summaries(['a', 'b'], $range);

    expect([$team->succeeded, $team->refunded, $team->grossCents])->toBe([2, 1, 2200])
        ->and($perAccount['a']->grossCents)->toBe(1500)
        ->and($api->totalsByType('a', $range)['message']->sales)->toBe(2)
        ->and($api->analyticsRequests)->toBe(4);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/Support/FakeFansApiTest.php
```

Expected: FAIL — `Class "Tests\Support\FakeFansApi" not found`.

**Step 3: Minimal implementation**

`tests/Support/FakeFansApi.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionData;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\FansApi;
use Carbon\CarbonImmutable;

/**
 * In-memory fansapi. It pages like the live API (newest first, bounded by the start date,
 * inclusive timestamp cursor) and computes its analytics from the same sales, reversals included.
 */
final class FakeFansApi implements FansApi
{
    public int $pageSize = 2;

    public int $transactionRequests = 0;

    public int $analyticsRequests = 0;

    public ?FansApiException $analyticsFailure = null;

    /** @var list<AccountData> */
    private array $accounts = [];

    /** @var array<string, array<string, TransactionData>> */
    private array $sales = [];

    /** @var array<string, array{failure: FansApiException, after: int}> */
    private array $failures = [];

    public function addAccount(string $externalId, string $name = 'Model', bool $authenticated = true): self
    {
        $this->accounts[] = new AccountData($externalId, $name, $authenticated);

        return $this;
    }

    public function addSale(
        string $accountId,
        string $id,
        string $soldAtUtc,
        int $grossCents = 1000,
        string $type = 'message',
        string $status = 'done',
        string $currency = 'USD',
    ): self {
        $net = intdiv($grossCents * 4, 5);
        $this->sales[$accountId][$id] = new TransactionData(
            $id, $grossCents, $net, $grossCents - $net, 0, 0, $currency, $type, $status, CarbonImmutable::parse($soldAtUtc, 'UTC'),
        );

        return $this;
    }

    public function setStatus(string $accountId, string $id, string $status): self
    {
        $sale = $this->sales[$accountId][$id];
        $this->sales[$accountId][$id] = new TransactionData(
            $sale->externalId, $sale->grossCents, $sale->netCents, $sale->feeCents, $sale->vatCents,
            $sale->taxCents, $sale->currency, $sale->type, $status, $sale->soldAt,
        );

        return $this;
    }

    /** The account's next transaction call fails, after $afterPages calls succeed. */
    public function failNextTransactions(string $accountId, FansApiException $failure, int $afterPages = 0): self
    {
        $this->failures[$accountId] = ['failure' => $failure, 'after' => $afterPages];

        return $this;
    }

    public function accounts(): array
    {
        return $this->accounts;
    }

    public function transactions(string $accountId, CarbonImmutable $from, ?int $marker): TransactionPage
    {
        $this->transactionRequests++;
        $this->throwQueuedFailure($accountId);

        $rows = array_values(array_filter(
            $this->sales[$accountId] ?? [],
            fn (TransactionData $sale) => $sale->soldAt->gte($from)
                && ($marker === null || $sale->soldAt->getTimestamp() <= $marker),
        ));
        usort($rows, fn (TransactionData $a, TransactionData $b) => $b->soldAt <=> $a->soldAt);

        $next = $rows[$this->pageSize] ?? null;

        return new TransactionPage(array_slice($rows, 0, $this->pageSize), $next !== null, $next?->soldAt->getTimestamp(), 1);
    }

    public function summary(array $accountIds, DateRange $range): AnalyticsSummary
    {
        $this->analyticsRequests++;

        if ($this->analyticsFailure !== null) {
            throw $this->analyticsFailure;
        }

        return AnalyticsSummary::sum($range, array_map(fn (string $id) => $this->summaryFor($id, $range), $accountIds));
    }

    public function summaries(array $accountIds, DateRange $range): array
    {
        $this->analyticsRequests += count($accountIds);

        if ($this->analyticsFailure !== null) {
            return [];
        }

        $summaries = [];
        foreach ($accountIds as $id) {
            $summaries[$id] = $this->summaryFor($id, $range);
        }

        return $summaries;
    }

    public function totalsByType(string $accountId, DateRange $range): array
    {
        $this->analyticsRequests++;

        $totals = [];
        foreach ($this->inRange($accountId, $range) as $sale) {
            $current = $totals[$sale->type] ?? new TypeTotals(0, 0, 0);
            $totals[$sale->type] = new TypeTotals($current->sales + 1, $current->grossCents + $sale->grossCents, $current->netCents + $sale->netCents);
        }

        return $totals;
    }

    private function throwQueuedFailure(string $accountId): void
    {
        if (! isset($this->failures[$accountId])) {
            return;
        }

        if ($this->failures[$accountId]['after'] > 0) {
            $this->failures[$accountId]['after']--;

            return;
        }

        $failure = $this->failures[$accountId]['failure'];
        unset($this->failures[$accountId]);

        throw $failure;
    }

    private function summaryFor(string $accountId, DateRange $range): AnalyticsSummary
    {
        $sales = $this->inRange($accountId, $range);
        $count = fn (string $status) => count(array_filter($sales, fn (TransactionData $sale) => $sale->status === $status));

        return new AnalyticsSummary(
            $range,
            succeeded: $count('done'),
            refunded: $count('undo'),
            disputed: 0,
            grossCents: array_sum(array_map(fn (TransactionData $sale) => $sale->grossCents, $sales)),
            netCents: array_sum(array_map(fn (TransactionData $sale) => $sale->netCents, $sales)),
        );
    }

    /** @return list<TransactionData> */
    private function inRange(string $accountId, DateRange $range): array
    {
        return array_values(array_filter(
            $this->sales[$accountId] ?? [],
            fn (TransactionData $sale) => $sale->soldAt->gte($range->startsAt()) && $sale->soldAt->lt($range->endsBefore()),
        ));
    }
}
```

**Step 4: Run the test**

Expected: PASS (4 tests).

**Step 5: Commit**

```bash
git add tests/Support/FakeFansApi.php tests/Unit/Support/FakeFansApiTest.php
git commit -m "test: add in-memory fansapi that pages and reports like the live API"
```

---

## Phase F — Sync engine (U6)

### Task 16: Sync building blocks — pause switch, window resolver, row mapper, report cache

**Files:**
- Create: `app/Services/Sync/SyncPause.php`, `app/Services/Sync/SyncWindowResolver.php`, `app/Services/Sync/SaleRowMapper.php`, `app/Services/Reports/ReportCache.php`
- Test: `tests/Unit/Sync/SyncPauseTest.php`, `tests/Unit/Sync/SyncWindowResolverTest.php`, `tests/Unit/Sync/SaleRowMapperTest.php`, `tests/Unit/Reports/ReportCacheTest.php`

**Step 1: Write the failing tests**

`tests/Unit/Sync/SyncPauseTest.php`:

```php
<?php

declare(strict_types=1);

use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

it('pauses all syncing for the configured time and resumes on request', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $pause = app(SyncPause::class);

    expect($pause->isPaused())->toBeFalse();

    $pause->pause();
    expect($pause->isPaused())->toBeTrue()
        ->and($pause->pausedUntil()?->toIso8601String())->toBe('2026-12-11T16:00:00+00:00');

    $this->travel(61)->minutes();
    expect($pause->isPaused())->toBeFalse();

    $pause->pause();
    $pause->resume();
    expect($pause->isPaused())->toBeFalse();
});
```

`tests/Unit/Sync/SyncWindowResolverTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\SyncKind;
use App\Models\Account;
use App\Services\Sync\SyncWindowResolver;
use Carbon\CarbonImmutable;

beforeEach(function () {
    // The window for this "now" starts at 2026-11-12 05:00 New York = 10:00 UTC.
    $this->now = CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC');
    $this->startFor = fn (array $attributes, SyncKind $kind) => app(SyncWindowResolver::class)
        ->startFor(Account::factory()->make($attributes), $kind, $this->now)
        ->toIso8601String();
});

it('starts a backfill and a reconcile at the window start', function (SyncKind $kind) {
    expect(($this->startFor)(['watermark' => '2026-12-11 14:00:00+00'], $kind))->toBe('2026-11-12T10:00:00+00:00');
})->with([SyncKind::Backfill, SyncKind::Reconcile]);

it('starts an incremental run at the watermark minus the overlap', function () {
    expect(($this->startFor)(['watermark' => '2026-12-11 14:00:00+00'], SyncKind::Incremental))->toBe('2026-12-11T12:00:00+00:00');
});

it('never starts before the window, however old the watermark', function () {
    expect(($this->startFor)(['watermark' => '2026-10-01 00:00:00+00'], SyncKind::Incremental))->toBe('2026-11-12T10:00:00+00:00');
});

it('starts at the window when there is no watermark yet', function () {
    expect(($this->startFor)([], SyncKind::Incremental))->toBe('2026-11-12T10:00:00+00:00');
});

it('keeps the earlier start of a walk that is being resumed', function () {
    $resumed = ['watermark' => '2026-12-11 14:00:00+00', 'walk_from' => '2026-11-12 10:00:00+00', 'walk_marker' => 1796000000];

    expect(($this->startFor)($resumed, SyncKind::Incremental))->toBe('2026-11-12T10:00:00+00:00');
});
```

`tests/Unit/Sync/SaleRowMapperTest.php`:

```php
<?php

declare(strict_types=1);

use App\FansApi\Data\TransactionData;
use App\FansApi\Data\TransactionPage;
use App\Models\Account;
use App\Services\Sync\SaleRowMapper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Tests\Support\Fixture;

it('turns a transaction into a sale row with its shift slot and category', function () {
    $account = Account::factory()->make(['id' => 7]);
    $transaction = TransactionPage::fromApi(Fixture::json('transactions-page'))->items[0];

    expect(app(SaleRowMapper::class)->rows($account, [$transaction]))->toBe([[
        'account_id' => 7,
        'external_id' => '00000000000000000000000000000001',
        'gross_cents' => 3000,
        'net_cents' => 2400,
        'fee_cents' => 600,
        'vat_cents' => 633,
        'tax_cents' => 0,
        'currency' => 'USD',
        'type' => 'message',
        'category' => 'ppv_messages',
        'status' => 'loading',
        'sold_at' => '2026-12-11 09:01:41+00:00',
        'shift_date' => '2026-12-10',
        'shift' => 3,
    ]]);
});

it('keeps a sale with an unknown status and logs that status once', function () {
    Log::spy();
    $sale = new TransactionData('x', 100, 80, 20, 0, 0, 'USD', 'tip', 'pending_review', CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));

    $rows = app(SaleRowMapper::class)->rows(Account::factory()->make(['id' => 7]), [$sale, $sale]);

    expect($rows)->toHaveCount(2);
    Log::shouldHaveReceived('warning')->once()->with('fansapi.unknown_status', ['status' => 'pending_review']);
});
```

`tests/Unit/Reports/ReportCacheTest.php`:

```php
<?php

declare(strict_types=1);

use App\Services\Reports\ReportCache;

it('serves the cached report until it is cleared', function () {
    $cache = app(ReportCache::class);

    expect($cache->remember(fn () => 'first'))->toBe('first')
        ->and($cache->remember(fn () => 'second'))->toBe('first');

    $cache->forget();

    expect($cache->remember(fn () => 'third'))->toBe('third');
});
```

**Step 2: Run them to see them fail**

```bash
./vendor/bin/sail test tests/Unit/Sync tests/Unit/Reports
```

Expected: FAIL — `Target class [App\Services\Sync\SyncPause] does not exist` (and similar for the others).

**Step 3: Minimal implementation**

`app/Services/Sync/SyncPause.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;

/** The out-of-credits switch (R13). It expires on its own, and the next failure sets it again. */
final class SyncPause
{
    private const KEY = 'sync:paused-until';

    public function __construct(private readonly Cache $cache) {}

    public function pause(): void
    {
        $until = now()->addMinutes(config()->integer('fansapi.pause_minutes'));

        $this->cache->put(self::KEY, $until->toIso8601String(), $until);
    }

    public function pausedUntil(): ?CarbonImmutable
    {
        $value = $this->cache->get(self::KEY);
        $until = is_string($value) ? CarbonImmutable::parse($value) : null;

        return $until?->isFuture() ? $until : null;
    }

    public function isPaused(): bool
    {
        return $this->pausedUntil() !== null;
    }

    public function resume(): void
    {
        $this->cache->forget(self::KEY);
    }
}
```

`app/Services/Sync/SyncWindowResolver.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\ShiftClock;
use App\Enums\SyncKind;
use App\Models\Account;
use Carbon\CarbonImmutable;

/** Where a walk starts (KTD1): one rule for backfill, incremental and reconcile. */
final class SyncWindowResolver
{
    public function __construct(private readonly ShiftClock $clock) {}

    public function startFor(Account $account, SyncKind $kind, CarbonImmutable $now): CarbonImmutable
    {
        $windowStart = $this->clock->window($now, config()->integer('fansapi.report_days'))->startsAt;

        $wanted = $kind === SyncKind::Incremental && $account->watermark !== null
            ? $windowStart->max($account->watermark->subMinutes(config()->integer('fansapi.overlap_minutes')))
            : $windowStart;

        // Resuming an interrupted walk: never start later than that walk did.
        return $account->walk_from !== null && $account->walk_from->lt($wanted) ? $account->walk_from : $wanted;
    }
}
```

`app/Services/Sync/SaleRowMapper.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\SaleCategory;
use App\Domain\ShiftClock;
use App\FansApi\Data\TransactionData;
use App\Models\Account;
use App\Models\Sale;
use Illuminate\Support\Facades\Log;

/** Turns API transactions into rows for the sales table, assigning shift and category once (KTD5). */
final class SaleRowMapper
{
    /** @var array<string, true> */
    private array $reportedStatuses = [];

    public function __construct(private readonly ShiftClock $clock) {}

    /**
     * @param  list<TransactionData>  $transactions
     * @return list<array<string, int|string>>
     */
    public function rows(Account $account, array $transactions): array
    {
        return array_map(function (TransactionData $sale) use ($account): array {
            $this->reportUnknownStatus($sale->status);
            $slot = $this->clock->slotFor($sale->soldAt);

            return [
                'account_id' => $account->id,
                'external_id' => $sale->externalId,
                'gross_cents' => $sale->grossCents,
                'net_cents' => $sale->netCents,
                'fee_cents' => $sale->feeCents,
                'vat_cents' => $sale->vatCents,
                'tax_cents' => $sale->taxCents,
                'currency' => $sale->currency,
                'type' => $sale->type,
                'category' => SaleCategory::fromApiType($sale->type)->value,
                'status' => $sale->status,
                'sold_at' => $sale->soldAt->utc()->format('Y-m-d H:i:sP'),
                'shift_date' => $slot->date,
                'shift' => $slot->shift->value,
            ];
        }, $transactions);
    }

    /** An unknown status still counts as a sale (R15); log it once so it can be reviewed. */
    private function reportUnknownStatus(string $status): void
    {
        if (in_array($status, Sale::KNOWN_STATUSES, true) || isset($this->reportedStatuses[$status])) {
            return;
        }

        $this->reportedStatuses[$status] = true;
        Log::warning('fansapi.unknown_status', ['status' => $status]);
    }
}
```

`app/Services/Reports/ReportCache.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;

/** The one cache entry the report endpoint reads (KTD9). A successful sync clears it. */
final class ReportCache
{
    private const KEY = 'report:shift';

    private const TTL_SECONDS = 60;

    public function __construct(private readonly Cache $cache) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public function remember(Closure $build): mixed
    {
        return $this->cache->remember(self::KEY, self::TTL_SECONDS, $build);
    }

    public function forget(): void
    {
        $this->cache->forget(self::KEY);
    }
}
```

**Step 4: Run the tests**

```bash
./vendor/bin/sail test tests/Unit/Sync tests/Unit/Reports
```

Expected: PASS.

**Step 5: Commit**

```bash
git add app/Services tests/Unit/Sync tests/Unit/Reports
git commit -m "feat: add sync pause, window resolver, sale row mapper and report cache"
```

---

### Task 17: AccountSyncService — walk, resume and markers

Start with the interrupted-backfill case: it is the behaviour most likely to be wrong (design plan, U6 execution note).

**Files:**
- Create: `app/Services/Sync/AccountSyncService.php`
- Test: `tests/Feature/Sync/AccountSyncServiceTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\TransientApiException;
use App\Models\Account;
use App\Models\Sale;
use App\Services\Reports\ReportCache;
use App\Services\Sync\AccountSyncService;
use Carbon\CarbonImmutable;
use Tests\Support\FakeFansApi;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC')); // 10:00 New York
    $this->api = fakeFansApi(); // page size 2
    $this->account = Account::factory()->create(['external_id' => 'acct_a']);
    $this->sync = fn (SyncKind $kind = SyncKind::Incremental, ?AnalyticsSummary $snapshot = null) => app(AccountSyncService::class)->sync($this->account->id, $kind, $snapshot);
    $this->snapshot = new AnalyticsSummary(new DateRange('2026-11-12', '2027-01-10'), 6, 0, 0, 21000, 16800);
});

/** Six sales, three pages of two, the newest at 14:00 UTC. Gross 1000..6000 cents, 21000 in all. */
function sixSalesOnThreePages(FakeFansApi $api): void
{
    $times = ['2026-12-11 14:00', '2026-12-11 10:00', '2026-12-11 05:00', '2026-12-10 19:00', '2026-12-10 09:00', '2026-12-09 21:00'];
    foreach ($times as $i => $soldAt) {
        $api->addSale('acct_a', "tx{$i}", $soldAt, grossCents: 1000 * ($i + 1));
    }
}

it('resumes an interrupted backfill at the failed page and ends with the same totals', function () {
    sixSalesOnThreePages($this->api);
    $this->api->failNextTransactions('acct_a', new TransientApiException('fansapi returned HTTP 502'), afterPages: 1);

    expect(fn () => ($this->sync)())->toThrow(TransientApiException::class);

    $account = $this->account->fresh();
    expect(Sale::count())->toBe(2)
        ->and($account->walk_marker)->not->toBeNull()
        ->and($account->watermark)->toBeNull()
        ->and($account->backfilled_at)->toBeNull();

    ($this->sync)();

    expect(Sale::count())->toBe(6)
        ->and((int) Sale::sum('gross_cents'))->toBe(21000)
        ->and($this->api->transactionRequests)->toBe(4) // page 1, failed page 2, then pages 2 and 3
        ->and($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00');
});

it('backfills every page, then advances the watermark and marks the backfill done', function () {
    sixSalesOnThreePages($this->api);

    $run = ($this->sync)();

    $account = $this->account->fresh();
    expect(Sale::count())->toBe(6)
        ->and((int) Sale::sum('gross_cents'))->toBe(21000)
        ->and($this->api->transactionRequests)->toBe(3)
        ->and($account->watermark?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00')
        ->and([$account->walk_from, $account->walk_marker])->toBe([null, null])
        ->and($account->backfilled_at)->not->toBeNull()
        ->and($run?->kind)->toBe(SyncKind::Backfill)
        ->and($run?->outcome)->toBe(RunOutcome::Succeeded)
        ->and([$run?->requests, $run?->credits_used, $run?->rows_upserted])->toBe([3, 3, 6]);
});

it('is repeatable: a second run stores nothing new and pays for one page', function () {
    sixSalesOnThreePages($this->api);

    ($this->sync)();
    ($this->sync)();

    expect(Sale::count())->toBe(6)
        ->and((int) Sale::sum('gross_cents'))->toBe(21000)
        ->and($this->api->transactionRequests)->toBe(4);
});

it('never moves the watermark on a failed run', function () {
    $this->account->update(['backfilled_at' => now()->subDay(), 'watermark' => '2026-12-11 08:00:00+00']);
    $this->api->addSale('acct_a', 'late', '2026-12-11 14:00');
    $this->api->failNextTransactions('acct_a', new TransientApiException('timeout'));

    expect(fn () => ($this->sync)())->toThrow(TransientApiException::class)
        ->and($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T08:00:00+00:00');
});

it('catches up after hours of downtime from the old watermark minus the overlap', function () {
    $this->account->update(['backfilled_at' => now()->subDays(2), 'watermark' => '2026-12-11 08:00:00+00']);
    foreach (['2026-12-11 07:00', '2026-12-11 09:00', '2026-12-11 11:30', '2026-12-11 14:45'] as $i => $soldAt) {
        $this->api->addSale('acct_a', "gap{$i}", $soldAt);
    }

    ($this->sync)();

    expect(Sale::query()->orderBy('external_id')->pluck('external_id')->all())->toBe(['gap0', 'gap1', 'gap2', 'gap3'])
        ->and($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T14:45:00+00:00');
});

it('updates a stored sale whose status changed and clears the report cache', function () {
    $this->account->update(['backfilled_at' => now()->subDay(), 'watermark' => '2026-12-11 14:00:00+00']);
    $this->api->addSale('acct_a', 'tx', '2026-12-11 13:00', status: 'loading');
    ($this->sync)();
    $this->api->setStatus('acct_a', 'tx', 'undo');
    app(ReportCache::class)->remember(fn () => 'stale report');

    ($this->sync)();

    expect(Sale::count())->toBe(1)
        ->and(Sale::sole()->status)->toBe('undo')
        ->and(app(ReportCache::class)->remember(fn () => 'fresh report'))->toBe('fresh report');
});

it('leaves the watermark alone when an incremental run finds nothing', function () {
    $this->account->update(['backfilled_at' => now()->subDay(), 'watermark' => '2026-12-11 08:00:00+00']);

    ($this->sync)();

    expect($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T08:00:00+00:00')
        ->and($this->api->transactionRequests)->toBe(1);
});

it('stops with an error instead of looping when the page cursor does not move', function () {
    foreach (['a', 'b', 'c'] as $id) {
        $this->api->addSale('acct_a', $id, '2026-12-11 14:00:00');
    }

    expect(fn () => ($this->sync)())->toThrow(FansApiException::class, 'Pagination stalled')
        ->and($this->api->transactionRequests)->toBe(2);
});

it('commits the analytics snapshot when a fresh walk succeeds', function () {
    $this->api->addSale('acct_a', 'tx', '2026-12-11 13:00');

    ($this->sync)(SyncKind::Incremental, $this->snapshot);

    expect($this->account->fresh()->analytics_snapshot)->toBe($this->snapshot->toArray());
});

it('does not commit the snapshot when the run resumed an interrupted walk', function () {
    sixSalesOnThreePages($this->api);
    $this->api->failNextTransactions('acct_a', new TransientApiException('502'), afterPages: 1);
    rescue(fn () => ($this->sync)(), report: false);

    ($this->sync)(SyncKind::Incremental, $this->snapshot);

    expect($this->account->fresh()->analytics_snapshot)->toBeNull();
});

it('returns nothing for an account that no longer exists', function () {
    expect(app(AccountSyncService::class)->sync(999_999, SyncKind::Incremental))->toBeNull();
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Sync/AccountSyncServiceTest.php
```

Expected: FAIL — `Target class [App\Services\Sync\AccountSyncService] does not exist`.

**Step 3: Minimal implementation**

`app/Services/Sync/AccountSyncService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\FansApi;
use App\Models\Account;
use App\Models\SyncRun;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use App\Repositories\SyncRunRepository;
use App\Services\Reports\ReportCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Syncs one account (KTD1–KTD4): walks pages newest first down to the start instant, and saves
 * every page together with the walk position in one transaction, so a retry resumes at the failed page.
 */
final class AccountSyncService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SaleRepository $sales,
        private readonly SyncRunRepository $runs,
        private readonly SyncWindowResolver $windows,
        private readonly SaleRowMapper $mapper,
        private readonly ReportCache $reportCache,
    ) {}

    /** @throws FansApiException */
    public function sync(int $accountId, SyncKind $kind, ?AnalyticsSummary $snapshot = null): ?SyncRun
    {
        $account = $this->accounts->find($accountId);
        if ($account === null) {
            return null;
        }

        $kind = $account->backfilled_at === null ? SyncKind::Backfill : $kind;
        $run = $this->runs->start($account, $kind);

        // A resumed walk fetched its newest page before this snapshot was taken, so it cannot vouch for it.
        $commit = $account->walk_from === null ? $snapshot : null;

        $this->walk($account, $this->windows->startFor($account, $kind, now()), $run, $commit);

        $this->reportCache->forget();

        return $this->runs->finish($run, RunOutcome::Succeeded);
    }

    private function walk(Account $account, CarbonImmutable $from, SyncRun $run, ?AnalyticsSummary $snapshot): void
    {
        $marker = $account->walk_marker;

        do {
            $page = $this->api->transactions($account->external_id, $from, $marker);

            if ($page->hasMore && $page->nextMarker === $marker) {
                throw new FansApiException("Pagination stalled for account {$account->external_id} at marker {$marker}");
            }

            DB::transaction(fn () => $this->savePage($account, $from, $page, $run, $snapshot));

            $marker = $page->nextMarker;
        } while ($page->hasMore);
    }

    private function savePage(Account $account, CarbonImmutable $from, TransactionPage $page, SyncRun $run, ?AnalyticsSummary $snapshot): void
    {
        $rows = $this->sales->upsert($this->mapper->rows($account, $page->items));
        $this->runs->recordRequests($run, requests: 1, credits: $page->creditsUsed, rows: $rows);
        $this->accounts->saveWalkProgress($account, $from, $page->hasMore ? $page->nextMarker : null, $page->newestSoldAt());

        if (! $page->hasMore) {
            $this->accounts->completeWalk($account, now(), $snapshot);
        }
    }
}
```

**Step 4: Run the test**

```bash
./vendor/bin/sail test tests/Feature/Sync/AccountSyncServiceTest.php
```

Expected: PASS (11 tests).

**Step 5: Commit**

```bash
git add app/Services/Sync/AccountSyncService.php tests/Feature/Sync/AccountSyncServiceTest.php
git commit -m "feat: sync one account page by page with resumable walks and a forward-only watermark"
```

---

### Task 18: AccountSyncService — failures that retrying cannot fix

**Files:**
- Modify: `app/Services/Sync/AccountSyncService.php`
- Test: `tests/Feature/Sync/AccountSyncFailureTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Exceptions\AccountUnauthenticatedException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Models\Account;
use App\Models\SyncRun;
use App\Services\Sync\AccountSyncService;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->api = fakeFansApi();
    $this->account = Account::factory()->backfilled()->create(['external_id' => 'acct_a', 'watermark' => '2026-12-11 08:00:00+00']);
    $this->sync = fn (?Account $account = null) => app(AccountSyncService::class)->sync(($account ?? $this->account)->id, SyncKind::Incremental);
    foreach (['2026-12-11 14:00', '2026-12-11 13:00', '2026-12-11 12:00'] as $i => $soldAt) {
        $this->api->addSale('acct_a', "tx{$i}", $soldAt);
    }
});

it('records a rate-limited run and keeps the walk position for the retry', function () {
    $this->api->failNextTransactions('acct_a', new RateLimitedException(30), afterPages: 1);

    expect(fn () => ($this->sync)())->toThrow(RateLimitedException::class);

    $account = $this->account->fresh();
    expect(SyncRun::sole()->outcome)->toBe(RunOutcome::RateLimited)
        ->and($account->walk_marker)->not->toBeNull()
        ->and($account->last_error)->toBeNull();
});

it('pauses all syncing when credits run out; later runs skip without a request', function () {
    $this->api->failNextTransactions('acct_a', TeamBlockedException::outOfCredits());

    expect(fn () => ($this->sync)())->toThrow(TeamBlockedException::class)
        ->and(app(SyncPause::class)->isPaused())->toBeTrue();

    $run = ($this->sync)(Account::factory()->backfilled()->create());

    expect($run?->outcome)->toBe(RunOutcome::Skipped)
        ->and($this->api->transactionRequests)->toBe(1);
});

it('marks an account that lost its session and skips it until it is authenticated again', function () {
    $this->api->failNextTransactions('acct_a', new AccountUnauthenticatedException('Account acct_a needs re-authentication in fansapi'));

    expect(fn () => ($this->sync)())->toThrow(AccountUnauthenticatedException::class);

    $account = $this->account->fresh();
    expect($account->is_authenticated)->toBeFalse()
        ->and($account->last_error)->toContain('re-authentication')
        ->and(($this->sync)()?->outcome)->toBe(RunOutcome::Skipped)
        ->and($this->api->transactionRequests)->toBe(1);
});

it('records a transient failure on the run and the account', function () {
    $this->api->failNextTransactions('acct_a', new TransientApiException('fansapi returned HTTP 502 for account acct_a'));

    expect(fn () => ($this->sync)())->toThrow(TransientApiException::class);

    expect(SyncRun::sole()->outcome)->toBe(RunOutcome::Failed)
        ->and(SyncRun::sole()->error)->toBe('fansapi returned HTTP 502 for account acct_a')
        ->and($this->account->fresh()->last_error)->toBe('fansapi returned HTTP 502 for account acct_a');
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Sync/AccountSyncFailureTest.php
```

Expected: FAIL — e.g. `Failed asserting that RunOutcome::Running is identical to RunOutcome::RateLimited` and the pause assertions.

**Step 3: Implementation**

In `AccountSyncService`, add the pause to the constructor and the imports:

```php
use App\FansApi\Exceptions\AccountUnauthenticatedException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
```

```php
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SaleRepository $sales,
        private readonly SyncRunRepository $runs,
        private readonly SyncWindowResolver $windows,
        private readonly SaleRowMapper $mapper,
        private readonly ReportCache $reportCache,
        private readonly SyncPause $pause,
    ) {}
```

Replace `sync()` and add `recordFailure()`:

```php
    /** @throws FansApiException */
    public function sync(int $accountId, SyncKind $kind, ?AnalyticsSummary $snapshot = null): ?SyncRun
    {
        $account = $this->accounts->find($accountId);
        if ($account === null) {
            return null;
        }

        $kind = $account->backfilled_at === null ? SyncKind::Backfill : $kind;
        $run = $this->runs->start($account, $kind);

        if ($this->pause->isPaused() || ! $account->is_authenticated) {
            return $this->runs->finish($run, RunOutcome::Skipped);
        }

        // A resumed walk fetched its newest page before this snapshot was taken, so it cannot vouch for it.
        $commit = $account->walk_from === null ? $snapshot : null;

        try {
            $this->walk($account, $this->windows->startFor($account, $kind, now()), $run, $commit);
        } catch (FansApiException $e) {
            $this->recordFailure($account, $run, $e);

            throw $e;
        }

        $this->reportCache->forget();

        return $this->runs->finish($run, RunOutcome::Succeeded);
    }

    /** Domain consequences live here; the job decides whether the queue retries (KTD7). */
    private function recordFailure(Account $account, SyncRun $run, FansApiException $e): void
    {
        if ($e instanceof RateLimitedException) {
            $this->runs->finish($run, RunOutcome::RateLimited, $e->getMessage());

            return;
        }

        if ($e instanceof TeamBlockedException) {
            $this->pause->pause();
        } elseif ($e instanceof AccountUnauthenticatedException) {
            $this->accounts->markUnauthenticated($account, $e->getMessage());
        } else {
            $this->accounts->recordError($account, $e->getMessage());
        }

        $this->runs->finish($run, RunOutcome::Failed, $e->getMessage());
    }
```

**Step 4: Run both sync test files**

```bash
./vendor/bin/sail test tests/Feature/Sync
```

Expected: PASS.

**Step 5: Commit**

```bash
git add app/Services/Sync/AccountSyncService.php tests/Feature/Sync/AccountSyncFailureTest.php
git commit -m "feat: pause on exhausted credits, skip unauthenticated accounts and record sync failures"
```

---

### Task 19: `SyncAccountSalesJob` — one queued job per account

**Files:**
- Create: `app/Jobs/SyncAccountSalesJob.php`
- Test: `tests/Feature/Sync/SyncAccountSalesJobTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Enums\SyncKind;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Jobs\SyncAccountSalesJob;
use App\Models\Account;
use App\Models\Sale;
use App\Services\Sync\AccountSyncService;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->api = fakeFansApi();
    $this->account = Account::factory()->create(['external_id' => 'acct_a']);
    $this->job = (new SyncAccountSalesJob($this->account->id, SyncKind::Incremental))->withFakeQueueInteractions();
    $this->handle = fn () => $this->job->handle(app(AccountSyncService::class));
});

it('syncs the account', function () {
    $this->api->addSale('acct_a', 'tx', now()->subHour()->toDateTimeString());

    ($this->handle)();

    expect(Sale::count())->toBe(1);
    $this->job->assertNotFailed();
});

it('waits out a rate limit without counting a failure', function () {
    $this->api->failNextTransactions('acct_a', new RateLimitedException(30));

    ($this->handle)();

    $this->job->assertReleased(delay: 30);
});

it('fails at once when retrying cannot help', function () {
    $this->api->failNextTransactions('acct_a', TeamBlockedException::outOfCredits());

    ($this->handle)();

    $this->job->assertFailed();
});

it('rethrows transient errors so the queue retries them with growing delays', function () {
    $this->api->failNextTransactions('acct_a', new TransientApiException('fansapi returned HTTP 502'));

    expect($this->handle)->toThrow(TransientApiException::class)
        ->and([$this->job->tries, $this->job->maxExceptions, $this->job->backoff()])->toBe([0, 3, [10, 60, 300]]);
});

it('keeps one job per account in the queue at a time', function () {
    Queue::fake();

    SyncAccountSalesJob::dispatch(1, SyncKind::Incremental);
    SyncAccountSalesJob::dispatch(1, SyncKind::Reconcile);
    SyncAccountSalesJob::dispatch(2, SyncKind::Incremental);

    Queue::assertPushed(SyncAccountSalesJob::class, 2);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Sync/SyncAccountSalesJobTest.php
```

Expected: FAIL — `Class "App\Jobs\SyncAccountSalesJob" not found`.

**Step 3: Minimal implementation**

`app/Jobs/SyncAccountSalesJob.php`:

```php
<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Services\Sync\AccountSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queue wrapper around AccountSyncService. It only decides what the queue does with each failure:
 * wait out a rate limit, retry a transient error up to three times, give up on anything else.
 */
final class SyncAccountSalesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Unlimited attempts, because rate-limit releases count as attempts; maxExceptions bounds real failures. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 300;

    /** Safety expiry for the unique lock if a worker dies mid-job. */
    public int $uniqueFor = 3600;

    public function __construct(
        public int $accountId,
        public SyncKind $kind,
        public ?AnalyticsSummary $snapshot = null,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return array_map('intval', (array) config('fansapi.retry_backoff_seconds'));
    }

    public function retryUntil(): CarbonImmutable
    {
        return now()->addHours(2);
    }

    public function handle(AccountSyncService $sync): void
    {
        try {
            $sync->sync($this->accountId, $this->kind, $this->snapshot);
        } catch (RateLimitedException $e) {
            $this->release($e->retryAfterSeconds);
        } catch (TransientApiException $e) {
            throw $e;
        } catch (FansApiException $e) {
            $this->fail($e);
        }
    }
}
```

**Step 4: Run the test**

Expected: PASS (5 tests).

**Step 5: Commit**

```bash
git add app/Jobs/SyncAccountSalesJob.php tests/Feature/Sync/SyncAccountSalesJobTest.php
git commit -m "feat: queue one unique sync job per account with rate-limit releases and bounded retries"
```

---

### Task 20: AccountDirectoryService — daily account refresh

**Files:**
- Create: `app/Services/Sync/AccountDirectoryService.php`
- Test: `tests/Feature/Sync/AccountDirectoryServiceTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\FansApi\Exceptions\FansApiException;
use App\Models\Account;
use App\Services\Sync\AccountDirectoryService;

it('stores the connected accounts', function () {
    fakeFansApi()->addAccount('acct_a', 'Ava')->addAccount('acct_b', 'Bea', authenticated: false);

    expect(app(AccountDirectoryService::class)->refresh())->toBe(2)
        ->and(Account::query()->orderBy('external_id')->pluck('is_authenticated', 'external_id')->all())
        ->toBe(['acct_a' => true, 'acct_b' => false]);
});

it('narrows the scope to the allow-list', function () {
    config(['fansapi.accounts' => ['acct_b']]);
    fakeFansApi()->addAccount('acct_a', 'Ava')->addAccount('acct_b', 'Bea');

    app(AccountDirectoryService::class)->refresh();

    expect(Account::query()->where('in_scope', true)->pluck('external_id')->all())->toBe(['acct_b']);
});

it('keeps the current list when the API returns no accounts', function () {
    Account::factory()->create(['external_id' => 'acct_a']);
    fakeFansApi();

    expect(fn () => app(AccountDirectoryService::class)->refresh())->toThrow(FansApiException::class, 'no accounts')
        ->and(Account::sole()->in_scope)->toBeTrue();
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Sync/AccountDirectoryServiceTest.php
```

Expected: FAIL — `Target class [App\Services\Sync\AccountDirectoryService] does not exist`.

**Step 3: Minimal implementation**

`app/Services/Sync/AccountDirectoryService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\FansApi\Exceptions\FansApiException;
use App\FansApi\FansApi;
use App\Repositories\AccountRepository;

/** Mirrors fansapi's account list once a day (KTD8): names, authentication and scope. */
final class AccountDirectoryService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
    ) {}

    /** @return int accounts returned by the API */
    public function refresh(): int
    {
        $remote = $this->api->accounts();

        // An empty answer is far more likely a glitch than every model leaving; never empty the scope on it.
        if ($remote === []) {
            throw new FansApiException('fansapi returned no accounts; keeping the current list');
        }

        $this->accounts->syncDirectory($remote, array_values(array_map('strval', (array) config('fansapi.accounts'))));

        return count($remote);
    }
}
```

**Step 4: Run the test**

Expected: PASS (3 tests).

**Step 5: Commit**

```bash
git add app/Services/Sync/AccountDirectoryService.php tests/Feature/Sync/AccountDirectoryServiceTest.php
git commit -m "feat: refresh connected accounts and apply the allow-list"
```

---

### Task 21: ChangeDetectionService — pay only for accounts that changed

**Files:**
- Create: `app/Services/Sync/SyncRequest.php`, `app/Services/Sync/ChangeDetectionService.php`
- Test: `tests/Feature/Sync/ChangeDetectionServiceTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Models\Account;
use App\Models\SyncRun;
use App\Services\Sync\AccountSyncService;
use App\Services\Sync\ChangeDetectionService;
use App\Services\Sync\SyncPause;
use App\Services\Sync\SyncRequest;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->api = fakeFansApi();
    foreach (['acct_a', 'acct_b', 'acct_c'] as $id) {
        Account::factory()->create(['external_id' => $id]);
        $this->api->addSale($id, "{$id}-1", '2026-12-10 12:00');
    }
    $this->detect = fn () => app(ChangeDetectionService::class)->detect(now());
    // One full cycle, with every queued sync run inline and succeeding.
    $this->cycle = function (): void {
        foreach (($this->detect)() as $request) {
            app(AccountSyncService::class)->sync($request->accountId, $request->kind, $request->snapshot);
        }
    };
    $this->kinds = fn (array $requests) => collect($requests)
        ->mapWithKeys(fn (SyncRequest $request) => [Account::findOrFail($request->accountId)->external_id => $request->kind])
        ->all();
});

it('backfills accounts that have never been synced', function () {
    expect(($this->kinds)(($this->detect)()))
        ->toBe(['acct_a' => SyncKind::Backfill, 'acct_b' => SyncKind::Backfill, 'acct_c' => SyncKind::Backfill]);
});

it('spends one free request and no paid one when nothing changed', function () {
    ($this->cycle)();
    [$paid, $free] = [$this->api->transactionRequests, $this->api->analyticsRequests];

    expect(($this->detect)())->toBe([])
        ->and($this->api->transactionRequests)->toBe($paid)
        ->and($this->api->analyticsRequests)->toBe($free + 1);
});

it('queues only the account that sold', function () {
    ($this->cycle)();
    $this->api->addSale('acct_b', 'acct_b-2', '2026-12-11 14:50');

    expect(($this->kinds)(($this->detect)()))->toBe(['acct_b' => SyncKind::Incremental]);
});

it('reconciles an account whose refunds changed', function () {
    ($this->cycle)();
    $this->api->setStatus('acct_c', 'acct_c-1', 'undo');

    expect(($this->kinds)(($this->detect)()))->toBe(['acct_c' => SyncKind::Reconcile]);
});

it('detects the same change again until a sync commits it', function () {
    ($this->cycle)();
    $this->api->addSale('acct_a', 'acct_a-2', '2026-12-11 14:50');

    ($this->detect)(); // its job fails, so no snapshot is committed

    expect(($this->kinds)(($this->detect)()))->toBe(['acct_a' => SyncKind::Incremental]);
});

it('syncs every account once a day, when the analytics range moves', function () {
    ($this->cycle)();
    $this->travel(1)->days();

    expect(($this->kinds)(($this->detect)()))
        ->toBe(['acct_a' => SyncKind::Incremental, 'acct_b' => SyncKind::Incremental, 'acct_c' => SyncKind::Incremental]);
});

it('falls back to a normal sync for every account when the analytics are unavailable', function () {
    ($this->cycle)();
    $this->api->analyticsFailure = new TransientApiException('fansapi returned HTTP 503');

    $requests = ($this->detect)();

    expect(($this->kinds)($requests))
        ->toBe(['acct_a' => SyncKind::Incremental, 'acct_b' => SyncKind::Incremental, 'acct_c' => SyncKind::Incremental])
        ->and($requests[0]->snapshot)->toBeNull();
});

it('pauses syncing when the team is blocked', function () {
    $this->api->analyticsFailure = TeamBlockedException::outOfCredits();

    expect(($this->detect)())->toBe([])
        ->and(app(SyncPause::class)->isPaused())->toBeTrue();
});

it('does nothing while syncing is paused', function () {
    app(SyncPause::class)->pause();

    expect(($this->detect)())->toBe([])
        ->and($this->api->analyticsRequests)->toBe(0);
});

it('records each detection run with the free requests it made', function () {
    ($this->detect)();

    $run = SyncRun::sole();
    expect($run->kind)->toBe(SyncKind::Detect)
        ->and($run->outcome)->toBe(RunOutcome::Succeeded)
        ->and([$run->requests, $run->credits_used])->toBe([4, 0]); // one team call, three per-account calls
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Sync/ChangeDetectionServiceTest.php
```

Expected: FAIL — `Target class [App\Services\Sync\ChangeDetectionService] does not exist`.

**Step 3: Minimal implementation**

`app/Services/Sync/SyncRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;

/** One account to sync, how, and the analytics snapshot a successful sync may commit. */
final readonly class SyncRequest
{
    public function __construct(
        public int $accountId,
        public SyncKind $kind,
        public ?AnalyticsSummary $snapshot,
    ) {}
}
```

`app/Services/Sync/ChangeDetectionService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\DateRange;
use App\Domain\ShiftClock;
use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\FansApi;
use App\Models\Account;
use App\Repositories\AccountRepository;
use App\Repositories\SyncRunRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * KTD11: ask the free analytics what changed, so paid requests go only to accounts that moved.
 * The comparison baseline is the snapshot each account's last successful sync committed.
 */
final class ChangeDetectionService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SyncRunRepository $runs,
        private readonly ShiftClock $clock,
        private readonly SyncPause $pause,
    ) {}

    /** @return list<SyncRequest> */
    public function detect(CarbonImmutable $now): array
    {
        $accounts = $this->accounts->syncable();
        if ($accounts->isEmpty() || $this->pause->isPaused()) {
            return [];
        }

        $range = $this->clock->window($now, config()->integer('fansapi.report_days'))
            ->analyticsRange(config()->integer('fansapi.analytics_span_days'));
        $ids = $accounts->map(fn (Account $account) => $account->external_id)->values()->all();
        $run = $this->runs->start(null, SyncKind::Detect);
        $this->runs->recordRequests($run, requests: 1);

        try {
            $team = $this->api->summary($ids, $range);
        } catch (TeamBlockedException $e) {
            $this->pause->pause();
            $this->runs->finish($run, RunOutcome::Failed, $e->getMessage());

            return [];
        } catch (FansApiException $e) {
            Log::warning('sync.detect.team_summary_failed', ['error' => $e->getMessage()]);
            $team = null;
        }

        $committed = $this->committedTotals($accounts, $range);
        if ($team !== null && $committed !== null && $team->sameAs($committed)) {
            $this->runs->finish($run, RunOutcome::Succeeded);

            return [];
        }

        $current = $this->api->summaries($ids, $range);
        $this->runs->recordRequests($run, requests: count($ids));
        $this->runs->finish($run, RunOutcome::Succeeded);

        $requests = [];
        foreach ($accounts as $account) {
            $snapshot = $current[$account->external_id] ?? null;
            $kind = $this->decide($account, $snapshot);

            if ($kind !== null) {
                $requests[] = new SyncRequest($account->id, $kind, $snapshot);
            }
        }

        return $requests;
    }

    private function decide(Account $account, ?AnalyticsSummary $current): ?SyncKind
    {
        $stored = $this->snapshotOf($account);

        if ($account->backfilled_at === null) {
            return SyncKind::Backfill;
        }

        // No answer, no baseline, or the range moved overnight (the daily sweep): sync normally.
        if ($current === null || $stored === null || ! $stored->range->equals($current->range)) {
            return SyncKind::Incremental;
        }

        if ($stored->reversalsDiffer($current)) {
            return SyncKind::Reconcile;
        }

        return $stored->sameAs($current) ? null : SyncKind::Incremental;
    }

    /** @param Collection<int, Account> $accounts */
    private function committedTotals(Collection $accounts, DateRange $range): ?AnalyticsSummary
    {
        $snapshots = [];

        foreach ($accounts as $account) {
            $snapshot = $this->snapshotOf($account);
            if ($snapshot === null || ! $snapshot->range->equals($range)) {
                return null;
            }
            $snapshots[] = $snapshot;
        }

        return AnalyticsSummary::sum($range, $snapshots);
    }

    private function snapshotOf(Account $account): ?AnalyticsSummary
    {
        return $account->analytics_snapshot === null ? null : AnalyticsSummary::fromArray($account->analytics_snapshot);
    }
}
```

**Step 4: Run the test**

Expected: PASS (10 tests).

**Step 5: Commit**

```bash
git add app/Services/Sync/SyncRequest.php app/Services/Sync/ChangeDetectionService.php tests/Feature/Sync/ChangeDetectionServiceTest.php
git commit -m "feat: detect changed accounts from free analytics before any paid request"
```

---

### Task 22: SalesSyncService, the commands and the schedule

**Files:**
- Create: `app/Services/Sync/SalesSyncService.php`, `app/Console/Commands/SyncSalesCommand.php`, `app/Console/Commands/RefreshAccountsCommand.php`
- Modify: `routes/console.php`
- Test: `tests/Feature/Console/SyncCommandsTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Enums\SyncKind;
use App\Jobs\SyncAccountSalesJob;
use App\Models\Account;
use App\Models\Sale;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->api = fakeFansApi()->addAccount('acct_a', 'Ava')->addAccount('acct_b', 'Bea');
    $this->api->addSale('acct_a', 'a1', '2026-12-11 14:00')->addSale('acct_b', 'b1', '2026-12-10 20:00');
});

it('loads the accounts and backfills them on the first run', function () {
    $this->artisan('sales:sync')->expectsOutput('2 account(s) queued for sync.')->assertSuccessful();

    expect(Account::count())->toBe(2)->and(Sale::count())->toBe(2);
});

it('costs no paid request on a quiet cycle', function () {
    $this->artisan('sales:sync');
    $paid = $this->api->transactionRequests;

    $this->artisan('sales:sync')->expectsOutput('0 account(s) queued for sync.')->assertSuccessful();

    expect($this->api->transactionRequests)->toBe($paid);
});

it('queues one account by hand', function () {
    $this->artisan('sales:sync');
    Queue::fake();

    $this->artisan('sales:sync', ['--account' => 'acct_b', '--kind' => 'reconcile'])->assertSuccessful();

    Queue::assertPushed(SyncAccountSalesJob::class, fn (SyncAccountSalesJob $job) => $job->kind === SyncKind::Reconcile);
});

it('rejects an unknown account or kind', function () {
    $this->artisan('sales:sync');

    $this->artisan('sales:sync', ['--account' => 'acct_a', '--kind' => 'detect'])->assertFailed();
    $this->artisan('sales:sync', ['--account' => 'acct_missing'])->assertFailed();
});

it('clears an out-of-credits pause with --resume', function () {
    app(SyncPause::class)->pause();

    $this->artisan('sales:sync', ['--resume' => true])->assertSuccessful();

    expect(app(SyncPause::class)->isPaused())->toBeFalse()->and(Sale::count())->toBe(2);
});

it('refreshes the account list', function () {
    $this->artisan('accounts:refresh')->expectsOutput('Refreshed 2 accounts.')->assertSuccessful();
});

it('schedules the sync every 15 minutes and the account refresh daily', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('*/15 * * * *')
        ->expectsOutputToContain('sales:sync')
        ->expectsOutputToContain('accounts:refresh')
        ->assertSuccessful();
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Console/SyncCommandsTest.php
```

Expected: FAIL — `The command "sales:sync" does not exist.`

**Step 3: The service**

`app/Services/Sync/SalesSyncService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Enums\SyncKind;
use App\Jobs\SyncAccountSalesJob;
use App\Repositories\AccountRepository;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Entry point of a sync cycle: detection decides, this queues. */
final class SalesSyncService
{
    public function __construct(
        private readonly ChangeDetectionService $detector,
        private readonly AccountDirectoryService $directory,
        private readonly AccountRepository $accounts,
        private readonly SyncPause $pause,
    ) {}

    /** @return int accounts queued */
    public function queueChangedAccounts(CarbonImmutable $now): int
    {
        if (! $this->accounts->any()) {
            $this->directory->refresh();
        }

        $requests = $this->detector->detect($now);

        foreach ($requests as $request) {
            SyncAccountSalesJob::dispatch($request->accountId, $request->kind, $request->snapshot);
        }

        return count($requests);
    }

    public function queueAccount(string $externalId, SyncKind $kind): void
    {
        $account = $this->accounts->findByExternalId($externalId)
            ?? throw new InvalidArgumentException("Unknown account [{$externalId}]. Run accounts:refresh first.");

        SyncAccountSalesJob::dispatch($account->id, $kind);
    }

    public function resume(): void
    {
        $this->pause->resume();
    }
}
```

**Step 4: The commands**

`app/Console/Commands/SyncSalesCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SyncKind;
use App\Services\Sync\SalesSyncService;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class SyncSalesCommand extends Command
{
    protected $signature = 'sales:sync
        {--account= : Queue this account directly instead of running change detection}
        {--kind=incremental : With --account: backfill, incremental or reconcile}
        {--resume : Clear an out-of-credits pause first}';

    protected $description = 'Run one sync cycle: free change detection, then a queued sync for each account that changed';

    public function handle(SalesSyncService $sync): int
    {
        if ($this->option('resume')) {
            $sync->resume();
        }

        $account = $this->option('account');
        if (is_string($account) && $account !== '') {
            return $this->queueOne($sync, $account);
        }

        $queued = $sync->queueChangedAccounts(now());
        $this->info("{$queued} account(s) queued for sync.");

        return self::SUCCESS;
    }

    private function queueOne(SalesSyncService $sync, string $account): int
    {
        $kind = SyncKind::tryFrom((string) $this->option('kind'));
        if ($kind === null || $kind === SyncKind::Detect) {
            $this->error('--kind must be backfill, incremental or reconcile.');

            return self::FAILURE;
        }

        try {
            $sync->queueAccount($account, $kind);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued a {$kind->value} sync for {$account}.");

        return self::SUCCESS;
    }
}
```

`app/Console/Commands/RefreshAccountsCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Sync\AccountDirectoryService;
use Illuminate\Console\Command;

final class RefreshAccountsCommand extends Command
{
    protected $signature = 'accounts:refresh';

    protected $description = 'Refresh connected accounts from fansapi: names, authentication and scope';

    public function handle(AccountDirectoryService $directory): int
    {
        $count = $directory->refresh();
        $this->info("Refreshed {$count} accounts.");

        return self::SUCCESS;
    }
}
```

**Step 5: The schedule**

Replace `routes/console.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Every 15 minutes: free change detection, then a paid sync only for accounts that changed (R9, R12).
Schedule::command('sales:sync')->everyFifteenMinutes()->withoutOverlapping(10);

// Once a day at 09:30 UTC: account names, authentication and scope (KTD8).
Schedule::command('accounts:refresh')->dailyAt('09:30')->withoutOverlapping();

// Horizon's throughput graphs.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
```

**Step 6: Run the test**

```bash
./vendor/bin/sail test tests/Feature/Console/SyncCommandsTest.php
```

Expected: PASS (7 tests).

**Step 7: Commit**

```bash
git add app/Services/Sync/SalesSyncService.php app/Console/Commands routes/console.php tests/Feature/Console/SyncCommandsTest.php
git commit -m "feat: add sales:sync and accounts:refresh commands on a 15-minute schedule"
```

---

## Phase G — Report (U7)

### Task 23: SaleRepository — the shift totals query

**Files:**
- Create: `app/Domain/ShiftTotal.php`
- Modify: `app/Repositories/SaleRepository.php`
- Test: `tests/Feature/Repositories/SaleRepositoryReportTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\ReportWindow;
use App\Domain\ShiftTotal;
use App\Models\Account;
use App\Models\Sale;
use App\Repositories\SaleRepository;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->window = new ReportWindow('2026-11-12', '2026-12-11', CarbonImmutable::parse('2026-11-12 10:00:00', 'UTC'));
    $this->ava = Account::factory()->create();
    $this->lines = fn () => array_map(
        fn (ShiftTotal $t) => implode('|', [$t->accountId === $this->ava->id ? 'ava' : $t->accountId, $t->shift->value, $t->category->value, $t->currency, $t->grossCents, $t->netCents, $t->sales]),
        app(SaleRepository::class)->shiftTotals($this->window),
    );
});

it('sums gross, net and sales per account, shift, category and currency', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:00:00')->gross(1000, 800)->ofType('tip')->create();      // 06:00 New York
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 12:00:00')->gross(500, 400)->ofType('tip')->create();       // 07:00
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 19:00:00')->gross(2000, 1600)->ofType('message')->create(); // 14:00

    expect(($this->lines)())->toBe(['ava|1|tips|USD|1500|1200|2', 'ava|2|ppv_messages|USD|2000|1600|1']);
});

it('includes the first shift date of the window and leaves out the night before it', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-11-12 10:00:00')->gross(100)->create(); // 05:00 New York, 11-12
    Sale::factory()->for($this->ava)->soldAt('2026-11-12 09:59:59')->gross(999)->create(); // 04:59:59, shift date 11-11

    expect(($this->lines)())->toBe(['ava|1|ppv_messages|USD|100|80|1']);
});

it('leaves reversed sales out and counts unknown statuses', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:00:00')->gross(1000)->create(['status' => 'undo']);
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:30:00')->gross(300)->create(['status' => 'pending_review']);

    expect(($this->lines)())->toBe(['ava|1|ppv_messages|USD|300|240|1']);
});

it('ignores accounts that are out of scope', function () {
    Sale::factory()->for(Account::factory()->create(['in_scope' => false]))->soldAt('2026-12-11 11:00:00')->create();

    expect(($this->lines)())->toBe([]);
});

it('keeps currencies apart', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:00:00')->gross(1000)->create();
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:30:00')->gross(1000)->create(['currency' => 'EUR']);

    expect(($this->lines)())->toBe(['ava|1|ppv_messages|EUR|1000|800|1', 'ava|1|ppv_messages|USD|1000|800|1']);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Repositories/SaleRepositoryReportTest.php
```

Expected: FAIL — `Call to undefined method App\Repositories\SaleRepository::shiftTotals()`.

**Step 3: Minimal implementation**

`app/Domain/ShiftTotal.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain;

/** One grouped row of the report query. */
final readonly class ShiftTotal
{
    public function __construct(
        public int $accountId,
        public Shift $shift,
        public SaleCategory $category,
        public string $currency,
        public int $grossCents,
        public int $netCents,
        public int $sales,
    ) {}
}
```

Add to `SaleRepository` (with `use App\Domain\ReportWindow; use App\Domain\SaleCategory; use App\Domain\Shift; use App\Domain\ShiftTotal;`):

```php
    /**
     * The whole report in one grouped query over the stored shift columns (KTD5).
     *
     * @return list<ShiftTotal> reversed sales left out (R15), in-scope accounts only
     */
    public function shiftTotals(ReportWindow $window): array
    {
        return Sale::query()
            ->join('accounts', 'accounts.id', '=', 'sales.account_id')
            ->where('accounts.in_scope', true)
            ->whereBetween('sales.shift_date', [$window->firstDate, $window->lastDate])
            ->where('sales.status', '!=', Sale::STATUS_REVERSED)
            ->groupBy('sales.account_id', 'sales.shift', 'sales.category', 'sales.currency')
            ->orderBy('sales.account_id')
            ->orderBy('sales.shift')
            ->orderBy('sales.category')
            ->orderBy('sales.currency')
            ->selectRaw('sales.account_id, sales.shift, sales.category, sales.currency')
            ->selectRaw('sum(sales.gross_cents) as gross, sum(sales.net_cents) as net, count(*) as sales')
            ->toBase()
            ->get()
            ->map(fn (object $row) => new ShiftTotal(
                accountId: (int) $row->account_id,
                shift: Shift::from((int) $row->shift),
                category: SaleCategory::from((string) $row->category),
                currency: (string) $row->currency,
                grossCents: (int) $row->gross,
                netCents: (int) $row->net,
                sales: (int) $row->sales,
            ))
            ->values()
            ->all();
    }
```

**Step 4: Run the test**

Expected: PASS (5 tests).

**Step 5: Check the query at volume** (development database, then cleaned up)

```bash
./vendor/bin/sail psql
```

```sql
INSERT INTO accounts (external_id, display_name, is_authenticated, in_scope, created_at, updated_at)
SELECT 'acct_perf_' || g, 'Perf ' || g, true, true, now(), now() FROM generate_series(1, 96) g;

INSERT INTO sales (account_id, external_id, gross_cents, net_cents, fee_cents, vat_cents, tax_cents, currency, type,
                   category, status, sold_at, shift_date, shift, created_at, updated_at)
SELECT a.id, 'perf_' || g, 1000, 800, 200, 0, 0, 'USD', 'message', 'ppv_messages', 'done',
       now() - (g || ' minutes')::interval, (now() - (g || ' minutes')::interval)::date, 1 + g % 3, now(), now()
FROM generate_series(1, 100000) g
JOIN accounts a ON a.external_id = 'acct_perf_' || (1 + g % 96);

ANALYZE sales;

EXPLAIN ANALYZE
SELECT s.account_id, s.shift, s.category, s.currency, sum(s.gross_cents), sum(s.net_cents), count(*)
FROM sales s JOIN accounts a ON a.id = s.account_id AND a.in_scope
WHERE s.shift_date BETWEEN current_date - 29 AND current_date AND s.status <> 'undo'
GROUP BY 1, 2, 3, 4;

DELETE FROM accounts WHERE external_id LIKE 'acct_perf_%';
```

Expected: `Execution Time` well under 200 ms. Note the plan in the commit message.

**Step 6: Commit**

```bash
git add app/Domain/ShiftTotal.php app/Repositories/SaleRepository.php tests/Feature/Repositories/SaleRepositoryReportTest.php
git commit -m "feat: aggregate the report in one grouped query over stored shift columns"
```

---

### Task 24: ShiftReportBuilder — totals and the most profitable shift

**Files:**
- Create: `app/Services/Reports/Data/Totals.php`, `ModelRow.php`, `CurrencyReport.php`, `SyncHealth.php`, `ShiftReport.php`
- Create: `app/Services/Reports/ShiftReportBuilder.php`
- Test: `tests/Unit/Reports/ShiftReportBuilderTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\SaleCategory;
use App\Domain\Shift;
use App\Domain\ShiftTotal;
use App\Models\Account;
use App\Services\Reports\Data\CurrencyReport;
use App\Services\Reports\ShiftReportBuilder;

beforeEach(function () {
    $this->accounts = collect([
        Account::factory()->make(['id' => 1, 'display_name' => 'Ava']),
        Account::factory()->make(['id' => 2, 'display_name' => 'Bea', 'last_error' => 'fansapi returned HTTP 502']),
    ]);
    $this->cell = fn (int $account, int $shift, string $category, int $gross, int $net, int $sales = 1, string $currency = 'USD') => new ShiftTotal($account, Shift::from($shift), SaleCategory::from($category), $currency, $gross, $net, $sales);
    $this->build = fn (array $cells) => (new ShiftReportBuilder())->build($this->accounts, $cells);
});

it('totals each model per shift and each shift across models', function () {
    [$usd] = ($this->build)([
        ($this->cell)(1, 1, 'tips', 1000, 800),
        ($this->cell)(1, 2, 'ppv_messages', 3000, 2400, 2),
        ($this->cell)(2, 2, 'tips', 500, 400),
        ($this->cell)(2, 3, 'subscriptions', 999, 799),
    ]);

    expect($usd->currency)->toBe('USD')
        ->and($usd->models[0]->name)->toBe('Ava')
        ->and($usd->models[0]->shifts[2]->gross())->toBe(3000)
        ->and([$usd->models[0]->total->gross(), $usd->models[0]->total->sales()])->toBe([4000, 3])
        ->and([$usd->shiftTotals[2]->gross(), $usd->shiftTotals[2]->net()])->toBe([3500, 2800])
        ->and($usd->total->gross())->toBe(5499)
        ->and($usd->mostProfitable)->toBe([Shift::Two]);
});

it('shows a model with no sales, with zeros', function () {
    [$usd] = ($this->build)([($this->cell)(1, 1, 'tips', 1000, 800)]);

    expect($usd->models[1]->name)->toBe('Bea')
        ->and($usd->models[1]->total->gross())->toBe(0)
        ->and($usd->models[1]->shifts[3]->sales())->toBe(0);
});

it('breaks a tie on gross with net', function () {
    [$usd] = ($this->build)([($this->cell)(1, 1, 'tips', 1000, 800), ($this->cell)(1, 3, 'tips', 1000, 850)]);

    expect($usd->mostProfitable)->toBe([Shift::Three]);
});

it('names every shift still tied on gross and net', function () {
    [$usd] = ($this->build)([($this->cell)(1, 1, 'tips', 1000, 800), ($this->cell)(2, 2, 'tips', 1000, 800)]);

    expect($usd->mostProfitable)->toBe([Shift::One, Shift::Two]);
});

it('names no winner when nothing sold', function () {
    $reports = ($this->build)([]);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]->currency)->toBe('USD')
        ->and($reports[0]->mostProfitable)->toBe([])
        ->and($reports[0]->models)->toHaveCount(2);
});

it('reports each currency on its own', function () {
    $reports = ($this->build)([
        ($this->cell)(1, 1, 'tips', 1000, 800, currency: 'USD'),
        ($this->cell)(1, 1, 'tips', 700, 560, currency: 'EUR'),
    ]);

    expect(array_map(fn (CurrencyReport $r) => [$r->currency, $r->total->gross()], $reports))->toBe([['EUR', 700], ['USD', 1000]]);
});

it('keeps category totals in step with shift totals', function () {
    [$usd] = ($this->build)([
        ($this->cell)(1, 2, 'tips', 500, 400),
        ($this->cell)(1, 2, 'ppv_messages', 3000, 2400),
        ($this->cell)(2, 2, 'other', 100, 80),
    ]);
    $categories = $usd->shiftTotals[2]->categories();

    expect(array_sum(array_column($categories, 'gross')))->toBe($usd->shiftTotals[2]->gross())
        ->and(array_keys($categories))->toBe(['subscriptions', 'tips', 'ppv_messages', 'other'])
        ->and($categories['subscriptions'])->toBe(['gross' => 0, 'net' => 0, 'sales' => 0]);
});

it('flags models whose last sync failed', function () {
    [$usd] = ($this->build)([]);

    expect([$usd->models[0]->hasSyncError, $usd->models[1]->hasSyncError])->toBe([false, true]);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Unit/Reports/ShiftReportBuilderTest.php
```

Expected: FAIL — `Class "App\Services\Reports\ShiftReportBuilder" not found`.

**Step 3: Report data objects**

`app/Services/Reports/Data/Totals.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use App\Domain\SaleCategory;

/** Gross, net and sale count, overall and per category. Filled by the builder, read-only afterwards. */
final class Totals
{
    private int $gross = 0;

    private int $net = 0;

    private int $sales = 0;

    /** @var array<string, array{gross: int, net: int, sales: int}> */
    private array $byCategory = [];

    public function add(SaleCategory $category, int $gross, int $net, int $sales): void
    {
        $this->gross += $gross;
        $this->net += $net;
        $this->sales += $sales;

        $current = $this->byCategory[$category->value] ?? ['gross' => 0, 'net' => 0, 'sales' => 0];
        $this->byCategory[$category->value] = [
            'gross' => $current['gross'] + $gross,
            'net' => $current['net'] + $net,
            'sales' => $current['sales'] + $sales,
        ];
    }

    public function gross(): int
    {
        return $this->gross;
    }

    public function net(): int
    {
        return $this->net;
    }

    public function sales(): int
    {
        return $this->sales;
    }

    /** @return array<string, array{gross: int, net: int, sales: int}> every category in a fixed order, zeros included */
    public function categories(): array
    {
        $all = [];
        foreach (SaleCategory::cases() as $category) {
            $all[$category->value] = $this->byCategory[$category->value] ?? ['gross' => 0, 'net' => 0, 'sales' => 0];
        }

        return $all;
    }

    /** Ranking for "most profitable" (R5): gross first, net breaks a tie. */
    public function compareTo(self $other): int
    {
        return [$this->gross, $this->net] <=> [$other->gross, $other->net];
    }
}
```

`app/Services/Reports/Data/ModelRow.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

final readonly class ModelRow
{
    /** @param array<int, Totals> $shifts keyed by shift number */
    public function __construct(
        public int $accountId,
        public string $name,
        public array $shifts,
        public Totals $total,
        public bool $hasSyncError,
    ) {}
}
```

`app/Services/Reports/Data/CurrencyReport.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use App\Domain\Shift;

/** The report for one currency; amounts in different currencies are never added (R7). */
final readonly class CurrencyReport
{
    /**
     * @param  list<ModelRow>  $models
     * @param  array<int, Totals>  $shiftTotals  keyed by shift number
     * @param  list<Shift>  $mostProfitable  empty when nothing sold; several when tied
     */
    public function __construct(
        public string $currency,
        public array $models,
        public array $shiftTotals,
        public Totals $total,
        public array $mostProfitable,
    ) {}
}
```

`app/Services/Reports/Data/SyncHealth.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use Carbon\CarbonImmutable;

final readonly class SyncHealth
{
    public function __construct(
        public ?CarbonImmutable $lastSyncedAt,
        public bool $isStale,
        public ?CarbonImmutable $pausedUntil,
        public int $failingAccounts,
        public int $requests24h,
        public int $credits24h,
    ) {}
}
```

`app/Services/Reports/Data/ShiftReport.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use App\Domain\ReportWindow;

final readonly class ShiftReport
{
    /** @param list<CurrencyReport> $currencies */
    public function __construct(
        public ReportWindow $window,
        public string $timezone,
        public array $currencies,
        public SyncHealth $sync,
    ) {}
}
```

**Step 4: The builder**

`app/Services/Reports/ShiftReportBuilder.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Domain\Shift;
use App\Domain\ShiftTotal;
use App\Models\Account;
use App\Services\Reports\Data\CurrencyReport;
use App\Services\Reports\Data\ModelRow;
use App\Services\Reports\Data\Totals;
use Illuminate\Support\Collection;

/** Pure assembly of query rows into the report: per model, per shift, per currency (R5–R7). */
final class ShiftReportBuilder
{
    private const DEFAULT_CURRENCY = 'USD';

    /**
     * @param  Collection<int, Account>  $accounts  in-scope accounts, in display order
     * @param  list<ShiftTotal>  $rows
     * @return list<CurrencyReport>
     */
    public function build(Collection $accounts, array $rows): array
    {
        $byCurrency = [];
        foreach ($rows as $row) {
            $byCurrency[$row->currency][] = $row;
        }

        if ($byCurrency === []) {
            $byCurrency[self::DEFAULT_CURRENCY] = [];
        }
        ksort($byCurrency);

        $reports = [];
        foreach ($byCurrency as $currency => $currencyRows) {
            $reports[] = $this->currencyReport((string) $currency, $accounts, $currencyRows);
        }

        return $reports;
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @param  list<ShiftTotal>  $rows
     */
    private function currencyReport(string $currency, Collection $accounts, array $rows): CurrencyReport
    {
        $cells = [];
        $modelTotals = [];
        $shiftTotals = self::emptyShifts();
        $total = new Totals();

        foreach ($rows as $row) {
            $cells[$row->accountId] ??= self::emptyShifts();
            $modelTotals[$row->accountId] ??= new Totals();

            $buckets = [$cells[$row->accountId][$row->shift->value], $modelTotals[$row->accountId], $shiftTotals[$row->shift->value], $total];
            foreach ($buckets as $bucket) {
                $bucket->add($row->category, $row->grossCents, $row->netCents, $row->sales);
            }
        }

        $models = $accounts->map(fn (Account $account) => new ModelRow(
            accountId: $account->id,
            name: $account->display_name,
            shifts: $cells[$account->id] ?? self::emptyShifts(),
            total: $modelTotals[$account->id] ?? new Totals(),
            hasSyncError: $account->last_error !== null,
        ))->values()->all();

        return new CurrencyReport($currency, $models, $shiftTotals, $total, self::mostProfitable($shiftTotals));
    }

    /**
     * @param  array<int, Totals>  $shiftTotals
     * @return list<Shift>
     */
    private static function mostProfitable(array $shiftTotals): array
    {
        $winners = [];
        $best = null;

        foreach ($shiftTotals as $shift => $totals) {
            if ($totals->sales() === 0) {
                continue;
            }

            $comparison = $best === null ? 1 : $totals->compareTo($best);
            if ($comparison > 0) {
                [$winners, $best] = [[Shift::from($shift)], $totals];
            } elseif ($comparison === 0) {
                $winners[] = Shift::from($shift);
            }
        }

        return $winners;
    }

    /** @return array<int, Totals> */
    private static function emptyShifts(): array
    {
        $shifts = [];
        foreach (Shift::cases() as $shift) {
            $shifts[$shift->value] = new Totals();
        }

        return $shifts;
    }
}
```

**Step 5: Run the test**

Expected: PASS (8 tests).

**Step 6: Commit**

```bash
git add app/Services/Reports tests/Unit/Reports/ShiftReportBuilderTest.php
git commit -m "feat: build per-model and per-shift totals and pick the most profitable shift"
```

---

### Task 25: ShiftReportService, controller, resource and route

**Files:**
- Create: `app/Services/Reports/ShiftReportService.php`, `app/Http/Controllers/ShiftReportController.php`, `app/Http/Resources/ShiftReportResource.php`, `routes/api.php`
- Modify: `bootstrap/app.php`
- Test: `tests/Feature/Reports/ShiftReportEndpointTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\Models\Account;
use App\Models\Sale;
use App\Models\SyncRun;
use App\Services\Reports\ReportCache;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC')); // 10:00 New York
    $this->ava = Account::factory()->create(['display_name' => 'Ava']);
    Account::factory()->create(['display_name' => 'Bea']);
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 14:00:00')->gross(2500, 2000)->ofType('tip')->create(); // 09:00, Shift 1
    $this->run = fn (int $minutesAgo, SyncKind $kind = SyncKind::Detect, int $requests = 1, int $credits = 0) => SyncRun::query()->create([
        'kind' => $kind,
        'outcome' => RunOutcome::Succeeded,
        'requests' => $requests,
        'credits_used' => $credits,
        'rows_upserted' => 0,
        'started_at' => now()->subMinutes($minutesAgo),
        'finished_at' => now()->subMinutes($minutesAgo),
    ]);
});

it('returns the report for the current window', function () {
    ($this->run)(5);

    $this->getJson('/api/report')
        ->assertOk()
        ->assertJsonPath('data.window.first_date', '2026-11-12')
        ->assertJsonPath('data.window.timezone', 'America/New_York')
        ->assertJsonPath('data.shifts.0.hours', '5am–1pm')
        ->assertJsonPath('data.currencies.0.currency', 'USD')
        ->assertJsonPath('data.currencies.0.most_profitable', [1])
        ->assertJsonPath('data.currencies.0.shift_totals.1.gross', 2500)
        ->assertJsonPath('data.currencies.0.shift_totals.1.categories.tips.net', 2000)
        ->assertJsonPath('data.currencies.0.models.0.name', 'Ava')
        ->assertJsonPath('data.currencies.0.models.0.shifts.1.sales', 1)
        ->assertJsonPath('data.currencies.0.models.1.name', 'Bea')
        ->assertJsonPath('data.currencies.0.models.1.total.gross', 0)
        ->assertJsonPath('data.sync.is_stale', false)
        ->assertJsonPath('data.sync.last_synced_at', '2026-12-11T14:55:00+00:00');
});

it('marks the data stale when the last successful sync is over 30 minutes old', function () {
    ($this->run)(31);

    $this->getJson('/api/report')->assertJsonPath('data.sync.is_stale', true);
});

it('marks the data stale while syncing is paused', function () {
    ($this->run)(5);
    app(SyncPause::class)->pause();

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.is_stale', true)
        ->assertJsonPath('data.sync.paused_until', '2026-12-11T16:00:00+00:00');
});

it('reports API use over the last 24 hours', function () {
    ($this->run)(5);
    ($this->run)(60, SyncKind::Incremental, requests: 3, credits: 3);
    ($this->run)(60 * 48, SyncKind::Backfill, requests: 250, credits: 250);

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.requests_24h', 4)
        ->assertJsonPath('data.sync.credits_24h', 3);
});

it('serves repeated requests from the cache until a sync clears it', function () {
    ($this->run)(5);
    $this->getJson('/api/report')->assertJsonPath('data.currencies.0.total.gross', 2500);

    Sale::factory()->for($this->ava)->soldAt('2026-12-11 14:30:00')->gross(1000)->create();
    $this->getJson('/api/report')->assertJsonPath('data.currencies.0.total.gross', 2500);

    app(ReportCache::class)->forget();
    $this->getJson('/api/report')->assertJsonPath('data.currencies.0.total.gross', 3500);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Reports/ShiftReportEndpointTest.php
```

Expected: FAIL — `Expected response status code [200] but received 404.`

**Step 3: The service**

`app/Services/Reports/ShiftReportService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Domain\ShiftClock;
use App\Enums\SyncKind;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use App\Repositories\SyncRunRepository;
use App\Services\Reports\Data\ShiftReport;
use App\Services\Reports\Data\SyncHealth;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

final class ShiftReportService
{
    public function __construct(
        private readonly SaleRepository $sales,
        private readonly AccountRepository $accounts,
        private readonly SyncRunRepository $runs,
        private readonly ShiftClock $clock,
        private readonly SyncPause $pause,
        private readonly ShiftReportBuilder $builder,
        private readonly ReportCache $cache,
    ) {}

    /** The report the page shows, cached until the next sync or for a minute (KTD9). */
    public function current(): ShiftReport
    {
        return $this->cache->remember(fn () => $this->build(now()));
    }

    public function build(CarbonImmutable $now): ShiftReport
    {
        $window = $this->clock->window($now, config()->integer('fansapi.report_days'));
        $accounts = $this->accounts->inScope();

        return new ShiftReport(
            window: $window,
            timezone: config()->string('fansapi.timezone'),
            currencies: $this->builder->build($accounts, $this->sales->shiftTotals($window)),
            sync: $this->health($now, $accounts->whereNotNull('last_error')->count()),
        );
    }

    /** Freshness for R8: stale after 30 minutes without a successful cycle, or while paused. */
    private function health(CarbonImmutable $now, int $failingAccounts): SyncHealth
    {
        $lastSyncedAt = $this->runs->lastSuccessAt(SyncKind::Detect);
        $pausedUntil = $this->pause->pausedUntil();
        $usage = $this->runs->usageSince($now->subDay());
        $staleBefore = $now->subMinutes(config()->integer('fansapi.stale_after_minutes'));

        return new SyncHealth(
            lastSyncedAt: $lastSyncedAt,
            isStale: $pausedUntil !== null || $lastSyncedAt === null || $lastSyncedAt->lt($staleBefore),
            pausedUntil: $pausedUntil,
            failingAccounts: $failingAccounts,
            requests24h: $usage['requests'],
            credits24h: $usage['credits'],
        );
    }
}
```

**Step 4: Controller, resource, route**

`app/Http/Controllers/ShiftReportController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\ShiftReportResource;
use App\Services\Reports\ShiftReportService;

final class ShiftReportController
{
    public function __invoke(ShiftReportService $reports): ShiftReportResource
    {
        return new ShiftReportResource($reports->current());
    }
}
```

`app/Http/Resources/ShiftReportResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Shift;
use App\Services\Reports\Data\CurrencyReport;
use App\Services\Reports\Data\ModelRow;
use App\Services\Reports\Data\ShiftReport;
use App\Services\Reports\Data\Totals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** JSON shape of the report. Amounts are integer cents; the page formats them. */
final class ShiftReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ShiftReport $report */
        $report = $this->resource;

        return [
            'window' => [
                'first_date' => $report->window->firstDate,
                'last_date' => $report->window->lastDate,
                'starts_at' => $report->window->startsAt->toIso8601String(),
                'timezone' => $report->timezone,
            ],
            'shifts' => array_map(fn (Shift $shift) => ['id' => $shift->value, 'hours' => $shift->hours()], Shift::cases()),
            'currencies' => array_map(fn (CurrencyReport $currency) => [
                'currency' => $currency->currency,
                'most_profitable' => array_map(fn (Shift $shift) => $shift->value, $currency->mostProfitable),
                'total' => self::totals($currency->total),
                'shift_totals' => self::byShift($currency->shiftTotals),
                'models' => array_map(fn (ModelRow $model) => [
                    'account_id' => $model->accountId,
                    'name' => $model->name,
                    'has_sync_error' => $model->hasSyncError,
                    'total' => self::totals($model->total),
                    'shifts' => self::byShift($model->shifts),
                ], $currency->models),
            ], $report->currencies),
            'sync' => [
                'last_synced_at' => $report->sync->lastSyncedAt?->toIso8601String(),
                'is_stale' => $report->sync->isStale,
                'paused_until' => $report->sync->pausedUntil?->toIso8601String(),
                'failing_accounts' => $report->sync->failingAccounts,
                'requests_24h' => $report->sync->requests24h,
                'credits_24h' => $report->sync->credits24h,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function totals(Totals $totals): array
    {
        return [
            'gross' => $totals->gross(),
            'net' => $totals->net(),
            'sales' => $totals->sales(),
            'categories' => $totals->categories(),
        ];
    }

    /**
     * @param  array<int, Totals>  $shifts
     * @return array<string, array<string, mixed>>
     */
    private static function byShift(array $shifts): array
    {
        $out = [];
        foreach ($shifts as $shift => $totals) {
            $out[(string) $shift] = self::totals($totals);
        }

        return $out;
    }
}
```

`routes/api.php`:

```php
<?php

declare(strict_types=1);

use App\Http\Controllers\ShiftReportController;
use Illuminate\Support\Facades\Route;

Route::get('/report', ShiftReportController::class)->middleware('throttle:60,1')->name('report');
```

In `bootstrap/app.php`, add the API routes to `withRouting(...)`:

```php
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
```

**Step 5: Run the test**

```bash
./vendor/bin/sail test tests/Feature/Reports/ShiftReportEndpointTest.php
```

Expected: PASS (5 tests).

**Step 6: Commit**

```bash
git add app/Services/Reports/ShiftReportService.php app/Http routes/api.php bootstrap/app.php tests/Feature/Reports
git commit -m "feat: serve the cached shift report with sync freshness and API usage"
```

---

### Task 26: Architecture test — keep the layers honest

**Files:**
- Create: `tests/Arch/LayersTest.php`

**Step 1: Write the test**

```php
<?php

declare(strict_types=1);

arch('domain rules use no framework code')
    ->expect('App\Domain')
    ->not->toUse('Illuminate');

arch('entry points delegate to services')
    ->expect(['App\Http\Controllers', 'App\Console\Commands', 'App\Jobs'])
    ->not->toUse(['App\Repositories', 'App\Models', 'Illuminate\Support\Facades\DB']);

arch('only repositories build database queries')
    ->expect(['App\Services', 'App\Http', 'App\Console', 'App\Jobs', 'App\FansApi', 'App\Domain'])
    ->not->toUse(['Illuminate\Database\Eloquent\Builder', 'Illuminate\Database\Query\Builder']);

arch('the API gateway knows nothing about storage')
    ->expect('App\FansApi')
    ->not->toUse(['App\Models', 'App\Repositories', 'App\Services']);

arch('repositories do not call the API, services or HTTP')
    ->expect('App\Repositories')
    ->not->toUse(['App\FansApi\FansApi', 'App\Services', 'Illuminate\Support\Facades\Http']);

arch('API data objects are immutable')
    ->expect('App\FansApi\Data')
    ->toBeReadonly();

arch('no debugging leftovers')->preset()->php();

arch('no insecure functions')->preset()->security();
```

**Step 2: Run it**

```bash
./vendor/bin/sail test tests/Arch
```

Expected: PASS. If a rule fails, fix the code, not the rule: move the offending query into a repository or the offending call into a service. A rule may change only when the Architecture table at the top of this plan changes with it.

**Step 3: Prove a rule bites** (then revert)

Temporarily add `use App\Models\Sale;` and `Sale::query()->count();` inside `ShiftReportController::__invoke`, run `./vendor/bin/sail test tests/Arch`, see `entry points delegate to services` fail, then revert with `git checkout app/Http/Controllers/ShiftReportController.php`.

**Step 4: Commit**

```bash
git add tests/Arch/LayersTest.php
git commit -m "test: enforce controller, service, repository and gateway boundaries"
```

---

## Phase H — React page (U8)

### Task 27: Response types, formatting and the data hook

**Files:**
- Create: `resources/js/api/report.ts`, `resources/js/lib/format.ts`, `resources/js/hooks/useReport.ts`, `resources/js/test/fixtures.ts`
- Test: `resources/js/lib/format.test.ts`

**Step 1: Write the failing test and the shared fixture**

`resources/js/test/fixtures.ts`:

```ts
import type { Amounts, Category, CurrencyReport, ShiftReport, Totals } from '../api/report';

const CATEGORIES: Category[] = ['subscriptions', 'tips', 'ppv_messages', 'other'];

type Parts = Partial<Record<Category, [gross: number, net: number, sales: number]>>;

/** Builds a Totals object the way the API does: categories plus their sums. Amounts are cents. */
export function totals(parts: Parts = {}): Totals {
    const categories = {} as Record<Category, Amounts>;
    for (const category of CATEGORIES) {
        const [gross, net, sales] = parts[category] ?? [0, 0, 0];
        categories[category] = { gross, net, sales };
    }
    const sum = (key: keyof Amounts) => CATEGORIES.reduce((total, category) => total + categories[category][key], 0);

    return { gross: sum('gross'), net: sum('net'), sales: sum('sales'), categories };
}

/** Ava: $400 gross ($100 / $300 / $0). Bea: $70 gross ($0 / $50 / $20). Shift 2 wins with $350. */
export function currencyFixture(overrides: Partial<CurrencyReport> = {}): CurrencyReport {
    return {
        currency: 'USD',
        most_profitable: [2],
        total: totals({ tips: [15000, 12000, 3], ppv_messages: [30000, 24000, 3], subscriptions: [2000, 1600, 1] }),
        shift_totals: {
            '1': totals({ tips: [10000, 8000, 2] }),
            '2': totals({ ppv_messages: [30000, 24000, 3], tips: [5000, 4000, 1] }),
            '3': totals({ subscriptions: [2000, 1600, 1] }),
        },
        models: [
            {
                account_id: 2,
                name: 'Bea',
                has_sync_error: false,
                total: totals({ tips: [5000, 4000, 1], subscriptions: [2000, 1600, 1] }),
                shifts: { '1': totals(), '2': totals({ tips: [5000, 4000, 1] }), '3': totals({ subscriptions: [2000, 1600, 1] }) },
            },
            {
                account_id: 1,
                name: 'Ava',
                has_sync_error: false,
                total: totals({ tips: [10000, 8000, 2], ppv_messages: [30000, 24000, 3] }),
                shifts: { '1': totals({ tips: [10000, 8000, 2] }), '2': totals({ ppv_messages: [30000, 24000, 3] }), '3': totals() },
            },
        ],
        ...overrides,
    };
}

export function reportFixture(overrides: Partial<ShiftReport> = {}): ShiftReport {
    return {
        window: { first_date: '2026-11-12', last_date: '2026-12-11', starts_at: '2026-11-12T10:00:00+00:00', timezone: 'America/New_York' },
        shifts: [
            { id: 1, hours: '5am–1pm' },
            { id: 2, hours: '1pm–9pm' },
            { id: 3, hours: '9pm–5am' },
        ],
        currencies: [currencyFixture()],
        sync: {
            last_synced_at: '2026-12-11T14:55:00+00:00',
            is_stale: false,
            paused_until: null,
            failing_accounts: 0,
            requests_24h: 120,
            credits_24h: 30,
        },
        ...overrides,
    };
}
```

`resources/js/lib/format.test.ts`:

```ts
import { totals } from '../test/fixtures';
import { amountOf, formatMoney, formatTime, salesOf } from './format';

it('picks the amount and the sale count for the chosen view', () => {
    const t = totals({ tips: [1000, 800, 2], ppv_messages: [500, 400, 1] });

    expect(amountOf(t, 'gross', 'all')).toBe(1500);
    expect(amountOf(t, 'net', 'tips')).toBe(800);
    expect(salesOf(t, 'all')).toBe(3);
    expect(salesOf(t, 'ppv_messages')).toBe(1);
});

it('formats cents as money in the report currency', () => {
    expect(formatMoney(123456, 'USD')).toBe('$1,234.56');
    expect(formatMoney(0, 'USD')).toBe('$0.00');
    expect(formatMoney(70000, 'EUR')).toBe('€700.00');
});

it('formats times in the report time zone', () => {
    expect(formatTime(null, 'America/New_York')).toBe('never');
    expect(formatTime('2026-12-11T15:00:00+00:00', 'America/New_York')).toMatch(/^Dec 11, 2026, 10:00\sAM$/);
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail npm test -- resources/js/lib
```

Expected: FAIL — `Failed to resolve import "./format"`.

**Step 3: Minimal implementation**

`resources/js/api/report.ts`:

```ts
export type Mode = 'gross' | 'net';
export type Category = 'subscriptions' | 'tips' | 'ppv_messages' | 'other';
export type ShiftId = '1' | '2' | '3';

export interface Amounts {
    gross: number;
    net: number;
    sales: number;
}

export interface Totals extends Amounts {
    categories: Record<Category, Amounts>;
}

export interface ModelRow {
    account_id: number;
    name: string;
    has_sync_error: boolean;
    total: Totals;
    shifts: Record<ShiftId, Totals>;
}

export interface CurrencyReport {
    currency: string;
    most_profitable: number[];
    total: Totals;
    shift_totals: Record<ShiftId, Totals>;
    models: ModelRow[];
}

export interface ShiftInfo {
    id: number;
    hours: string;
}

export interface SyncInfo {
    last_synced_at: string | null;
    is_stale: boolean;
    paused_until: string | null;
    failing_accounts: number;
    requests_24h: number;
    credits_24h: number;
}

export interface ShiftReport {
    window: { first_date: string; last_date: string; starts_at: string; timezone: string };
    shifts: ShiftInfo[];
    currencies: CurrencyReport[];
    sync: SyncInfo;
}

export async function fetchReport(signal?: AbortSignal): Promise<ShiftReport> {
    const response = await fetch('/api/report', { headers: { Accept: 'application/json' }, signal });
    if (!response.ok) {
        throw new Error(`Report request failed with status ${response.status}`);
    }

    const body = (await response.json()) as { data: ShiftReport };

    return body.data;
}
```

`resources/js/lib/format.ts`:

```ts
import type { Category, Mode, ShiftId, Totals } from '../api/report';

export type CategoryFilter = Category | 'all';

export const CATEGORY_LABELS: Record<Category, string> = {
    subscriptions: 'Subscriptions',
    tips: 'Tips',
    ppv_messages: 'PPV messages',
    other: 'Other',
};

export function amountOf(totals: Totals, mode: Mode, category: CategoryFilter): number {
    return category === 'all' ? totals[mode] : totals.categories[category][mode];
}

export function salesOf(totals: Totals, category: CategoryFilter): number {
    return category === 'all' ? totals.sales : totals.categories[category].sales;
}

export function shiftKey(id: number): ShiftId {
    return String(id) as ShiftId;
}

export function formatMoney(cents: number, currency: string): string {
    return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(cents / 100);
}

export function formatTime(iso: string | null, timeZone: string): string {
    if (iso === null) {
        return 'never';
    }

    return new Intl.DateTimeFormat('en-US', { timeZone, dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso));
}
```

`resources/js/hooks/useReport.ts`:

```ts
import { useQuery } from '@tanstack/react-query';
import { fetchReport } from '../api/report';

const REFRESH_MS = 60_000;

/** The report, refetched every minute; the server cache keeps this cheap (KTD9). */
export function useReport() {
    return useQuery({
        queryKey: ['report'],
        queryFn: ({ signal }) => fetchReport(signal),
        refetchInterval: REFRESH_MS,
        staleTime: REFRESH_MS / 2,
    });
}
```

**Step 4: Run the tests and type check**

```bash
./vendor/bin/sail npm test -- resources/js/lib
./vendor/bin/sail npm run typecheck
```

Expected: PASS; no type errors.

**Step 5: Commit**

```bash
git add resources/js/api resources/js/lib resources/js/hooks resources/js/test/fixtures.ts
git commit -m "feat: add typed report client, formatting helpers and the report query hook"
```

---

### Task 28: Report components

**Files:**
- Create: `resources/js/components/ViewControls.tsx`, `ShiftCards.tsx`, `ShiftTable.tsx`, `SyncStatus.tsx`, `ErrorBanner.tsx`, `CurrencySection.tsx`
- Test: `resources/js/components/ShiftCards.test.tsx`, `ShiftTable.test.tsx`, `SyncStatus.test.tsx`

**Step 1: Write the failing tests**

`resources/js/components/ShiftTable.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { currencyFixture, reportFixture } from '../test/fixtures';
import ShiftTable from './ShiftTable';

const { shifts } = reportFixture();
const cellsOf = (name: RegExp) =>
    within(screen.getByRole('row', { name })).getAllByRole('cell').map((cell) => cell.textContent);
const rowNames = () => screen.getAllByRole('rowheader').map((header) => header.textContent);

it('lists models by total, highest first, with a totals row', () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="gross" category="all" />);

    expect(rowNames()).toEqual(['Ava', 'Bea', 'All models']);
    expect(cellsOf(/^Ava/)).toEqual(['$100.00', '$300.00', '$0.00', '$400.00']);
    expect(cellsOf(/^All models/)).toEqual(['$100.00', '$350.00', '$20.00', '$470.00']);
});

it('shows net amounts', () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="net" category="all" />);

    expect(cellsOf(/^Ava/)).toEqual(['$80.00', '$240.00', '$0.00', '$320.00']);
});

it('shows only the chosen category', () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="gross" category="tips" />);

    expect(cellsOf(/^Ava/)).toEqual(['$100.00', '$0.00', '$0.00', '$100.00']);
    expect(cellsOf(/^Bea/)).toEqual(['$0.00', '$50.00', '$0.00', '$50.00']);
});

it('flips the sort order', async () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="gross" category="all" />);

    await userEvent.click(screen.getByRole('button', { name: /Total/ }));

    expect(rowNames()).toEqual(['Bea', 'Ava', 'All models']);
});

it('marks a model whose last sync failed', () => {
    const report = currencyFixture();
    report.models[0] = { ...report.models[0]!, has_sync_error: true };

    render(<ShiftTable report={report} shifts={shifts} mode="gross" category="all" />);

    expect(within(screen.getByRole('row', { name: /^Bea/ })).getByTitle('Last sync failed')).toBeInTheDocument();
});
```

`resources/js/components/ShiftCards.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react';
import { currencyFixture, reportFixture } from '../test/fixtures';
import ShiftCards from './ShiftCards';

const { shifts } = reportFixture();

it('shows each shift total and marks the most profitable', () => {
    render(<ShiftCards report={currencyFixture()} shifts={shifts} mode="gross" category="all" />);

    const second = screen.getByRole('article', { name: 'Shift 2' });
    expect(second).toHaveTextContent('$350.00');
    expect(second).toHaveTextContent('Most profitable');
    expect(second).toHaveTextContent('4 sales');
    expect(screen.getByRole('article', { name: 'Shift 1' })).not.toHaveTextContent('Most profitable');
});

it('marks every tied shift', () => {
    render(<ShiftCards report={currencyFixture({ most_profitable: [1, 2] })} shifts={shifts} mode="gross" category="all" />);

    expect(screen.getAllByText('Most profitable')).toHaveLength(2);
});

it('marks nothing when nothing sold', () => {
    render(<ShiftCards report={currencyFixture({ most_profitable: [] })} shifts={shifts} mode="gross" category="all" />);

    expect(screen.queryByText('Most profitable')).toBeNull();
});

it('follows the chosen amount and category', () => {
    render(<ShiftCards report={currencyFixture()} shifts={shifts} mode="net" category="tips" />);

    const second = screen.getByRole('article', { name: 'Shift 2' });
    expect(second).toHaveTextContent('$40.00');
    expect(second).toHaveTextContent('1 sale');
});
```

`resources/js/components/SyncStatus.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react';
import { reportFixture } from '../test/fixtures';
import SyncStatus from './SyncStatus';

const { sync } = reportFixture();
const zone = 'America/New_York';

it('shows the last sync in New York time and the API use', () => {
    render(<SyncStatus sync={sync} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent(/Last synced Dec 11, 2026, 9:55 AM/);
    expect(screen.getByRole('status')).toHaveTextContent('120 requests, 30 credits');
    expect(screen.queryByText(/out of date/)).toBeNull();
});

it('warns when the data is stale', () => {
    render(<SyncStatus sync={{ ...sync, is_stale: true }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent('Data may be out of date');
});

it('says when syncing is paused', () => {
    render(<SyncStatus sync={{ ...sync, is_stale: true, paused_until: '2026-12-11T16:00:00+00:00' }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent(/Sync paused until Dec 11, 2026, 11:00 AM/);
});

it('counts accounts that fail to sync', () => {
    render(<SyncStatus sync={{ ...sync, failing_accounts: 2 }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent('2 accounts failing to sync');
});
```

**Step 2: Run them to see them fail**

```bash
./vendor/bin/sail npm test -- resources/js/components
```

Expected: FAIL — `Failed to resolve import "./ShiftTable"` (and the others).

**Step 3: Minimal implementation**

`resources/js/components/ViewControls.tsx`:

```tsx
import type { Mode } from '../api/report';
import { CATEGORY_LABELS, type CategoryFilter } from '../lib/format';

interface Props {
    mode: Mode;
    category: CategoryFilter;
    onModeChange: (mode: Mode) => void;
    onCategoryChange: (category: CategoryFilter) => void;
}

const MODES: { value: Mode; label: string }[] = [
    { value: 'gross', label: 'Gross' },
    { value: 'net', label: 'Net' },
];

export default function ViewControls({ mode, category, onModeChange, onCategoryChange }: Props) {
    return (
        <div className="flex flex-wrap items-center gap-3 text-sm">
            <div role="group" aria-label="Amount" className="inline-flex rounded-md border border-slate-300 bg-white p-0.5">
                {MODES.map(({ value, label }) => (
                    <button
                        key={value}
                        type="button"
                        aria-pressed={mode === value}
                        onClick={() => onModeChange(value)}
                        className={`rounded px-3 py-1 font-medium ${mode === value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}
                    >
                        {label}
                    </button>
                ))}
            </div>
            <label htmlFor="category" className="text-slate-600">
                Category
            </label>
            <select
                id="category"
                value={category}
                onChange={(event) => onCategoryChange(event.target.value as CategoryFilter)}
                className="rounded-md border border-slate-300 bg-white px-2 py-1"
            >
                <option value="all">All sales</option>
                {Object.entries(CATEGORY_LABELS).map(([value, label]) => (
                    <option key={value} value={value}>
                        {label}
                    </option>
                ))}
            </select>
        </div>
    );
}
```

`resources/js/components/ShiftCards.tsx`:

```tsx
import type { CurrencyReport, Mode, ShiftInfo } from '../api/report';
import { amountOf, formatMoney, salesOf, shiftKey, type CategoryFilter } from '../lib/format';

interface Props {
    report: CurrencyReport;
    shifts: ShiftInfo[];
    mode: Mode;
    category: CategoryFilter;
}

export default function ShiftCards({ report, shifts, mode, category }: Props) {
    return (
        <div className="grid gap-4 sm:grid-cols-3">
            {shifts.map((shift) => {
                const totals = report.shift_totals[shiftKey(shift.id)];
                const best = report.most_profitable.includes(shift.id);
                const sales = salesOf(totals, category);

                return (
                    <article
                        key={shift.id}
                        aria-label={`Shift ${shift.id}`}
                        className={`rounded-lg border bg-white p-4 shadow-sm ${best ? 'border-emerald-500 ring-1 ring-emerald-500' : 'border-slate-200'}`}
                    >
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-sm font-medium text-slate-600">
                                Shift {shift.id} · {shift.hours}
                            </h2>
                            {best && (
                                <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-700">
                                    Most profitable
                                </span>
                            )}
                        </div>
                        <p className="mt-2 text-2xl font-semibold tabular-nums">
                            {formatMoney(amountOf(totals, mode, category), report.currency)}
                        </p>
                        <p className="text-xs text-slate-500">
                            {sales} {sales === 1 ? 'sale' : 'sales'}
                        </p>
                    </article>
                );
            })}
        </div>
    );
}
```

`resources/js/components/ShiftTable.tsx`:

```tsx
import { useMemo, useState } from 'react';
import type { CurrencyReport, Mode, ShiftInfo } from '../api/report';
import { amountOf, formatMoney, shiftKey, type CategoryFilter } from '../lib/format';

interface Props {
    report: CurrencyReport;
    shifts: ShiftInfo[];
    mode: Mode;
    category: CategoryFilter;
}

export default function ShiftTable({ report, shifts, mode, category }: Props) {
    const [descending, setDescending] = useState(true);

    const rows = useMemo(
        () =>
            [...report.models].sort((a, b) => {
                const difference = amountOf(a.total, mode, category) - amountOf(b.total, mode, category);
                return descending ? -difference : difference;
            }),
        [report.models, mode, category, descending],
    );

    const money = (cents: number) => formatMoney(cents, report.currency);
    const cell = 'px-4 py-2 text-right tabular-nums';

    return (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white shadow-sm">
            <table className="min-w-full text-sm">
                <thead className="bg-slate-50 text-slate-600">
                    <tr>
                        <th scope="col" className="px-4 py-2 text-left font-medium">
                            Model
                        </th>
                        {shifts.map((shift) => (
                            <th key={shift.id} scope="col" className="px-4 py-2 text-right font-medium">
                                Shift {shift.id}
                            </th>
                        ))}
                        <th scope="col" className="px-4 py-2 text-right font-medium" aria-sort={descending ? 'descending' : 'ascending'}>
                            <button type="button" onClick={() => setDescending((value) => !value)} className="font-medium hover:underline">
                                Total {descending ? '↓' : '↑'}
                            </button>
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                    {rows.map((model) => (
                        <tr key={model.account_id}>
                            <th scope="row" className="px-4 py-2 text-left font-normal">
                                {model.name}
                                {model.has_sync_error && (
                                    <span title="Last sync failed" className="ml-2 text-amber-600">
                                        ⚠
                                    </span>
                                )}
                            </th>
                            {shifts.map((shift) => (
                                <td key={shift.id} className={cell}>
                                    {money(amountOf(model.shifts[shiftKey(shift.id)], mode, category))}
                                </td>
                            ))}
                            <td className={`${cell} font-semibold`}>{money(amountOf(model.total, mode, category))}</td>
                        </tr>
                    ))}
                </tbody>
                <tfoot className="bg-slate-50 font-semibold">
                    <tr>
                        <th scope="row" className="px-4 py-2 text-left">
                            All models
                        </th>
                        {shifts.map((shift) => (
                            <td key={shift.id} className={cell}>
                                {money(amountOf(report.shift_totals[shiftKey(shift.id)], mode, category))}
                            </td>
                        ))}
                        <td className={cell}>{money(amountOf(report.total, mode, category))}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    );
}
```

`resources/js/components/SyncStatus.tsx`:

```tsx
import type { SyncInfo } from '../api/report';
import { formatTime } from '../lib/format';

interface Props {
    sync: SyncInfo;
    timeZone: string;
}

export default function SyncStatus({ sync, timeZone }: Props) {
    return (
        <div
            role="status"
            className={`flex flex-wrap gap-x-3 gap-y-1 rounded-md px-3 py-2 text-sm ${sync.is_stale ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-600'}`}
        >
            <span>Last synced {formatTime(sync.last_synced_at, timeZone)}</span>
            {sync.is_stale && (
                <span className="font-semibold">
                    {sync.paused_until ? `Sync paused until ${formatTime(sync.paused_until, timeZone)}` : 'Data may be out of date'}
                </span>
            )}
            {sync.failing_accounts > 0 && <span>{sync.failing_accounts} accounts failing to sync</span>}
            <span className="text-slate-500">
                API use, last 24 h: {sync.requests_24h} requests, {sync.credits_24h} credits
            </span>
        </div>
    );
}
```

`resources/js/components/ErrorBanner.tsx`:

```tsx
interface Props {
    hasData: boolean;
    retrying: boolean;
    onRetry: () => void;
}

export default function ErrorBanner({ hasData, retrying, onRetry }: Props) {
    return (
        <div role="alert" className="flex items-center justify-between gap-4 rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">
            <span>{hasData ? 'Could not refresh the report. Showing the last good data.' : 'Could not load the report.'}</span>
            <button
                type="button"
                onClick={onRetry}
                disabled={retrying}
                className="rounded-md bg-red-600 px-3 py-1 font-medium text-white disabled:opacity-50"
            >
                Retry
            </button>
        </div>
    );
}
```

`resources/js/components/CurrencySection.tsx`:

```tsx
import type { CurrencyReport, Mode, ShiftInfo } from '../api/report';
import type { CategoryFilter } from '../lib/format';
import ShiftCards from './ShiftCards';
import ShiftTable from './ShiftTable';

interface Props {
    report: CurrencyReport;
    shifts: ShiftInfo[];
    mode: Mode;
    category: CategoryFilter;
    showCurrency: boolean;
}

export default function CurrencySection({ report, shifts, mode, category, showCurrency }: Props) {
    return (
        <section aria-label={`Sales in ${report.currency}`} className="space-y-4">
            {showCurrency && <h2 className="text-lg font-semibold">{report.currency}</h2>}
            {report.total.sales === 0 && (
                <p className="rounded-md bg-white p-4 text-slate-600 shadow-sm">No sales in this window yet.</p>
            )}
            <ShiftCards report={report} shifts={shifts} mode={mode} category={category} />
            <ShiftTable report={report} shifts={shifts} mode={mode} category={category} />
        </section>
    );
}
```

**Step 4: Run tests, types and lint**

```bash
./vendor/bin/sail npm test -- resources/js/components
./vendor/bin/sail npm run typecheck
./vendor/bin/sail npm run lint
```

Expected: PASS, no type or lint errors.

**Step 5: Commit**

```bash
git add resources/js/components
git commit -m "feat: add shift cards, model table, sync status and view controls"
```

---

### Task 29: Report page

**Files:**
- Create: `resources/js/pages/ReportPage.tsx`, `resources/js/pages/ReportPage.test.tsx`
- Modify: `resources/js/App.tsx`, `resources/js/App.test.tsx`

**Step 1: Write the failing tests**

`resources/js/pages/ReportPage.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ShiftReport } from '../api/report';
import { currencyFixture, reportFixture, totals } from '../test/fixtures';
import ReportPage from './ReportPage';

function renderPage() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <ReportPage />
        </QueryClientProvider>,
    );

    return client;
}

function respondWith(...answers: Array<ShiftReport | 'error'>) {
    const fetchMock = vi.fn();
    for (const answer of answers) {
        fetchMock.mockResolvedValueOnce(
            answer === 'error'
                ? new Response('Server Error', { status: 500 })
                : new Response(JSON.stringify({ data: answer }), { status: 200, headers: { 'Content-Type': 'application/json' } }),
        );
    }
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

const lastCell = (name: RegExp) => within(screen.getByRole('row', { name })).getAllByRole('cell').at(-1);

afterEach(() => vi.unstubAllGlobals());

it('shows the shift cards, the model table and the sync status', async () => {
    respondWith(reportFixture());
    renderPage();

    expect(await screen.findByRole('article', { name: 'Shift 2' })).toHaveTextContent('Most profitable');
    expect(lastCell(/^Ava/)).toHaveTextContent('$400.00');
    expect(screen.getByRole('status')).toHaveTextContent('Last synced');
});

it('switches to net and filters by category without another request', async () => {
    const fetchMock = respondWith(reportFixture());
    renderPage();
    await screen.findByRole('row', { name: /^Ava/ });

    await userEvent.click(screen.getByRole('button', { name: 'Net' }));
    expect(lastCell(/^Ava/)).toHaveTextContent('$320.00');

    await userEvent.selectOptions(screen.getByLabelText('Category'), 'tips');
    expect(lastCell(/^Ava/)).toHaveTextContent('$80.00');
    expect(fetchMock).toHaveBeenCalledTimes(1);
});

it('says so when nothing sold', async () => {
    const quiet = currencyFixture({ most_profitable: [], total: totals(), shift_totals: { '1': totals(), '2': totals(), '3': totals() } });
    respondWith(reportFixture({ currencies: [quiet] }));
    renderPage();

    expect(await screen.findByText('No sales in this window yet.')).toBeInTheDocument();
    expect(screen.queryByText('Most profitable')).toBeNull();
});

it('shows an error with a retry button, then the report after retrying', async () => {
    respondWith('error', reportFixture());
    renderPage();

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load the report.');
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }));

    expect(await screen.findByRole('row', { name: /^Ava/ })).toBeInTheDocument();
});

it('keeps the last good report on screen when a refresh fails', async () => {
    respondWith(reportFixture(), 'error');
    const client = renderPage();
    await screen.findByRole('row', { name: /^Ava/ });

    await act(async () => {
        await client.refetchQueries({ queryKey: ['report'] });
    });

    expect(await screen.findByRole('alert')).toHaveTextContent('Showing the last good data.');
    expect(screen.getByRole('row', { name: /^Ava/ })).toBeInTheDocument();
});
```

Replace `resources/js/App.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react';
import App from './App';
import { reportFixture } from './test/fixtures';

afterEach(() => vi.unstubAllGlobals());

it('shows the report title and loads the report', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: reportFixture() }))));

    render(<App />);

    expect(screen.getByRole('heading', { name: 'Shift Sales Report' })).toBeInTheDocument();
    expect(await screen.findByRole('row', { name: /^Ava/ })).toBeInTheDocument();
});
```

**Step 2: Run them to see them fail**

```bash
./vendor/bin/sail npm test
```

Expected: FAIL — `Failed to resolve import "./ReportPage"` and the App test cannot find the Ava row.

**Step 3: Minimal implementation**

`resources/js/pages/ReportPage.tsx`:

```tsx
import { useState } from 'react';
import type { Mode } from '../api/report';
import CurrencySection from '../components/CurrencySection';
import ErrorBanner from '../components/ErrorBanner';
import SyncStatus from '../components/SyncStatus';
import ViewControls from '../components/ViewControls';
import { useReport } from '../hooks/useReport';
import type { CategoryFilter } from '../lib/format';

export default function ReportPage() {
    const { data, error, isPending, isFetching, refetch } = useReport();
    const [mode, setMode] = useState<Mode>('gross');
    const [category, setCategory] = useState<CategoryFilter>('all');

    return (
        <main className="mx-auto max-w-6xl space-y-6 p-4 sm:p-6">
            <header className="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-semibold">Shift Sales Report</h1>
                    {data && (
                        <p className="text-sm text-slate-500">
                            Shift dates {data.window.first_date} to {data.window.last_date}, New York time
                        </p>
                    )}
                </div>
                <ViewControls mode={mode} category={category} onModeChange={setMode} onCategoryChange={setCategory} />
            </header>

            {error && <ErrorBanner hasData={data !== undefined} retrying={isFetching} onRetry={() => void refetch()} />}
            {isPending && <p className="text-slate-500">Loading report…</p>}

            {data && (
                <>
                    <SyncStatus sync={data.sync} timeZone={data.window.timezone} />
                    {data.currencies.map((report) => (
                        <CurrencySection
                            key={report.currency}
                            report={report}
                            shifts={data.shifts}
                            mode={mode}
                            category={category}
                            showCurrency={data.currencies.length > 1}
                        />
                    ))}
                </>
            )}
        </main>
    );
}
```

Replace `resources/js/App.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import ReportPage from './pages/ReportPage';

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: 1 } } });

export default function App() {
    return (
        <QueryClientProvider client={queryClient}>
            <ReportPage />
        </QueryClientProvider>
    );
}
```

**Step 4: Run all front-end checks**

```bash
make test-js
```

Expected: PASS.

**Step 5: Look at it**

Seed a few sales (`./vendor/bin/sail artisan tinker` → `App\Models\Sale::factory()->count(40)->create();`), open `http://localhost`, and check the page at laptop width and at 375 px wide (browser dev tools): cards stack, the table scrolls sideways, nothing overlaps. Then `./vendor/bin/sail artisan migrate:fresh` to clear the seed.

**Step 6: Commit**

```bash
git add resources/js
git commit -m "feat: add the report page with gross/net and category views"
```

---

## Phase I — Proof and hand-over (U9)

### Task 30: `sales:verify` — compare stored totals with the free analytics

**Files:**
- Create: `app/Services/Verification/SalesVerificationService.php`, `VerificationResult.php`, `Mismatch.php`, `app/Console/Commands/VerifySalesCommand.php`
- Modify: `app/Repositories/SaleRepository.php`
- Test: `tests/Feature/Console/VerifySalesCommandTest.php`

**Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\Models\Sale;
use App\Services\Verification\SalesVerificationService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    fakeFansApi()->addAccount('acct_a', 'Ava')
        ->addSale('acct_a', 'a1', '2026-12-05 12:00', grossCents: 1000)
        ->addSale('acct_a', 'a2', '2026-12-06 12:00', grossCents: 2000, type: 'tip', status: 'undo')
        ->addSale('acct_a', 'today', '2026-12-11 12:00', grossCents: 500);
    $this->artisan('sales:sync');
});

it('checks only whole UTC days the stored data fully covers', function () {
    expect(app(SalesVerificationService::class)->completeDays(now()))->toEqual(new DateRange('2026-11-13', '2026-12-10'));
});

it('reports a match when stored totals equal the free analytics, reversed sales included', function () {
    $this->artisan('sales:verify')
        ->expectsOutput('All 1 account(s) match the fansapi analytics for 2026-11-13 to 2026-12-10.')
        ->assertSuccessful();
});

it('lists the account and type that differ', function () {
    Sale::query()->where('external_id', 'a2')->delete();

    $this->artisan('sales:verify')
        ->expectsTable(['Account', 'Type', 'Stored (sales / gross)', 'fansapi (sales / gross)'], [['Ava', 'tip', '0 / 0.00', '1 / 20.00']])
        ->assertFailed();
});
```

**Step 2: Run it to see it fail**

```bash
./vendor/bin/sail test tests/Feature/Console/VerifySalesCommandTest.php
```

Expected: FAIL — `Target class [App\Services\Verification\SalesVerificationService] does not exist`.

**Step 3: Repository query**

Add to `SaleRepository` (with `use App\Domain\DateRange; use App\FansApi\Data\TypeTotals; use App\Models\Account;`):

```php
    /** @return array<string, TypeTotals> per raw type, reversed sales included, to match the fansapi analytics (A12) */
    public function totalsByType(Account $account, DateRange $range): array
    {
        return Sale::query()
            ->where('account_id', $account->id)
            ->where('sold_at', '>=', $range->startsAt())
            ->where('sold_at', '<', $range->endsBefore())
            ->groupBy('type')
            ->selectRaw('type, count(*) as sales, sum(gross_cents) as gross, sum(net_cents) as net')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [(string) $row->type => new TypeTotals((int) $row->sales, (int) $row->gross, (int) $row->net)])
            ->all();
    }
```

**Step 4: Service, result objects and command**

`app/Services/Verification/Mismatch.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\FansApi\Data\TypeTotals;

final readonly class Mismatch
{
    public function __construct(
        public string $account,
        public string $type,
        public TypeTotals $stored,
        public TypeTotals $reported,
    ) {}
}
```

`app/Services/Verification/VerificationResult.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Domain\DateRange;

final readonly class VerificationResult
{
    /** @param list<Mismatch> $mismatches */
    public function __construct(
        public DateRange $range,
        public int $accountsChecked,
        public array $mismatches,
    ) {}
}
```

`app/Services/Verification/SalesVerificationService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Domain\DateRange;
use App\Domain\ShiftClock;
use App\FansApi\Data\TypeTotals;
use App\FansApi\FansApi;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use Carbon\CarbonImmutable;

/** Proves the stored numbers against fansapi's own free analytics, per account and type. Spends no credits. */
final class SalesVerificationService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SaleRepository $sales,
        private readonly ShiftClock $clock,
    ) {}

    public function verify(CarbonImmutable $now): VerificationResult
    {
        $range = $this->completeDays($now);
        $accounts = $this->accounts->syncable();
        $mismatches = [];

        foreach ($accounts as $account) {
            $reported = $this->api->totalsByType($account->external_id, $range);
            $stored = $this->sales->totalsByType($account, $range);

            foreach (array_unique([...array_keys($reported), ...array_keys($stored)]) as $type) {
                $ours = $stored[$type] ?? new TypeTotals(0, 0, 0);
                $theirs = $reported[$type] ?? new TypeTotals(0, 0, 0);

                if (! $ours->equals($theirs)) {
                    $mismatches[] = new Mismatch($account->display_name, (string) $type, $ours, $theirs);
                }
            }
        }

        return new VerificationResult($range, $accounts->count(), $mismatches);
    }

    /** Whole UTC days the stored data fully covers: from the day after the window opens through yesterday. */
    public function completeDays(CarbonImmutable $now): DateRange
    {
        $firstDate = $this->clock->window($now, config()->integer('fansapi.report_days'))->firstDate;

        return new DateRange(
            CarbonImmutable::parse($firstDate, 'UTC')->addDay()->format('Y-m-d'),
            $now->utc()->subDay()->format('Y-m-d'),
        );
    }
}
```

`app/Console/Commands/VerifySalesCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\FansApi\Data\TypeTotals;
use App\Services\Verification\Mismatch;
use App\Services\Verification\SalesVerificationService;
use Illuminate\Console\Command;

final class VerifySalesCommand extends Command
{
    protected $signature = 'sales:verify';

    protected $description = 'Compare stored sales per account and type with the free fansapi analytics (no credits)';

    public function handle(SalesVerificationService $verifier): int
    {
        $result = $verifier->verify(now());
        $period = "{$result->range->from} to {$result->range->to}";

        if ($result->mismatches === []) {
            $this->info("All {$result->accountsChecked} account(s) match the fansapi analytics for {$period}.");

            return self::SUCCESS;
        }

        $this->error(count($result->mismatches)." difference(s) for {$period}:");
        $this->table(
            ['Account', 'Type', 'Stored (sales / gross)', 'fansapi (sales / gross)'],
            array_map(fn (Mismatch $m) => [$m->account, $m->type, self::describe($m->stored), self::describe($m->reported)], $result->mismatches),
        );

        return self::FAILURE;
    }

    private static function describe(TypeTotals $totals): string
    {
        return sprintf('%d / %s', $totals->sales, number_format($totals->grossCents / 100, 2, '.', ''));
    }
}
```

**Step 5: Run the test, then the whole suite**

```bash
./vendor/bin/sail test tests/Feature/Console/VerifySalesCommandTest.php
make check
```

Expected: PASS; `make check` green.

**Step 6: Commit**

```bash
git add app/Services/Verification app/Console/Commands/VerifySalesCommand.php app/Repositories/SaleRepository.php tests/Feature/Console/VerifySalesCommandTest.php
git commit -m "feat: verify stored totals against the free fansapi analytics"
```

---

### Task 31: Live run, measured cost, README and video outline

This is the only task that spends real credits. Budget: stop and ask before any step would pass 500 requests. Expected total: about 250 credits for the backfill (18,900 sales at 100 per page, plus one page per account).

**Files:**
- Create: `README.md`, `docs/video-outline.md`

**Step 1: Key and services**

Copy the key from `.env.local` into `.env` (`FANSAPI_KEY=`), then:

```bash
make up
./vendor/bin/sail artisan tinker --execute="echo config('fansapi.key') ? 'key set' : 'key missing';"
```

Expected: `key set`. Never print the key itself.

**Step 2: Dry run on two accounts**

```bash
./vendor/bin/sail artisan accounts:refresh
./vendor/bin/sail psql -c "select external_id, display_name from accounts order by id limit 2;"
```

Put those two ids in `.env` as `FANSAPI_ACCOUNTS=acct_x,acct_y`, then:

```bash
./vendor/bin/sail artisan config:clear
./vendor/bin/sail artisan accounts:refresh
./vendor/bin/sail artisan sales:sync
```

Watch `http://localhost/horizon` until the two jobs finish, then:

```bash
./vendor/bin/sail psql -c "select kind, outcome, count(*) runs, sum(requests) requests, sum(credits_used) credits, sum(rows_upserted) rows from sync_runs group by 1, 2 order by 1, 2;"
./vendor/bin/sail artisan sales:verify
```

Expected: two backfill runs succeeded, credits equal to pages fetched, `sales:verify` reports a match. Open `http://localhost` and check the two models.

**Step 3: Full backfill with a mid-run interruption**

Clear `FANSAPI_ACCOUNTS=` in `.env`, then:

```bash
./vendor/bin/sail artisan config:clear
./vendor/bin/sail artisan accounts:refresh
./vendor/bin/sail artisan sales:sync
```

While Horizon shows jobs running (within the first minute), stop and restart the worker:

```bash
./vendor/bin/sail stop horizon
./vendor/bin/sail start horizon
```

Jobs that were running are handed out again after `REDIS_QUEUE_RETRY_AFTER` (330 s) and resume at their saved page. When the queue is empty:

```bash
./vendor/bin/sail psql -c "select kind, outcome, count(*) runs, sum(requests) requests, sum(credits_used) credits, sum(rows_upserted) rows from sync_runs group by 1, 2 order by 1, 2;"
./vendor/bin/sail artisan sales:verify
```

Expected: about 96 succeeded backfill runs (some accounts show an extra failed or rate-limited run from the interruption), total credits near 250 and under 500, and `sales:verify` matches every account. If credits approach 500, stop the worker and ask before continuing.

**Step 4: Quiet and normal cycles**

```bash
./vendor/bin/sail artisan sales:sync
```

Run it again two minutes later and note the queued count and the new `sync_runs` rows. Then leave the `scheduler` container running for at least two hours and record per-cycle cost:

```bash
./vendor/bin/sail psql -c "select date_trunc('hour', started_at) hour, kind, count(*) runs, sum(requests) requests, sum(credits_used) credits from sync_runs where started_at > now() - interval '3 hours' group by 1, 2 order by 1, 2;"
```

**Step 5: Write `README.md`**

Fill every `⟨…⟩` with the numbers measured in Steps 2–4.

````markdown
# Shift Sales Report

Sales for the past 30 days for every connected OnlyFans model, split into the three New York chatter shifts, refreshed every 15 minutes from fansapi.com. Built for the Elite Only developer task.

## Run it

Needs Docker only.

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" -w /var/www/html laravelsail/php84-composer:latest composer install --ignore-platform-reqs
cp .env.example .env          # then set FANSAPI_KEY
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
make up
./vendor/bin/sail artisan sales:sync
```

The report is at http://localhost and the queue dashboard at http://localhost/horizon. From then on the `scheduler` container runs a sync every 15 minutes.

| Command | What it does | API cost |
|---|---|---|
| `sales:sync` | One cycle: free change detection, then one queued sync per account that changed | 1 free request when nothing changed |
| `sales:sync --account=acct_… --kind=reconcile` | Re-read one account's whole window | 1 credit per 100 sales |
| `sales:sync --resume` | Clear an out-of-credits pause | none |
| `accounts:refresh` | Reload names, authentication and scope (runs daily) | 1 request |
| `sales:verify` | Compare stored totals per account and type with fansapi's free analytics | free |
| `make check` | Style, static analysis, PHP, architecture and front-end tests, build | none |

## How it works

1. Every 15 minutes `sales:sync` asks fansapi's free summary endpoint for all accounts in one call and compares it with what the last successful syncs recorded. If nothing changed, the cycle ends there: no paid request.
2. If something changed, one free call per account finds which accounts moved. Only those get a sync job, and only a changed refund or dispute count triggers a full re-read.
3. A job reads the account's transactions newest first, 100 per page, from two hours before its newest stored sale. Each page and the position reached are saved in one database transaction, so a retry continues from the failed page.
4. Each sale gets its shift and shift date once, when it is stored. The report is one grouped query over those columns, cached until the next sync.

## Design decisions

- **Shifts follow New York wall-clock time** through daylight saving. Shift 3 (9pm–5am) belongs to the date it starts, so a sale at 2am counts for the previous day. On the two clock-change nights the overnight shift is 7 or 9 hours long and is reported as is.
- **Sales means gross**: the API's `amount`, what the fan paid before fansapi's 20% fee (VAT excluded). Net is shown beside it. "Most profitable" ranks shifts by gross over the whole 30 days, breaks ties with net, and shows every shift still tied.
- **Each sale is stored once.** A unique index on account and transaction id plus an upsert makes every fetch repeatable; a status change (payout, refund) updates the row. Refunded and charged-back sales (`undo`) are left out of every total.
- **Nothing is lost on failure.** The newest-sale watermark only moves after a full walk succeeds; the page position is saved with each page; every incremental read overlaps the last one by two hours. Rate limits make the job wait, temporary errors retry three times (10 s, 60 s, 5 min), an expired account session skips that account, and running out of credits pauses all syncing for an hour.
- **Fewest paid requests.** fansapi's analytics endpoints cost nothing and show a new sale within 45 seconds (measured). They decide which accounts to pay for. Once a day the analytics range moves and every account gets one normal sync as a safety net.
- **Layers.** Controller, commands and job only call services. Services hold the rules. Repositories are the only code that queries the database. One interface hides the API, so tests use an in-memory fake. A Pest architecture test enforces this.
- **Privacy.** Fan names, usernames and message text never leave the API client. The API key lives only in `.env`.

## Measured API cost (⟨date⟩)

| | Requests | Credits |
|---|---|---|
| First backfill: 96 accounts, ⟨n⟩ sales | ⟨x⟩ | ⟨y⟩ |
| Quiet 15-minute cycle | 1 | 0 |
| Busy 15-minute cycle (⟨k⟩ accounts sold) | ⟨1 + 96 + k⟩ | ⟨k⟩ |
| One day, measured over ⟨h⟩ hours, extrapolated | ⟨r⟩ | ⟨c⟩ |
| Plain polling of every account every 15 minutes, for comparison | ~9,200 | ~9,200 |

`sales:verify` matched all ⟨96⟩ accounts on ⟨date⟩.

## Assumptions

- "A few connected models" is read as the 96 accounts connected to the team we were given. Set `FANSAPI_ACCOUNTS=acct_…,acct_…` to narrow it.
- API behaviour was tested live before building (`docs/research/live-contract.md`): `limit` tops out at 100; `startDate` is UTC and inclusive; the page cursor is inclusive (repeats possible, never skips); statuses are `loading`, `done` and `undo`; `amount` excludes VAT; the analytics read whole UTC days and include reversed sales.

## Limits

- No login: meant to run locally. A public deployment would need authentication in front of it.
- Reports per model, not per chatter: the API attributes sales to accounts.
- No currency conversion: each currency is reported on its own (every sale seen so far was USD).
- The chargebacks endpoint is not called; reversals arrive as a status change on the original sale.

## Tests

`make check` runs Pint, Larastan, the Pest suite (unit, feature against PostgreSQL, architecture) and the Vitest suite. No test calls the real API.
````

**Step 6: Write `docs/video-outline.md`**

```markdown
# Video outline (5–10 minutes)

1. **The report (1 min).** Three shift cards with the most profitable marked, the model table sorted by total, gross/net switch, category filter, sync status line with last sync and API use.
2. **The problem in one breath (30 s).** Three New York shifts, 30 days, every 15 minutes, paid API, exactly-once.
3. **A sync cycle (1.5 min).** Run `sales:sync` in a quiet moment: one free request, nothing queued. Show `sync_runs`. Show a cycle with sales: only those accounts get a job in Horizon.
4. **Failure and recovery (1.5 min).** Stop Horizon mid-backfill, restart it, show the job resuming at its saved page, then `sales:verify` matching every account.
5. **Request cost (1 min).** The README table: backfill, quiet cycle, a day, against plain polling.
6. **Code tour (2–3 min).** `ShiftClock` and its daylight-saving tests; `AccountSyncService::walk` and the one-transaction page save; `ChangeDetectionService::decide`; the report query; the architecture test that keeps the layers apart.
7. **Wrap-up (30 s).** Assumptions (96 accounts, gross as headline) and what I would do next (webhooks for lower latency, auth for a hosted version).
```

**Step 7: Final checks**

```bash
make check
git grep -n -I -E 'ofapi_[A-Za-z0-9]+' || echo "no API key in tracked files"
git grep -n -I -E '@(gmail|yahoo|outlook|icloud|hotmail)\.' || echo "no personal email addresses"
git status --short
```

Expected: checks pass; both greps print their "no …" line; `.env` and `.env.local` do not appear in `git status`.

**Step 8: Commit**

```bash
git add README.md docs/video-outline.md
git commit -m "docs: add README with measured API cost, design decisions and video outline"
```

Recording the video and sending the repository are Sahak's steps.

---

## Verification contract

| Check | Command | Proves |
|---|---|---|
| Backend tests | `make test` | Tasks 3–25, 30 |
| Layer boundaries | `./vendor/bin/sail test tests/Arch` | Task 26 |
| Style and static analysis | `make lint` | Code quality gate |
| Front end | `make test-js` | Tasks 2, 27–29 |
| Everything | `make check` (CI runs the same) | Definition of done |
| Idempotency | `sales:sync` twice, report unchanged | R10 |
| Recovery | stop Horizon mid-backfill, restart, `sales:verify` | R11 |
| Request cost | `sync_runs` totals after backfill and two hours of cycles | R12 |
| Live correctness | `sales:verify` | R1, R5 |

## Definition of done

- Every task's tests pass and `make check` is green locally and in CI.
- A fresh clone runs with the README's commands after setting `FANSAPI_KEY`.
- `sales:verify` matches every live account, and the README's cost table matches `sync_runs`.
- No tracked file contains an API key, a fan name or a model's email address.
- No dead code: every class is used, the probe scripts and samples stay out of the repository.
- The video outline matches what the app does.
