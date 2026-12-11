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

/** "1 sale", "4 sales". */
export function pluralize(count: number, noun: string): string {
    return `${count} ${count === 1 ? noun : `${noun}s`}`;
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
