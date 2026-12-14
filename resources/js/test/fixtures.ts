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
            sync_enabled: true,
            paused_until: null,
            failing_accounts: 0,
            requests_24h: 120,
            credits_24h: 30,
            waiting_accounts: 0,
            waiting_since: null,
        },
        ...overrides,
    };
}
