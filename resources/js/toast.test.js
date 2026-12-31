import { test, expect } from 'bun:test';
import { registerToast } from './toast';

globalThis.window = globalThis.window ?? {};
const stores = {};
registerToast({ store: (name, obj) => { stores[name] = obj; } });
const notice = stores.notice;

test('a clock card without the timesheet line closes by itself after its timeout, as before', () => {
    notice.show({ title: 'Clocked in at 09:00.' });
    expect(notice.line).toBe(null);
    expect(notice.timeout).toBe(2000);
    expect(notice._timer).not.toBe(null);
    notice.close();
});

test('a card with the timesheet line never closes by itself: no timeout, no countdown, only OK closes it', () => {
    notice.show({ title: 'Clocked out at 18:02.', line: { en: 'x', ms: 'y', link_en: 'Fill in now', link_ms: 'Isi sekarang', url: '/app/timesheets' } });
    expect(notice.timeout).toBe(0);
    expect(notice.open).toBe(true);
    notice.close();
    expect(notice.open).toBe(false);
});
