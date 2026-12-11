import { render, screen } from '@testing-library/react';
import { currencyFixture, reportFixture, totals } from '../test/fixtures';
import CurrencySection from './CurrencySection';

const { shifts } = reportFixture();

it('names the currency only when the report has several', () => {
    const { rerender } = render(<CurrencySection report={currencyFixture()} shifts={shifts} mode="gross" category="all" showCurrency={false} />);
    expect(screen.queryByRole('heading', { name: 'USD' })).toBeNull();

    rerender(<CurrencySection report={currencyFixture({ currency: 'EUR' })} shifts={shifts} mode="gross" category="all" showCurrency />);
    expect(screen.getByRole('region', { name: 'Sales in EUR' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'EUR' })).toBeInTheDocument();
});

it('says so when nothing sold', () => {
    const quiet = currencyFixture({ most_profitable: [], total: totals(), shift_totals: { '1': totals(), '2': totals(), '3': totals() } });

    render(<CurrencySection report={quiet} shifts={shifts} mode="gross" category="all" showCurrency={false} />);

    expect(screen.getByText('No sales in this window yet.')).toBeInTheDocument();
});
