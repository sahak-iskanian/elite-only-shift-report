# Shift Sales Report

Sales for the past 30 days for every connected OnlyFans model, split into the three New York chatter shifts, refreshed every 15 minutes from fansapi.com. Built for the Elite Only developer task.

## Run it

Needs Docker only. There is no login and no credentials: it is meant to run locally.

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" -w /var/www/html laravelsail/php84-composer:latest composer install --ignore-platform-reqs
cp .env.example .env          # set FANSAPI_KEY for live data, or leave it empty for demo data
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
make up
```

The report is at http://localhost and the queue dashboard at http://localhost/horizon. Then either:

- **Demo data, no fansapi account needed.** With `FANSAPI_KEY` empty, run `make demo`. It fills the empty database with 12 made-up models and about 2,000 sales over the last 30 days, and prints the gross, net and sales count it expects per shift, worked out separately from the report, so you can check the shift cards against them. Without a key nothing syncs, and the status line says it is demo data. `make demo` refuses to touch a database that already has accounts, or to run while a key is set.
- **Live data.** With `FANSAPI_KEY` set (preferably a test team's key, not production), `make up` starts the `horizon` and `scheduler` containers, so **live syncing starts straight away**: a sync every 15 minutes, the first one backfilling every connected account (about 250 credits for 96 accounts, see below). Run `./vendor/bin/sail artisan sales:sync` to start the first one now. Stop syncing with `make down`.

To switch from demo to live data: `./vendor/bin/sail artisan migrate:fresh`, set `FANSAPI_KEY`, then `./vendor/bin/sail restart`.

Notes:

- Keep the key in `.env`. A file named `.env.local` would replace `.env` for the web server, because Laravel loads `.env.{APP_ENV}` when it exists.
- If PostgreSQL or Redis already run on your machine, set `FORWARD_DB_PORT` and `FORWARD_REDIS_PORT` in `.env` to free ports. Sail binds its ports to 127.0.0.1 only.
- After changing PHP code, run `./vendor/bin/sail artisan horizon:terminate`; the container restarts Horizon with the new code.

| Command | What it does | API cost |
|---|---|---|
| `sales:sync` | One cycle: free change detection, then one queued sync per account that changed | 1 free request when nothing changed |
| `sales:sync --account=acct_… --kind=reconcile` | Re-read one account's whole window | 1 credit per 100 sales |
| `sales:sync --resume` | Clear an out-of-credits pause | none |
| `accounts:refresh` | Reload names, authentication and scope (runs daily) | 1 request |
| `sales:verify` | Compare stored totals per account and type with fansapi's free analytics | free |
| `sales:repair` | Find accounts whose stored totals differ from fansapi's and re-read them in full (runs hourly) | free check; a re-read costs 1 credit per 100 sales |
| `demo:seed` (`make demo`) | Fill an empty database with made-up models and sales; needs no key | none |
| `make check` | Style, static analysis, PHP, architecture and front-end tests, build | none |

## How it works

1. Every 15 minutes `sales:sync` asks fansapi's free summary endpoint for all accounts in one call and compares it with what the last successful syncs recorded. If nothing changed, the cycle ends there: no paid request.
2. If something changed, one free call per account finds which accounts moved. Only those get a sync job. A changed refund or dispute count, or an account with no recorded baseline yet, gets a full re-read of the window instead.
3. A job reads the account's transactions newest first, 100 per page, from two hours before its newest stored sale. Each page and the position reached are saved in one database transaction, so a retry continues from the failed page.
4. Each sale gets its shift and shift date once, when it is stored. The report is one grouped query over those columns, cached for up to a minute and cleared by every successful sync.
5. Every hour at :40, `sales:repair` compares each account's stored gross, net and number of refunded sales with fansapi's free summary for the complete UTC days. An account that differs (a sale that reached the API late, a refund missed while a sync failed) is re-read in full. Each difference is paid for once: if the account still differs after its re-read, it is flagged on the report and not re-read again until fansapi's figures for it change (at most once a day, as the checked days move). A re-read that failed is tried again after six hours.

## Design decisions

- **Shifts follow New York wall-clock time** through daylight saving. Shift 3 (9pm–5am) belongs to the date it starts, so a sale at 2am counts for the previous day. On the two clock-change nights the overnight shift is 7 or 9 hours long and is reported as is.
- **Sales means net**, the figure the agency works with: what is left after fansapi's 20% fee. The page opens on Net; Gross (the API's `amount`, what the fan paid, VAT excluded) is one click away. "Most profitable" ranks shifts by net over the whole 30 days and marks every shift tied on net. It is marked only in the all-sales view, because a category view re-totals the cards.
- **Each sale is stored once.** A unique index on account and transaction id plus an upsert makes every fetch repeatable; a status change (payout, refund) updates the row. Refunded and charged-back sales (`undo`) are left out of every total.
- **Nothing is lost on failure.** The newest-sale watermark only moves after a full walk succeeds; the page position is saved with each page; every incremental read overlaps the last one by two hours. Rate limits make the job wait; a temporary error gets three attempts in all (retries after 10 s and 60 s), because every attempt is paid, and if they all fail the next 15-minute cycle sees the same change and queues the account again. An expired account session skips that account, and running out of credits pauses all syncing for an hour. A response without the expected data is treated as a failure, never as "no sales".
- **"Last synced" means synced, not just checked.** Change detection runs in the scheduler even when the queue workers are down, so its time alone proves little. Each account it queues is marked as waiting until its sync finishes; "Last synced" is the last check before the oldest change still waiting. If the workers stop, that time stops moving, and after 30 minutes the report turns amber and says how many accounts are waiting and since when. A failed sync clears its mark (the account is counted as failing instead) until detection queues it again. One known gap: a change detected while that account's sync is already running is picked up by the next cycle, so the time can run up to 15 minutes ahead.
- **Fewest paid requests.** fansapi's analytics endpoints cost nothing and show a new sale within 45 seconds (measured). They decide which accounts to pay for. A payout (a sale moving from pending to done) is not a change worth paying for. Once a day the analytics range moves and every account gets one normal sync as a safety net; refunds that appeared since the last sync are checked against the old range first, so they still trigger a re-read.
- **Layers.** Controller, commands and job only call services. Services hold the rules. Repositories are the only code that queries the database. One interface hides the API, so tests use an in-memory fake. A Pest architecture test enforces this.
- **Privacy.** Fan names, usernames and message text never leave the API client. Error messages keep only the API's own error text, never a response body. The API key lives only in `.env`.

## Measured API cost (2026-12-11)

| | Requests | Credits |
|---|---|---|
| First backfill: 96 accounts, 18,201 sales, with one forced worker crash | 233 paid + 100 free | 233 |
| Quiet 15-minute cycle | 1 free | 0 |
| Busy 15-minute cycle (5 accounts changed: 4 with new sales, 1 re-read) | 97 free + 8 paid | 8 |
| Four scheduled cycles, 18:00–18:45 UTC (the first caught up 38 accounts after a 3-hour stop) | 292 free + 50 paid | 50 |
| One day, modelled from 28 days of stored sales (2026-11-13 to 2026-12-10), plus the hourly repair check | ~11,700 free + ~630 paid | ~630 |
| Plain polling of every account every 15 minutes, for comparison | ~9,200 paid | ~9,200 |

The live measurement was capped at 450 requests to protect the client's production workspace. It reached 444 after four scheduled cycles and one manual run, so the day row comes from the stored sales rather than from those cycles. Almost every 15-minute window has a sale somewhere in the team (95.6 of 96 a day), so nearly every cycle makes the 97 free calls; the hourly repair check adds 96 more free calls an hour, and credits only when it finds an account to re-read. The free requests are spent freely; the credits are what fansapi bills. A day comes to about 520 incremental syncs of one page each (no account ever needed a second page), about 16 credits of re-reads for the 4–5 refunds a day, and the 96-credit daily sweep: about 630 credits, 93% fewer than plain polling. The measured cycles fit the model: the two normal busy cycles paid for 7 and 5 accounts, against the model's average of 5.5.

All live runs on 2026-12-11 together, from the first two-account test to the last cycle, used 983 requests and 298 credits.

The backfill cost is one credit per page of 100 sales. The crash test killed the worker while five jobs were running; one account was mid-walk, and its retry continued from its saved page (100 sales before the crash, 218 after, no page fetched twice).

`sales:verify` matched all 96 accounts for 2026-11-13 to 2026-12-10 (gross, net and count per transaction type).

## Assumptions

- "A few connected models" is read as the 96 accounts connected to the team we were given. Set `FANSAPI_ACCOUNTS=acct_…,acct_…` to narrow it.
- API behaviour was tested live before building (`docs/research/live-contract.md`): `limit` tops out at 100; `startDate` is UTC and inclusive; the page cursor is inclusive (repeats possible, never skips); statuses are `loading`, `done` and `undo`; `amount` excludes VAT; the analytics read whole UTC days and include reversed sales.

## Limits

- No login: meant to run locally. A public deployment would need authentication in front of it.
- Reports per model, not per chatter: the API attributes sales to accounts.
- No currency conversion: each currency is reported on its own (every sale seen so far was USD).
- The chargebacks endpoint is not called; reversals arrive as a status change on the original sale.
- A difference that repair flags stays flagged only until the account's next successful sync clears its error; the next hourly check flags it again. A refund that lands in the ten minutes before :40 can be re-read twice (once by repair, once by the next change check), costing a few extra credits.
- A sale that first appears in the API more than two hours after its own timestamp is outside the incremental read. The hourly `sales:repair` check finds it once its UTC day is complete and re-reads that account, so such a sale can be missing for up to a day. The measured delay for new sales is 17–44 seconds, so this is rare.

## Tests

`make check` runs Pint, Larastan, the Pest suite (unit, feature against PostgreSQL, architecture) and the Vitest suite. No test calls the real API.
