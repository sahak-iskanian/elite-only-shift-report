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

it('says how many accounts are waiting when syncs stop finishing', () => {
    render(<SyncStatus sync={{ ...sync, is_stale: true, waiting_accounts: 3, waiting_since: '2026-12-11T14:00:00+00:00' }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent(/3 accounts waiting to sync since Dec 11, 2026, 9:00 AM/);
});

it('falls back to the plain warning when the waiting time is unknown', () => {
    render(<SyncStatus sync={{ ...sync, is_stale: true, waiting_accounts: 2, waiting_since: null }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent('Data may be out of date');
    expect(screen.queryByText(/waiting to sync/)).toBeNull();
});

it('puts a pause before accounts waiting to sync', () => {
    render(<SyncStatus sync={{ ...sync, is_stale: true, paused_until: '2026-12-11T16:00:00+00:00', waiting_accounts: 3, waiting_since: '2026-12-11T14:00:00+00:00' }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent(/Sync paused until/);
    expect(screen.queryByText(/waiting to sync/)).toBeNull();
});

it('says when syncing is paused', () => {
    render(<SyncStatus sync={{ ...sync, is_stale: true, paused_until: '2026-12-11T16:00:00+00:00' }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent(/Sync paused until Dec 11, 2026, 11:00 AM/);
});

it('counts accounts that fail to sync', () => {
    render(<SyncStatus sync={{ ...sync, failing_accounts: 2 }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent('2 accounts failing to sync');
});

it('says the data is demo data when no fansapi key is set', () => {
    render(<SyncStatus sync={{ ...sync, sync_enabled: false, last_synced_at: null }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent('Demo data: no fansapi key is set, so nothing syncs.');
    expect(screen.queryByText(/out of date|Last synced/)).toBeNull();
});

it('uses the singular for one of anything', () => {
    render(<SyncStatus sync={{ ...sync, failing_accounts: 1, requests_24h: 1, credits_24h: 1 }} timeZone={zone} />);

    expect(screen.getByRole('status')).toHaveTextContent('1 account failing to sync');
    expect(screen.getByRole('status')).toHaveTextContent('1 request, 1 credit');
});
