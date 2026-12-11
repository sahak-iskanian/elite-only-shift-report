import type { CurrencyReport, Mode, ShiftInfo } from '../api/report';
import type { CategoryFilter } from '../lib/format';
import ShiftCards from './ShiftCards';
import ShiftTable from './ShiftTable';

interface Props {
    report: CurrencyReport;
    shifts: ShiftInfo[];
    mode: Mode;
    category: CategoryFilter;
    showCurrency: boolean;
}

export default function CurrencySection({ report, shifts, mode, category, showCurrency }: Props) {
    return (
        <section aria-label={`Sales in ${report.currency}`} className="space-y-4">
            {showCurrency && <h2 className="text-lg font-semibold">{report.currency}</h2>}
            {report.total.sales === 0 && (
                <p className="rounded-md bg-white p-4 text-slate-600 shadow-sm">No sales in this window yet.</p>
            )}
            <ShiftCards report={report} shifts={shifts} mode={mode} category={category} />
            <ShiftTable report={report} shifts={shifts} mode={mode} category={category} />
        </section>
    );
}
