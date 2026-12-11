import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { currencyFixture, reportFixture } from '../test/fixtures';
import ShiftTable from './ShiftTable';

const { shifts } = reportFixture();
const cellsOf = (name: RegExp) =>
    within(screen.getByRole('row', { name })).getAllByRole('cell').map((cell) => cell.textContent);
const rowNames = () => screen.getAllByRole('rowheader').map((header) => header.textContent);

it('lists models by total, highest first, with a totals row', () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="gross" category="all" />);

    expect(rowNames()).toEqual(['Ava', 'Bea', 'All models']);
    expect(cellsOf(/^Ava/)).toEqual(['$100.00', '$300.00', '$0.00', '$400.00']);
    expect(cellsOf(/^All models/)).toEqual(['$100.00', '$350.00', '$20.00', '$470.00']);
});

it('shows net amounts', () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="net" category="all" />);

    expect(cellsOf(/^Ava/)).toEqual(['$80.00', '$240.00', '$0.00', '$320.00']);
});

it('shows only the chosen category', () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="gross" category="tips" />);

    expect(cellsOf(/^Ava/)).toEqual(['$100.00', '$0.00', '$0.00', '$100.00']);
    expect(cellsOf(/^Bea/)).toEqual(['$0.00', '$50.00', '$0.00', '$50.00']);
});

it('flips the sort order', async () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="gross" category="all" />);

    await userEvent.click(screen.getByRole('button', { name: /Total/ }));

    expect(rowNames()).toEqual(['Bea', 'Ava', 'All models']);
});

it('marks a model whose last sync failed', () => {
    const report = currencyFixture();
    report.models[0] = { ...report.models[0]!, has_sync_error: true };

    render(<ShiftTable report={report} shifts={shifts} mode="gross" category="all" />);

    expect(within(screen.getByRole('row', { name: /^Bea/ })).getByTitle('Last sync failed')).toBeInTheDocument();
});

it('ranks by the chosen category', () => {
    render(<ShiftTable report={currencyFixture()} shifts={shifts} mode="gross" category="subscriptions" />);

    expect(rowNames()).toEqual(['Bea', 'Ava', 'All models']);
});
