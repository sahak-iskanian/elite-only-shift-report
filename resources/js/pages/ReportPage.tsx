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
