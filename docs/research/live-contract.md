# Live API contract (tested 2026-12-11, 22 requests, 12 credits)

Tested against one account with 65 sales in the last 30 days. No fan data was kept.

| ID | Assumption | Result |
|---|---|---|
| A2 | Response matches the docs | Confirmed. Extra item fields: `descriptionDetails`, `mediaTaxAmount`. `amount`, `fee`, `net` arrive as JSON numbers (int or float). |
| A3 | `limit=100` accepted | Confirmed. 100 is the maximum; 101 returns HTTP 422 and is not charged. |
| A4 | `startDate` is UTC | Confirmed. It is inclusive, and an ISO 8601 value with offset is accepted too. |
| A5 | Cursor can skip rows sharing a second | Corrected. `nextMarker` is the unix timestamp of the first row of the next page and is inclusive, so rows can repeat across pages but are not skipped. Following it returned exactly rows 11–20 with no overlap. |
| A6 | Status values | Only `loading` seen on this account, even on 12-day-old sales (`payoutPendingDays` 9–21). The team has 132 refunded and 213 disputed transactions in the window, so reversal values exist but were not observed. Still open. |
| A7 | `amount` includes VAT | Corrected. `amount` excludes VAT (`amount` 30, `vatAmount` 6.33, `fee` 6, `net` 24). `fee` is 20% of `amount` and `net` = `amount` − `fee` on every row. Gross sales = `amount`. |
| A8 | All USD | Confirmed on this account. |
| A9 | Stable ids | Ids are 32-character strings, unique, identical across four fetches. |

## Free team-wide analytics (not in the plan's first draft)

Three POST endpoints take `account_ids`, `start_date`, `end_date` and cost 0 credits (`_meta._credits.used` = 0), for one account or all 96 in one call:

- `analytics/financial/transactions/by-type` → per type `count`, `gross`, `net`. For the test account it matched the transaction list exactly (65 rows, gross 2529.98), including a sale two hours old. 0.2–0.5 s.
- `analytics/financial/transactions/summary` → `refunded_count`, `disputed_count`, `total_gross`, `total_net`, `total_fees`. `succeeded_count` was 0 for one account, so do not rely on it.
- `analytics/summary/earnings` → category totals; took 16 s for 96 accounts. Not needed.


Follow-up tests (same day):

- **Lag:** polling the team by-type call every 45 s for 30 minutes, five new sales each appeared in the analytics within 17–44 s of their `createdAt`, which is within one poll interval. The analytics are effectively real time.
- **Date range:** whole UTC days, both ends inclusive. A time of day in `start_date` or `end_date` is ignored.
- **Statuses:** on an account with 268 sales: `loading` 52 (payout pending, has `payoutPendingDays`), `done` 207, `undo` 9. The 9 `undo` rows equal the summary's `refunded_count`; `done` equals `succeeded_count`. The chargebacks endpoint lists the original payments, also with status `undo`. No negative amounts.
- **Analytics totals include `undo` rows.** For that account `total_gross` 9642.33 = all rows; `undo` rows were 221.69 of it. A comparison with our totals must add reversed sales back.
- A per-account summary for all 96 accounts is 96 free requests and takes a few seconds in parallel.

## Other facts

- A quiet account's page costs 1 credit and returns `list: []`, `hasMore: false`.
- Rate limit 100,000 requests a minute.
- `GET /accounts` returns no `_meta`, so its cost is not reported.
