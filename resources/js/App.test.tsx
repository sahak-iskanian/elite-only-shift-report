import { render, screen } from '@testing-library/react';
import App from './App';

it('shows the report title', () => {
    render(<App />);
    expect(screen.getByRole('heading', { name: 'Shift Sales Report' })).toBeInTheDocument();
});
