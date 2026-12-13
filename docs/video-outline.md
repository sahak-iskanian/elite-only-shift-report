# Video outline (5–10 minutes)

1. **The report (1 min).** Three shift cards with the most profitable marked, the model table sorted by total, gross/net switch, category filter, sync status line with last sync and API use.
2. **The problem in one breath (30 s).** Three New York shifts, 30 days, every 15 minutes, paid API, exactly-once.
3. **A sync cycle (1.5 min).** Run `sales:sync`: almost every 15 minutes something sold, so only those accounts get a job in Horizon. Run it again straight away: nothing new, one free request, nothing queued. Show `sync_runs`.
4. **Failure and recovery (1.5 min).** Kill Horizon mid-backfill (`docker kill` on the horizon container; a graceful stop lets running jobs finish their page), start it again, show the killed job coming back after Redis's 330 s retry window and continuing from its saved page, then `sales:verify` matching every account.
5. **Request cost (1 min).** The README table: backfill 233 credits, quiet cycle 1 free request, about 630 credits a day against about 9,200 for plain polling.
6. **Code tour (2–3 min).** `ShiftClock` and its daylight-saving tests; `AccountSyncService::walk` and the one-transaction page save; `ChangeDetectionService::decide`; the report query; the architecture test that keeps the layers apart.
7. **Wrap-up (30 s).** Assumptions (96 accounts, gross as headline) and what I would do next (webhooks for lower latency, auth for a hosted version).
