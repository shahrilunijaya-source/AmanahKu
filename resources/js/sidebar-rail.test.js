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

function fakeLink(href, on = false) {
    const attrs = new Map(on ? [['data-on', ''], ['aria-current', 'page']] : []);
    return {
        getAttribute: (n) => (n === 'href' ? href : attrs.get(n)),
        toggleAttribute: (n, f) => { if (f) { attrs.set(n, ''); } else { attrs.delete(n); } },
        setAttribute: (n, v) => attrs.set(n, v),
        removeAttribute: (n) => attrs.delete(n),
        has: (n) => attrs.has(n),
    };
}

test('the flyout lights the page the menu is on now and moves aria-current with it', async () => {
    const { markCurrent } = await import('./sidebar-rail');
    const dash = fakeLink('/app/dash', true);
    const claims = fakeLink('/app/approvals-claims');
    markCurrent({ querySelectorAll: () => [dash, claims] }, new Set(['/app/approvals-claims']));
    expect(dash.has('data-on')).toBe(false);
    expect(dash.has('aria-current')).toBe(false);
    expect(claims.has('data-on')).toBe(true);
    expect(claims.getAttribute('aria-current')).toBe('page');
});

test('a click on a page link in the flyout closes it, a click on the heading does not', () => {
    let factory;
    registerSidebarRail({ data: (name, fn) => { if (name === 'sbSec') { factory = fn; } } });
    const s = factory();
    s.$refs = {};
    s.fly = true;
    s.pick({ target: { closest: () => null } });
    expect(s.fly).toBe(true);
    s.pick({ target: { closest: () => ({}) } });
    expect(s.fly).toBe(false);
});
