import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ShiftReport } from '../api/report';
import { currencyFixture, reportFixture, totals } from '../test/fixtures';
import ReportPage from './ReportPage';

function renderPage() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <ReportPage />
        </QueryClientProvider>,
    );

    return client;
}

function respondWith(...answers: Array<ShiftReport | 'error'>) {
    const fetchMock = vi.fn();
    for (const answer of answers) {
        fetchMock.mockResolvedValueOnce(
            answer === 'error'
                ? new Response('Server Error', { status: 500 })
                : new Response(JSON.stringify({ data: answer }), { status: 200, headers: { 'Content-Type': 'application/json' } }),
        );
    }
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

const lastCell = (name: RegExp) => within(screen.getByRole('row', { name })).getAllByRole('cell').at(-1);

afterEach(() => vi.unstubAllGlobals());

it('shows the shift cards, the model table and the sync status', async () => {
    respondWith(reportFixture());
    renderPage();

    expect(await screen.findByRole('article', { name: 'Shift 2' })).toHaveTextContent('Most profitable');
    expect(lastCell(/^Ava/)).toHaveTextContent('$320.00'); // net is the default view
    expect(screen.getByRole('status')).toHaveTextContent('Last synced');
});

it('switches to gross and filters by category without another request', async () => {
    const fetchMock = respondWith(reportFixture());
    renderPage();
    await screen.findByRole('row', { name: /^Ava/ });

    await userEvent.click(screen.getByRole('button', { name: 'Gross' }));
    expect(lastCell(/^Ava/)).toHaveTextContent('$400.00');

    await userEvent.selectOptions(screen.getByLabelText('Category'), 'tips');
    expect(lastCell(/^Ava/)).toHaveTextContent('$100.00');
    expect(fetchMock).toHaveBeenCalledTimes(1);
});

it('says so when nothing sold', async () => {
    const quiet = currencyFixture({ most_profitable: [], total: totals(), shift_totals: { '1': totals(), '2': totals(), '3': totals() } });
    respondWith(reportFixture({ currencies: [quiet] }));
    renderPage();

    expect(await screen.findByText('No sales in this window yet.')).toBeInTheDocument();
    expect(screen.queryByText('Most profitable')).toBeNull();
});

it('shows an error with a retry button, then the report after retrying', async () => {
    respondWith('error', reportFixture());
    renderPage();

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load the report.');
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }));

    expect(await screen.findByRole('row', { name: /^Ava/ })).toBeInTheDocument();
});

it('keeps the last good report on screen when a refresh fails', async () => {
    respondWith(reportFixture(), 'error');
    const client = renderPage();
    await screen.findByRole('row', { name: /^Ava/ });

    await act(async () => {
        await client.refetchQueries({ queryKey: ['report'] });
    });

    expect(await screen.findByRole('alert')).toHaveTextContent('Showing the last good data.');
    expect(screen.getByRole('row', { name: /^Ava/ })).toBeInTheDocument();
});
