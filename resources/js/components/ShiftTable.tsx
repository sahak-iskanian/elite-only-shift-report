import { useMemo, useState } from 'react';
import type { CurrencyReport, Mode, ShiftInfo } from '../api/report';
import { amountOf, formatMoney, shiftKey, type CategoryFilter } from '../lib/format';

interface Props {
    report: CurrencyReport;
    shifts: ShiftInfo[];
    mode: Mode;
    category: CategoryFilter;
}

export default function ShiftTable({ report, shifts, mode, category }: Props) {
    const [descending, setDescending] = useState(true);

    const rows = useMemo(
        () =>
            [...report.models].sort((a, b) => {
                const difference = amountOf(a.total, mode, category) - amountOf(b.total, mode, category);
                return descending ? -difference : difference;
            }),
        [report.models, mode, category, descending],
    );

    const money = (cents: number) => formatMoney(cents, report.currency);
    const cell = 'px-4 py-2 text-right tabular-nums';

    return (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white shadow-sm">
            <table className="min-w-full text-sm">
                <thead className="bg-slate-50 text-slate-600">
                    <tr>
                        <th scope="col" className="px-4 py-2 text-left font-medium">
                            Model
                        </th>
                        {shifts.map((shift) => (
                            <th key={shift.id} scope="col" className="px-4 py-2 text-right font-medium">
                                Shift {shift.id}
                            </th>
                        ))}
                        <th scope="col" className="px-4 py-2 text-right font-medium" aria-sort={descending ? 'descending' : 'ascending'}>
                            <button type="button" onClick={() => setDescending((value) => !value)} className="font-medium hover:underline">
                                Total {descending ? '↓' : '↑'}
                            </button>
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                    {rows.map((model) => (
                        <tr key={model.account_id}>
                            <th scope="row" className="px-4 py-2 text-left font-normal">
                                {model.name}
                                {model.has_sync_error && (
                                    <span title="Last sync failed" className="ml-2 text-amber-600">
                                        ⚠
                                    </span>
                                )}
                            </th>
                            {shifts.map((shift) => (
                                <td key={shift.id} className={cell}>
                                    {money(amountOf(model.shifts[shiftKey(shift.id)], mode, category))}
                                </td>
                            ))}
                            <td className={`${cell} font-semibold`}>{money(amountOf(model.total, mode, category))}</td>
                        </tr>
                    ))}
                </tbody>
                <tfoot className="bg-slate-50 font-semibold">
                    <tr>
                        <th scope="row" className="px-4 py-2 text-left">
                            All models
                        </th>
                        {shifts.map((shift) => (
                            <td key={shift.id} className={cell}>
                                {money(amountOf(report.shift_totals[shiftKey(shift.id)], mode, category))}
                            </td>
                        ))}
                        <td className={cell}>{money(amountOf(report.total, mode, category))}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    );
}
