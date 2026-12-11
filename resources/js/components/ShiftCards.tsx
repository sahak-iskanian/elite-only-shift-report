import type { CurrencyReport, Mode, ShiftInfo } from '../api/report';
import { amountOf, formatMoney, pluralize, salesOf, shiftKey, type CategoryFilter } from '../lib/format';

interface Props {
    report: CurrencyReport;
    shifts: ShiftInfo[];
    mode: Mode;
    category: CategoryFilter;
}

export default function ShiftCards({ report, shifts, mode, category }: Props) {
    return (
        <div className="grid gap-4 sm:grid-cols-3">
            {shifts.map((shift) => {
                const totals = report.shift_totals[shiftKey(shift.id)];
                // The ranking is over all sales (R5), so a filtered view would mark a card its own amount does not back.
                const best = category === 'all' && report.most_profitable.includes(shift.id);

                return (
                    <article
                        key={shift.id}
                        aria-label={`Shift ${shift.id}`}
                        className={`rounded-lg border bg-white p-4 shadow-sm ${best ? 'border-emerald-500 ring-1 ring-emerald-500' : 'border-slate-200'}`}
                    >
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-sm font-medium text-slate-600">
                                Shift {shift.id} · {shift.hours}
                            </h2>
                            {best && (
                                <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-700">
                                    Most profitable
                                </span>
                            )}
                        </div>
                        <p className="mt-2 text-2xl font-semibold tabular-nums">
                            {formatMoney(amountOf(totals, mode, category), report.currency)}
                        </p>
                        <p className="text-xs text-slate-500">{pluralize(salesOf(totals, category), 'sale')}</p>
                    </article>
                );
            })}
        </div>
    );
}
