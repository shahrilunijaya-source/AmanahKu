import { test, expect } from 'bun:test';
import { matches } from './profile-find';

test('a field matches by label in either language, by value, and by keyword synonym', () => {
    const f = { labels: ['Phone', 'Telefon'], value: '012 345' };
    expect(matches(f, 'telefon')).toBe(true);
    expect(matches(f, 'phone')).toBe(true);
    expect(matches(f, '345')).toBe(true);
    expect(matches(f, 'mobile')).toBe(true);
});

test('no match for unrelated words, and an empty query matches nothing', () => {
    const f = { labels: ['Phone', 'Telefon'], value: '012 345' };
    expect(matches(f, 'tarikh bersara')).toBe(false);
    expect(matches(f, '')).toBe(false);
    expect(matches(f, '   ')).toBe(false);
});

test('every word of the query must match', () => {
    const f = { labels: ['Bank account no.', 'No. akaun bank'], value: '•••• 5566' };
    expect(matches(f, 'bank akaun')).toBe(true);
    expect(matches(f, 'bank salary')).toBe(false);
});

test('short words match whole words only: ic does not find Certificate, tel does not find Hotel', () => {
    expect(matches({ labels: ['Certificate', 'Sijil'], value: 'Office' }, 'nric')).toBe(false);
    expect(matches({ labels: ['NRIC', 'No. KP'], value: '900101' }, 'ic')).toBe(true);
    expect(matches({ labels: ['Hotel', 'Hotel'], value: '' }, 'tel')).toBe(false);
    expect(matches({ labels: ['Phone', 'Telefon'], value: '012' }, 'tel')).toBe(true);
});
