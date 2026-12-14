import type { Mode } from '../api/report';
import { CATEGORY_LABELS, type CategoryFilter } from '../lib/format';

interface Props {
    mode: Mode;
    category: CategoryFilter;
    onModeChange: (mode: Mode) => void;
    onCategoryChange: (category: CategoryFilter) => void;
}

const MODES: { value: Mode; label: string }[] = [
    { value: 'net', label: 'Net' },
    { value: 'gross', label: 'Gross' },
];

export default function ViewControls({ mode, category, onModeChange, onCategoryChange }: Props) {
    return (
        <div className="flex flex-wrap items-center gap-3 text-sm">
            <div role="group" aria-label="Amount" className="inline-flex rounded-md border border-slate-300 bg-white p-0.5">
                {MODES.map(({ value, label }) => (
                    <button
                        key={value}
                        type="button"
                        aria-pressed={mode === value}
                        onClick={() => onModeChange(value)}
                        className={`rounded px-3 py-1 font-medium ${mode === value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}
                    >
                        {label}
                    </button>
                ))}
            </div>
            <label htmlFor="category" className="text-slate-600">
                Category
            </label>
            <select
                id="category"
                value={category}
                onChange={(event) => onCategoryChange(event.target.value as CategoryFilter)}
                className="rounded-md border border-slate-300 bg-white px-2 py-1"
            >
                <option value="all">All sales</option>
                {Object.entries(CATEGORY_LABELS).map(([value, label]) => (
                    <option key={value} value={value}>
                        {label}
                    </option>
                ))}
            </select>
        </div>
    );
}
