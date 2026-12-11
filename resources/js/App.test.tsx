import { render, screen } from '@testing-library/react';
import App from './App';
import { reportFixture } from './test/fixtures';

afterEach(() => vi.unstubAllGlobals());

it('shows the report title and loads the report', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: reportFixture() }))));

    render(<App />);

    expect(screen.getByRole('heading', { name: 'Shift Sales Report' })).toBeInTheDocument();
    expect(await screen.findByRole('row', { name: /^Ava/ })).toBeInTheDocument();
});
