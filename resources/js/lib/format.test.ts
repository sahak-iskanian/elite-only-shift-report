import { totals } from '../test/fixtures';
import { amountOf, formatMoney, formatTime, pluralize, salesOf } from './format';

it('picks the amount and the sale count for the chosen view', () => {
    const t = totals({ tips: [1000, 800, 2], ppv_messages: [500, 400, 1] });

    expect(amountOf(t, 'gross', 'all')).toBe(1500);
    expect(amountOf(t, 'net', 'tips')).toBe(800);
    expect(salesOf(t, 'all')).toBe(3);
    expect(salesOf(t, 'ppv_messages')).toBe(1);
});

it('formats cents as money in the report currency', () => {
    expect(formatMoney(123456, 'USD')).toBe('$1,234.56');
    expect(formatMoney(0, 'USD')).toBe('$0.00');
    expect(formatMoney(70000, 'EUR')).toBe('€700.00');
});

it('formats times in the report time zone', () => {
    expect(formatTime(null, 'America/New_York')).toBe('never');
    expect(formatTime('2026-12-11T15:00:00+00:00', 'America/New_York')).toMatch(/^Dec 11, 2026, 10:00\sAM$/);
});

it('counts in the singular and the plural', () => {
    expect(pluralize(1, 'sale')).toBe('1 sale');
    expect(pluralize(0, 'sale')).toBe('0 sales');
    expect(pluralize(4, 'credit')).toBe('4 credits');
});
