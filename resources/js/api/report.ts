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
    sync_enabled: boolean;
    paused_until: string | null;
    failing_accounts: number;
    requests_24h: number;
    credits_24h: number;
    waiting_accounts: number;
    waiting_since: string | null;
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
