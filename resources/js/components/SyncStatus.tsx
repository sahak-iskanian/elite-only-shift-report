import type { SyncInfo } from '../api/report';
import { formatTime, pluralize } from '../lib/format';

interface Props {
    sync: SyncInfo;
    timeZone: string;
}

export default function SyncStatus({ sync, timeZone }: Props) {
    if (!sync.sync_enabled) {
        return (
            <div role="status" className="rounded-md bg-slate-100 px-3 py-2 text-sm text-slate-600">
                Demo data: no fansapi key is set, so nothing syncs.
            </div>
        );
    }

    return (
        <div
            role="status"
            className={`flex flex-wrap gap-x-3 gap-y-1 rounded-md px-3 py-2 text-sm ${sync.is_stale ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-600'}`}
        >
            <span>Last synced {formatTime(sync.last_synced_at, timeZone)}</span>
            {sync.is_stale && (
                <span className="font-semibold">
                    {sync.paused_until
                        ? `Sync paused until ${formatTime(sync.paused_until, timeZone)}`
                        : sync.waiting_accounts > 0 && sync.waiting_since
                          ? `Data may be out of date: ${pluralize(sync.waiting_accounts, 'account')} waiting to sync since ${formatTime(sync.waiting_since, timeZone)}`
                          : 'Data may be out of date'}
                </span>
            )}
            {sync.failing_accounts > 0 && <span>{pluralize(sync.failing_accounts, 'account')} failing to sync</span>}
            <span className="text-slate-500">
                API use, last 24 h: {pluralize(sync.requests_24h, 'request')}, {pluralize(sync.credits_24h, 'credit')}
            </span>
        </div>
    );
}
