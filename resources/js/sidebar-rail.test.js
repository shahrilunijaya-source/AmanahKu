import { test, expect, beforeEach } from 'bun:test';
import { registerSidebarRail } from './sidebar-rail';

let listeners;

beforeEach(() => {
    listeners = {};
    globalThis.CSS = { escape: (s) => s };
    globalThis.window = {
        localStorage: { getItem: () => '', setItem: () => {} },
        addEventListener: (name, fn) => { listeners[name] = fn; },
    };
});

/** The expanded menu's component, with a root that holds no section markup. */
function tree(current = '') {
    let factory;
    registerSidebarRail({ data: (name, fn) => { if (name === 'sbTree') { factory = fn; } } });
    const t = factory(current);
    t.$root = { querySelector: () => null };
    t.init();
    return t;
}

test('a page change opens the section that holds the new page', () => {
    const t = tree('work');
    listeners['uj-nav-here']({ detail: { slug: 'approvals' } });
    expect(t.open).toBe('approvals');
});

test('the open section is a slug string, never the event detail object', () => {
    const t = tree('approvals');
    listeners['uj-nav-here']({ detail: { slug: 'approvals' } });
    expect(typeof t.open).toBe('string');
});

test('a page with no section leaves the open section where it is', () => {
    const t = tree('approvals');
    listeners['uj-nav-here']({ detail: { slug: '' } });
    expect(t.open).toBe('approvals');
});

test('clockNow gives HH:MM in the requested timezone', async () => {
    const { clockNow } = await import('./sidebar-rail');
    const d = new Date('2026-12-31T01:02:00Z');
    expect(clockNow('Asia/Kuala_Lumpur', d)).toBe('09:02');
    expect(clockNow('UTC', d)).toBe('01:02');
    expect(clockNow('Not/AZone', d)).toMatch(/^\d\d:\d\d$/);
});
