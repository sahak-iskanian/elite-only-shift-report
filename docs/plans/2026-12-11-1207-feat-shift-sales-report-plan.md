---
title: Shift Sales Report - Plan
type: feat
date: 2026-12-11
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Shift Sales Report - Plan

## Goal Capsule

- **Objective:** A manager at Elite Only can open one page and trust it: sales for the past 30 days per model and per shift, totals per shift, and the most profitable shift, never more than about 15 minutes old, with every sale counted exactly once.
- **Means:** A Laravel app that syncs fansapi.com transactions into PostgreSQL through idempotent Horizon jobs and serves one aggregated report to a React page (KTD1, KTD2, KTD3).
- **Authority:** `docs/research/original-task.md` is the product source. Where this plan and the task disagree, the task wins. Live API behaviour (U2) overrides the public docs.
- **Execution profile:** New repository, one implementer, no pull requests. Each unit lands as one commit on `main`, in U-ID order.
- **Stop conditions:** Stop and ask before spending more than 500 API requests in one command, before syncing more accounts than the configured scope, and if U2 disproves A9.
- **Who finishes:** The implementer builds U1–U9. Sahak records the video and sends the repository to Elite Only.

---

## Product Contract

### Summary

Build a small Laravel and React app that pulls 30 days of sales for the connected OnlyFans models from fansapi.com, assigns each sale to one of three New York shifts, and shows sales per model per shift, totals per shift and the most profitable shift. New sales arrive every 15 minutes through a sync that retries safely, never double-counts, and uses as few paid API requests as it can.

### Problem Frame

Elite Only has chatters working three shifts. They cannot see how much each shift sells. This is their developer test, judged in this order: correct numbers, reliability, number of API requests, code quality, and how clearly the video explains it. The API is paid per request.

### Key Decisions

- **Gross is the headline, net is shown beside it.** "Sales" means what fans paid. Governs R3, R5.
- **"EST" means New York time.** Shifts follow the wall clock through daylight saving. Governs R2.
- **The overnight shift belongs to the day it starts.** Governs R2.
- **"Most profitable shift" is a shift type over the whole window,** not one shift on one date. Governs R5.
- **The "few models" in the task are the 96 accounts connected to the team we were invited to.** The report covers all of them, because the task says "all sales from the connected models". An optional allow-list can narrow it. Governs R1.

### Requirements

**Data and scope**

- R1. The app holds every sale of every in-scope account for the report window. In-scope means every authenticated connected account, or only the accounts in the allow-list when one is configured.
- R2. Each sale belongs to exactly one shift and one shift date, decided from its UTC timestamp in the `America/New_York` zone: Shift 1 is 05:00–13:00, Shift 2 is 13:00–21:00, Shift 3 is 21:00–05:00. Intervals include their start and exclude their end. A Shift 3 sale after midnight belongs to the previous calendar date.
- R3. Each sale falls into one category: subscriptions (new and recurring), tips, PPV messages, or other. An unrecognised type counts as other and is never dropped.
- R15. A reversed sale (status `undo`) is left out of every total. Any other status counts as a sale.
- R4. The report window is the 30 most recent shift dates, including today's. It starts at 05:00 New York time on the oldest of those dates, so no shift in the window is partial except the one in progress.

**Report**

- R5. The report shows, for the window: sales per model per shift, total sales per shift, and the most profitable shift. Ranking uses gross; a tie on gross is broken by net; shifts still tied are all shown as most profitable. With no sales at all, the report says so and names no winner.
- R6. A model with no sales in the window still appears, with zeros.
- R7. Amounts in different currencies are never added together.
- R8. The page shows when data was last synced and marks it stale when the last successful sync is older than 30 minutes or the sync is paused.

**Sync**

- R9. New sales appear within 15 minutes of the API exposing them, without manual action.
- R10. A sale is stored once, however many times it is fetched. A change to a stored sale, such as a status change, updates that row.
- R11. A temporary API or OnlyFans failure is retried. After any failure or downtime, the next successful sync brings the data fully up to date with nothing lost.
- R12. After the first sync, a 15-minute cycle in which nothing sold costs no paid API request, and a cycle with sales pays only for the accounts that sold. The app records how many requests and credits every sync used and shows the totals.
- R13. A failure that retrying cannot fix stops the retries: an account that lost authentication is skipped until it is authenticated again, and an out-of-credits response pauses all syncing.

**Safety**

- R14. The API key never reaches the browser, the repository or the logs. Fan names, usernames and message text are not stored.

### Success Criteria

- For a sample account, the stored gross total for a date range equals the total computed from the API's own transaction pages for that range.
- Running any sync twice in a row changes no totals.
- Killing the queue worker mid-backfill and restarting it ends with the same totals as an uninterrupted run.
- For every in-scope account, the stored totals per type equal the API's own free analytics totals for the window.
- The README states the measured paid-request cost of the backfill and of a normal day, and the page shows the same numbers.

### Scope Boundaries

- No login or user accounts. The app is run locally for the assessment. Putting it on a public host would change this call.
- No webhooks. The task asks for a 15-minute update, and polling needs no public URL.
- No currency conversion.
- No per-chatter attribution. The API reports sales per account, not per chatter.
- The separate chargebacks endpoint is not called. A reversal is picked up only when the transaction's own status changes (R10). Evidence that reversals never appear on the transaction would change this call.
- No shift-length normalisation on daylight-saving days. The overnight shift is 7 or 9 hours twice a year and is reported as is.

#### Deferred to Follow-Up Work

- The optional AI chat persona with per-fan memory. It gets its own plan once the report is accepted.
- Webhook-driven sync (`transactions.new`) with a slower reconcile poll, which would cut request use at roster scale.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **One sync job, three windows.** A single job syncs one account from a start instant. Backfill uses the report window start, the 15-minute run uses the watermark minus a 2-hour overlap, and a reconcile re-reads the whole report window. One code path keeps the rules in one place.
- KTD2. **The database enforces "once".** A unique index on account and external transaction id, written with an upsert, makes every fetch repeatable. No application-level duplicate check exists to get out of step with it.
- KTD3. **Two markers per account.** A `watermark` holds the newest sale timestamp from the last fully completed walk and only ever moves after one. A `backfill_cursor` holds the next page marker and is saved in the same transaction as that page's rows. A retry resumes at the failed page, which matters because the API charges for every page, including failed upstream calls.
- KTD4. **Bound each run with `startDate` and the largest page size.** The API returns only rows from `startDate` on, 100 per page, so a run for an account with new sales is normally one request and a busy run stops when `hasMore` is false. The cursor is passed back unchanged.
- KTD5. **Shift and shift date are computed once, at write time, by one class.** They are stored on the row and indexed, so the report is a single grouped query. The rule lives in one value object used by both the sync and the report window.
- KTD6. **Money is stored as integer cents,** parsed from the API's decimal strings without floating point.
- KTD7. **Errors are classified once, in the API client.** Rate-limited, out of credits, account unauthenticated, and transient each map to one exception type, and the job decides what to do per type (R11, R13). Transient errors get three attempts with growing delays, because each attempt is paid.
- KTD8. **The account list is refreshed once a day,** not every cycle. Scope, names and authentication state change rarely, and a daily call keeps the quiet cycle at one request per account.
- KTD9. **One JSON endpoint feeds the page.** The React page polls it every minute. The response is cached and the cache is cleared when a sync run stores or changes a sale.
- KTD10. **Store only what the report needs.** Sale rows keep ids, amounts, currency, type, status and timestamps. The fan object and description are discarded at the client boundary (R14).
- KTD11. **Ask the free analytics first, pay only for accounts that changed.** The API has team-wide analytics calls that cost no credits (`docs/research/live-contract.md`). Each cycle makes one free call for all accounts and compares the per-type counts and totals, plus the refunded and disputed counts, with the last cycle's. Nothing changed means the cycle ends there. A change triggers one free call per account to find which ones moved, and only those get a paid transaction fetch. A changed refunded or disputed count triggers a reconcile for that account.
- KTD12. **A daily paid sweep is the safety net.** Once a day every account runs the normal incremental sync whether or not the analytics changed, so a lagging or wrong analytics answer can delay a sale by at most a day and can never lose one. Setting the sweep to every cycle turns the app back into plain polling, with one switch.
- KTD13. **Expected paid cost.** The backfill is about 250 requests for 18,900 sales. A normal day is at most one request per account per cycle that sold, plus 96 for the sweep, against about 9,200 a day for plain polling.

### High-Level Technical Design

Components and data flow:

```mermaid
flowchart TB
  S[Scheduler: every 15 min, daily sweep, daily account refresh] --> D[DetectChanges: free analytics, compare fingerprints]
  D -->|accounts that changed| Q[Redis queue via Horizon]
  Q --> J[SyncAccountSales job, one per account, never overlapping]
  J --> C[FansApi client: paging, error types, request counter]
  C --> API[(fansapi.com)]
  J --> SC[ShiftClock: shift and shift date]
  J --> DB[(PostgreSQL: accounts, sales, sync_runs)]
  DB --> R[ShiftReport query]
  R --> E[GET /api/report, cached]
  E --> UI[React report page]
```

One sync run for one account:

```mermaid
flowchart TB
  A[Start: account, start instant] --> B{Sync paused or account unauthenticated?}
  B -->|yes| Z[Record skipped run, stop]
  B -->|no| P[Fetch page from cursor]
  P -->|rate limited| RL[Release job for Retry-After, not a failure]
  P -->|transient error| T[Retry with delay, cursor unchanged]
  P -->|out of credits| X[Pause all syncing, stop]
  P -->|account unauthenticated| U[Mark account, stop]
  P -->|ok| W[One transaction: upsert rows, save next cursor, count request]
  W --> H{hasMore?}
  H -->|yes| P
  H -->|no| D[Advance watermark to newest sale seen, clear cursor, close run, clear report cache]
```

### Output Structure

```text
app/
  Domain/            ShiftClock, Shift, SaleCategory, Money
  FansApi/           FansApiClient, TransactionPage, TransactionData, exceptions
  Sync/              DetectChanges, SyncAccountSales job, SyncWindow, SyncGuard, RefreshAccounts
  Reports/           ShiftReport query, ShiftReportController
  Models/            Account, Sale, SyncRun
  Console/Commands/  fansapi:probe, sales:sync, sales:verify
database/migrations/
resources/js/        report page, components, api client, formatting
tests/Unit/ tests/Feature/ tests/Fixtures/fansapi/
docs/                plans/, research/
```

### Assumptions

Each assumption below is the working answer the build starts from. U2 tests the API ones against the live API and records the result in `docs/research/live-contract.md`; a different result changes only the named setting or unit.

**Scope**

- A1. The 96 connected accounts are the models Elite Only wants reported. The task mentions "a few", so the README states this assumption and the allow-list setting that narrows it. No code depends on the number.

**API behaviour, tested live on 2026-12-11** (details in `docs/research/live-contract.md`)

| ID | Assumption | Result |
|---|---|---|
| A2 | The response shape matches the docs. | Confirmed, with two extra fields the app ignores. |
| A3 | `limit=100` is accepted. | Confirmed; 100 is the maximum. |
| A4 | `startDate` is read as UTC. | Confirmed, and it is inclusive. |
| A5 | The page cursor can skip sales that share a second. | Corrected: the cursor is inclusive, so rows can repeat but are not skipped. KTD2 absorbs repeats. |
| A6 | Every status counts as a sale except a reversal. | Confirmed. Statuses are `loading` (payout pending), `done` and `undo`. Refunds and chargebacks both show as `undo`, which is the only reversal value. |
| A7 | `amount` is what the fan paid, VAT included. | Corrected: `amount` excludes VAT, the fee is 20% of it, and `net` is `amount` minus the fee. Gross sales is `amount`. |
| A8 | All sales are in USD. | Confirmed on the tested account. |
| A9 | A transaction's `id` never changes. | Held across four fetches. |
| A10 | The free analytics reflect a new sale within one cycle. | Confirmed. Five new sales each appeared within 45 seconds. |
| A11 | The analytics date range is read in UTC. | Confirmed: whole UTC days, both ends inclusive. |
| A12 | The API's analytics totals leave reversed sales out. | Corrected: they include `undo` sales. `sales:verify` compares against our totals with reversed sales added back. |

---

## Implementation Units

### U1. Project scaffold and quality gates

- **Goal:** A running Laravel app with PostgreSQL, Redis, Horizon, a scheduler and a React page, started with one command, with linting, static analysis and tests wired.
- **Requirements:** R14
- **Dependencies:** none
- **Files:** `composer.json`, `package.json`, `compose.yaml`, `.env.example`, `config/horizon.php`, `config/fansapi.php`, `vite.config.ts`, `resources/js/app.tsx`, `resources/views/app.blade.php`, `phpstan.neon`, `pint.json`, `.github/workflows/ci.yml`, `Makefile`
- **Approach:**
  1. Current stable Laravel with Sail services for PostgreSQL and Redis, plus Horizon and scheduler containers.
  2. React with TypeScript through Vite, served from one Blade shell.
  3. `config/fansapi.php` owns every tunable: key, base URL, account allow-list, overlap, reconcile days, page size, retry delays, timezone.
  4. Pest, Pint, Larastan, ESLint and `tsc` run in CI and through `make check`.
  5. Horizon's dashboard is reachable only in the local environment.
- **Test scenarios:** Test expectation: none -- scaffolding. A smoke test asserts the home page returns 200.
- **Verification:** `make up` starts every service, the page loads, Horizon shows a running supervisor, and `make check` passes.

### U2. Live contract probe and fixtures

- **Goal:** Produce sanitised fixtures of the live responses for the tests, in a repeatable way.
- **Requirements:** R10, R11, R12, R14
- **Dependencies:** U1
- **Files:** `app/Console/Commands/ProbeFansApi.php`, `tests/Fixtures/fansapi/*.json`, `docs/research/live-contract.md`
- **Approach:**
  1. A `fansapi:probe` command with a hard request budget (default 20) that it refuses to exceed.
  2. Find one account with sales using single-row requests, then fetch a few pages from it.
  3. Capture one transaction page with all three statuses, one empty page, one analytics by-type response and one summary response.
  4. Write fixtures with fan data and descriptions removed and ids replaced.
- **Execution note:** Run this before U5 and U6 and adjust their details to what it finds.
- **Test scenarios:** Test expectation: none -- a one-off investigation tool. Its budget guard has one test: with a budget of 2, a third request is refused.
- **Verification:** The fixtures cover `loading`, `done` and `undo`, and none contains a fan name, username or message text.

### U3. Domain core: shifts, categories, money

- **Goal:** The pure rules that decide where a sale lands.
- **Requirements:** R2, R3, R4, R7
- **Dependencies:** U1
- **Files:** `app/Domain/ShiftClock.php`, `app/Domain/Shift.php`, `app/Domain/SaleCategory.php`, `app/Domain/Money.php`, `tests/Unit/Domain/ShiftClockTest.php`, `tests/Unit/Domain/SaleCategoryTest.php`, `tests/Unit/Domain/MoneyTest.php`
- **Approach:** `ShiftClock` takes a UTC instant and returns shift and shift date, and returns the report window bounds for a given "now" (R4). `SaleCategory` maps raw API types to the four categories (R3). `Money` parses decimal strings to cents (KTD6). No framework dependencies beyond date handling.
- **Execution note:** Write these test-first.
- **Test scenarios:**
  - 05:00:00 New York is Shift 1 of that date; 04:59:59 is Shift 3 of the previous date.
  - 13:00:00 is Shift 2; 12:59:59 is Shift 1. 21:00:00 is Shift 3; 20:59:59 is Shift 2.
  - 23:30 and 02:30 the next morning both belong to Shift 3 of the first date.
  - A sale at 06:00 UTC in January (01:00 New York) is Shift 3 of the previous date; the same UTC time in July (02:00 New York) is too.
  - On the spring-forward date, a sale at 03:30 New York is Shift 3 of the previous date, and that shift spans 7 hours. On the fall-back date, both 01:30 instants are Shift 3 of the previous date.
  - The window for a "now" of 2026-12-11 10:00 New York starts at 2026-11-12 05:00 New York. For a "now" of 02:00 the same day, today's shift date is 2026-12-10 and the window starts a day earlier.
  - `new_subscription` and `recurring_subscription` map to subscriptions, `tip` to tips, `message` to PPV messages, `post`, `stream`, `other` and an unknown value to other.
  - `"19.99"` is 1999 cents, `"0.1"` is 10, `"7"` is 700, and `19.99` given as a float still yields 1999.
- **Verification:** All unit tests pass with no database.

### U4. Schema and models

- **Goal:** Tables that make double-counting impossible and the report query cheap.
- **Requirements:** R1, R6, R7, R10, R12, R14
- **Dependencies:** U3
- **Files:** `database/migrations/*_create_accounts_table.php`, `*_create_sales_table.php`, `*_create_sync_runs_table.php`, `app/Models/Account.php`, `app/Models/Sale.php`, `app/Models/SyncRun.php`, `database/factories/*`, `tests/Feature/Schema/SaleUniquenessTest.php`
- **Approach:**
  - `accounts`: external id (unique), display name, authenticated flag, in-scope flag, `watermark`, `backfill_cursor`, backfill completed time, last successful sync time, last error.
  - `sales`: account, external id, amounts in cents (gross, net, fee, VAT, tax), currency, raw type, category, status, sold-at in UTC, shift date, shift. Unique on account and external id (KTD2). Index on shift date, shift and account for the report.
  - `sync_runs`: account, window kind, start and end times, pages fetched, rows written, credits used, outcome, error.
- **Test scenarios:**
  - Inserting the same account and external id twice through the upsert leaves one row.
  - Upserting a stored sale with a new status changes the status and leaves the row count unchanged.
  - Two accounts may hold the same external id.
- **Verification:** Migrations run forward and back cleanly, and the tests pass on PostgreSQL.

### U5. FansApi client

- **Goal:** One typed gateway to the API that hides paging, classifies failures and counts cost.
- **Requirements:** R11, R12, R13, R14
- **Dependencies:** U2
- **Files:** `app/FansApi/FansApiClient.php`, `app/FansApi/TransactionPage.php`, `app/FansApi/TransactionData.php`, `app/FansApi/AccountData.php`, `app/FansApi/Exceptions/*.php`, `tests/Unit/FansApi/FansApiClientTest.php`
- **Approach:** Three calls: list accounts, fetch one transaction page for an account, start instant and cursor, and fetch the free per-type and summary analytics for a set of accounts. Responses become small immutable data objects that carry only the fields in KTD10, plus the credits used. Failures map to the four exception types in KTD7. Timeouts are set. The key is read from config and redacted from any logged request.
- **Test scenarios:**
  - A fixture page maps to data objects with cents, UTC timestamps, `hasMore` and the next cursor.
  - An empty page yields no rows and `hasMore` false.
  - HTTP 429 with `Retry-After: 30` raises the rate-limited type carrying 30 seconds.
  - HTTP 402 raises out-of-credits. The API's session-expired response raises account-unauthenticated.
  - HTTP 500, 502 and a connection timeout raise the transient type.
  - The analytics response maps to per-type counts and cent totals plus refunded and disputed counts, and reports zero credits.
  - A page whose item has an unexpected extra field or a missing optional field still parses.
  - The mapped data object exposes no fan name, username or description.
  - A logged failure does not contain the API key.
- **Verification:** All tests run against faked HTTP; no test touches the network.

### U6. Sync engine and scheduling

- **Goal:** Sales arrive and stay correct through retries, crashes and downtime, at the lowest request cost.
- **Requirements:** R1, R9, R10, R11, R12, R13
- **Dependencies:** U3, U4, U5
- **Files:** `app/Sync/DetectChanges.php`, `tests/Feature/Sync/DetectChangesTest.php`, `app/Sync/SyncAccountSales.php`, `app/Sync/SyncWindow.php`, `app/Sync/SyncGuard.php`, `app/Sync/RefreshAccounts.php`, `app/Console/Commands/SyncSales.php`, `routes/console.php`, `tests/Feature/Sync/SyncAccountSalesTest.php`, `tests/Feature/Sync/SyncGuardTest.php`, `tests/Feature/Sync/RefreshAccountsTest.php`
- **Approach:**
  1. `SyncWindow` resolves the start instant for backfill, incremental and reconcile (KTD1). An account without a completed backfill always runs backfill.
  2. The job follows the run flow in High-Level Technical Design, with KTD3 for markers and KTD7 for failures.
  3. The job never overlaps itself for one account and is unique while queued, so a slow run cannot pile up behind the scheduler.
  4. `SyncGuard` holds the out-of-credits pause with an expiry and is checked before any request.
  5. `RefreshAccounts` upserts the account list, applies the allow-list and updates authenticated flags (KTD8).
  6. `DetectChanges` implements KTD11: it stores each account's last analytics fingerprint and dispatches a sync only for accounts whose fingerprint moved.
  7. The schedule runs `DetectChanges` every 15 minutes, the sweep of KTD12 daily, and the account refresh daily. `sales:sync` runs any of them by hand.
- **Execution note:** Start with a failing test for the interrupted-backfill case; it is the behaviour most likely to be wrong.
- **Test scenarios:**
  - First run for an account with three fixture pages stores every row, sets the watermark to the newest sale time, clears the cursor and marks backfill complete, using three requests.
  - Running the same sync again stores nothing new, changes no totals and uses one request.
  - A transient failure on page 2 of 3 leaves page 1 stored and the cursor at page 2; the retry fetches pages 2 and 3 only, and the final totals equal an uninterrupted run.
  - The watermark does not move when a run ends in failure.
  - After 6 hours with no successful run, the next incremental run starts at the old watermark minus the overlap and stores every sale from the gap.
  - A sale that was stored as `loading` and now arrives with another status is updated, and the report cache is cleared.
  - An incremental run that finds nothing new leaves the watermark unchanged and never sets it from the clock or from the empty page's marker.
  - A rate-limited response releases the job for the given delay and does not count as an attempt or a failed run.
  - An out-of-credits response pauses syncing; the next dispatched job makes no request and records a skipped run.
  - An account-unauthenticated response marks the account and later runs skip it until `RefreshAccounts` sees it authenticated again.
  - With an allow-list of two accounts, `RefreshAccounts` marks only those two in scope and the scheduler dispatches two jobs.
  - Two jobs for the same account dispatched together result in one run.
  - Every run writes a `sync_runs` row with pages fetched and credits used.
  - With unchanged team analytics, `DetectChanges` dispatches no job and makes no paid request.
  - When one of three accounts has a higher count, only that account gets a job.
  - When an account's refunded count rises, it gets a reconcile run.
  - When the analytics call fails, `DetectChanges` dispatches the normal sync for every account.
  - The daily sweep dispatches a job for every in-scope account regardless of fingerprints.
  - A status other than `loading`, `done` or `undo` is counted as a sale and logged once.
- **Verification:** With the fake client, a full cycle for three accounts ends with correct totals, and a quiet cycle makes one free request and no paid one.

### U7. Report query and endpoint

- **Goal:** One fast, correct aggregate that the page renders as is.
- **Requirements:** R4, R5, R6, R7, R8, R12, R15
- **Dependencies:** U4, U6
- **Files:** `app/Reports/ShiftReport.php`, `app/Reports/ShiftReportController.php`, `routes/api.php`, `tests/Feature/Reports/ShiftReportTest.php`
- **Approach:** One grouped query over the window from `ShiftClock`, joined from in-scope accounts so quiet models appear (R6), grouped by account, shift, category and currency. The response carries per-model rows, per-shift totals, the most profitable shift per R5, the window bounds, the sync freshness for R8 and the request totals for R12. The response is cached and invalidated per KTD9. The route is rate-limited.
- **Test scenarios:**
  - Two accounts with seeded sales across all three shifts return the expected per-model and per-shift gross and net totals.
  - A sale one second before the window start is excluded; a sale at the window start is included.
  - An in-scope account with no sales appears with zeros; an out-of-scope account with sales does not appear.
  - Shift 2 with the highest gross is reported as most profitable. Two shifts with equal gross are separated by net. Two shifts equal on both are both reported.
  - With no sales, the response names no most profitable shift.
  - A USD sale and a EUR sale are reported in separate currency totals.
  - A sale whose status is a reversal value is in no total; a sale with an unknown status is counted.
  - Category totals for one model add up to that model's shift totals.
  - Freshness is stale when the last successful sync is 31 minutes old or the sync is paused, and fresh at 5 minutes.
  - A second request is served from cache; after a sync stores a sale, the next request reflects it.
- **Verification:** The endpoint answers in well under a second with 100,000 seeded sales, and the query plan uses the shift index.

### U8. React report page

- **Goal:** A single page a manager can read in ten seconds.
- **Requirements:** R5, R6, R7, R8, R12
- **Dependencies:** U7
- **Files:** `resources/js/pages/ReportPage.tsx`, `resources/js/components/ShiftTable.tsx`, `resources/js/components/ShiftSummary.tsx`, `resources/js/components/SyncStatus.tsx`, `resources/js/api/report.ts`, `resources/js/lib/format.ts`, `resources/js/__tests__/*.test.tsx`
- **Approach:** Three summary cards for the shifts with the most profitable one marked, then a table of models by shift with a totals row, sortable by total. A gross or net switch and a category filter change what the numbers show without another request. A status line shows last sync time, the stale or paused state, and requests used today. Data loads through one query hook that refetches every minute. Typed response, no global state library.
- **Test scenarios:**
  - Given a fixture response, the table shows one row per model, three shift columns and a totals row that match the fixture.
  - The most profitable shift card is marked; with a tie, both are marked; with no sales, an empty state shows and nothing is marked.
  - Switching to net changes the displayed numbers to the net values.
  - Selecting the tips category shows only tip totals.
  - A stale response shows the stale warning with the last sync time.
  - A failed request shows an error with a retry action and keeps the last good data on screen.
- **Verification:** The page renders correctly at laptop and phone widths, and `tsc` and the component tests pass.

### U9. Live verification, README and video outline

- **Goal:** Prove the numbers against the real API and explain the design.
- **Requirements:** R1, R5, R12
- **Dependencies:** U6, U7, U8
- **Files:** `app/Console/Commands/VerifySales.php`, `tests/Feature/Console/VerifySalesTest.php`, `README.md`, `docs/video-outline.md`
- **Approach:**
  1. `sales:verify` compares every account's stored count and totals per type, reversed sales included (A12), with the free analytics, and lists any account that differs. It spends no credits.
  2. Run the first real backfill for the agreed scope, then let several 15-minute cycles run and record the request counts.
  3. README: how to run, the design decisions (the KTDs in plain words), the measured request cost of backfill and of a quiet cycle, assumption A1 with the allow-list setting, the outcome of A2–A9, and known limits from Scope Boundaries.
  4. Video outline: the report, a sync run in Horizon, an interrupted backfill that recovers, the request counter, then a code tour of `ShiftClock`, the sync job and the report query.
- **Test scenarios:**
  - With a fake client whose totals match the database, `sales:verify` reports a match.
  - With one sale missing from the database, it reports the difference and the missing id.
- **Verification:** `sales:verify` matches for every live account, and the README's request counts equal what `sync_runs` recorded.

---

## Verification Contract

| Check | Command | Proves |
|---|---|---|
| Backend tests | `make test` (Pest on PostgreSQL) | U3–U7, U9 behaviour |
| Static analysis and style | `make lint` (Larastan, Pint) | Code quality gate |
| Frontend | `make test-js` (`tsc`, ESLint, component tests, build) | U8 |
| Everything | `make check` | The CI gate |
| Idempotency | Run `sales:sync` twice, compare the report | R10 |
| Recovery | Stop Horizon mid-backfill, restart, run `sales:verify` | R11 |
| Request cost | Read `sync_runs` after a backfill and a day of cycles | R12 |
| Live correctness | `sales:verify` | R1, R5 |

Tests never call the real API. Live commands print the requests they are about to spend and stop at their budget.

---

## Definition of Done

- Every unit's tests pass and `make check` is green in CI.
- A fresh clone runs with `make up` after copying `.env.example` and setting the key.
- The four Success Criteria are met and recorded in the README.
- No file in the repository contains an API key, a fan name or a model's email address.
- Abandoned experiments, probe output with personal data, and unused code are removed.
- The video outline matches what the app does.

---

## Appendix

### Sources

- `docs/research/original-task.md` — the task as written by Elite Only.
- `docs/research/fansapi-list-transactions.md` — endpoint, parameters and response shape.
- `docs/research/fansapi-credits.md` — one credit per uncached page; upstream errors are charged; 429 and 402 are not.
- `docs/research/fansapi-rate-limits.md` — per-team, per-minute limits reported in `_meta._rate_limits`.
- Laravel 13 queue documentation — job middleware for non-overlapping runs, releasing a job with a delay, retry timing.
- `docs/research/live-contract.md` — what the live API actually does, tested on 2026-12-11.
