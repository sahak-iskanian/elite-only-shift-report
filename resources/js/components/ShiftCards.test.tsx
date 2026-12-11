import { render, screen } from '@testing-library/react';
import { currencyFixture, reportFixture } from '../test/fixtures';
import ShiftCards from './ShiftCards';

const { shifts } = reportFixture();

it('shows each shift total and marks the most profitable', () => {
    render(<ShiftCards report={currencyFixture()} shifts={shifts} mode="gross" category="all" />);

    const second = screen.getByRole('article', { name: 'Shift 2' });
    expect(second).toHaveTextContent('$350.00');
    expect(second).toHaveTextContent('Most profitable');
    expect(second).toHaveTextContent('4 sales');
    expect(screen.getByRole('article', { name: 'Shift 1' })).not.toHaveTextContent('Most profitable');
});

it('marks every tied shift', () => {
    render(<ShiftCards report={currencyFixture({ most_profitable: [1, 2] })} shifts={shifts} mode="gross" category="all" />);

    expect(screen.getAllByText('Most profitable')).toHaveLength(2);
});

it('marks nothing when nothing sold', () => {
    render(<ShiftCards report={currencyFixture({ most_profitable: [] })} shifts={shifts} mode="gross" category="all" />);

    expect(screen.queryByText('Most profitable')).toBeNull();
});

it('follows the chosen amount and category', () => {
    render(<ShiftCards report={currencyFixture()} shifts={shifts} mode="net" category="tips" />);

    const second = screen.getByRole('article', { name: 'Shift 2' });
    expect(second).toHaveTextContent('$40.00');
    expect(second).toHaveTextContent('1 sale');
});

it('only marks the most profitable shift in the all-sales view, which is what it is ranked on', () => {
    render(<ShiftCards report={currencyFixture()} shifts={shifts} mode="gross" category="subscriptions" />);

    expect(screen.queryByText('Most profitable')).toBeNull();
});
