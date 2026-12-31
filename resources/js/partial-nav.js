/**
 * Partial navigation — swap only the screen body on in-app link clicks.
 *
 * The sidebar, header and side panels are never re-rendered, so the sidebar keeps
 * its scroll position, its collapsed sections and its rail state while the screen
 * beside it changes. Alpine picks up the new markup by itself (its MutationObserver
 * initialises inserted nodes and tears down removed ones), so nothing is re-registered
 * here.
 *
 * ponytail: the server still renders the whole page and the client throws the shell
 * away. That costs a little bandwidth and buys us zero server changes — no fragment
 * routes, no layout split. Move to a real fragment response only if payload size
 * ever shows up in a profile.
 *
 * Anything that does not come back as an app-shell page (login, the workspace picker,
 * a redirect to a wizard, an error page) falls back to a normal full navigation.
 */

const MAIN = 'main.uj-main';
const NAV_LINKS = '.uj-sb-nav a[href], .uj-sb-today a[href], .uj-dock a[href], .uj-dockmore a[href]';

let controller = null;
// The URL currently rendered into <main>. Tracked separately from window.location so a
// popstate that lands on the SAME document (a pushState some other component made just to
// get a history entry to pop, e.g. the timesheet review pane's open/close) can be told apart
// from a real navigation and skipped — see shouldRefetchOnPopstate() below. Set for real in
// registerPartialNav() (not here at module scope) so importing this file never touches
// `window` — the unit test imports it under bun's DOM-less test runner.
let currentUrl = null;
// The set of built asset URLs the page booted with. A deploy gives every bundle a new
// hash, so a tab left open across a deploy keeps running the old JS while partial-nav
// pulls markup that expects the new JS — the exact shape of the `md is not defined`
// crash. Captured at register time; compared on every fetch so a stale tab reloads
// itself into the new build instead of swapping mismatched markup in.
let bootSig = null;

/**
 * A signature of the page's built assets — every `/build/` script and stylesheet URL,
 * sorted and joined. Two pages from the same deploy share it; a deploy changes it.
 * Exported for the unit test; `doc` only has to quack like a document (querySelectorAll).
 */
export function buildSig(doc) {
    return [...doc.querySelectorAll('script[src*="/build/"], link[href*="/build/"]')]
        .map((el) => el.getAttribute('src') || el.getAttribute('href'))
        .sort()
        .join('|');
}

/**
 * Should this click be handled in-page? Exported for the unit test; `link` only has to
 * quack like an anchor (origin, target, getAttribute, hasAttribute).
 */
export function isPartialLink(event, link, origin = window.location.origin) {
    return (
        event.button === 0 &&
        !event.metaKey &&
        !event.ctrlKey &&
        !event.shiftKey &&
        !event.altKey &&
        !event.defaultPrevented &&
        link &&
        !link.target &&
        !link.hasAttribute('download') &&
        !link.hasAttribute('data-full-nav') &&
        link.origin === origin &&
        link.getAttribute('href')?.startsWith('#') !== true
    );
}

/**
 * Should a popstate event trigger a partial-nav refetch? Exported for the unit test. A
 * popstate whose URL matches what's already rendered came from some other component's own
 * in-page pushState (a history entry pushed only so Back/Escape has something to pop) rather
 * than a real navigation, and must not trigger a full main.innerHTML rebuild.
 */
export function shouldRefetchOnPopstate(eventState, currentHref, trackedUrl) {
    return Boolean(eventState?.partialNav) && currentHref !== trackedUrl;
}

/**
 * Copy the freshly rendered sidebar's active markers onto the live sidebar, matched
 * by href. Cheaper and more honest than guessing which row is current from the URL.
 */
function syncNavState(doc) {
    const fresh = new Map();
    doc.querySelectorAll(NAV_LINKS).forEach((a) => fresh.set(a.getAttribute('href'), a.hasAttribute('data-on')));

    // The rail flyout is mounted only while open, so it is built from stale markup: it reads this.
    window.ujNavOn = new Set([...fresh].filter(([, on]) => on).map(([href]) => href));

    document.querySelectorAll(NAV_LINKS).forEach((a) => {
        const on = fresh.get(a.getAttribute('href'));
        if (on === undefined) { return; }
        a.toggleAttribute('data-on', on);
        if (on) { a.setAttribute('aria-current', 'page'); } else { a.removeAttribute('aria-current'); }
    });

    // The section that holds the page: lit, and (via the event) opened by the tree.
    const here = new Map();
    doc.querySelectorAll('.uj-nav-tree [data-sec]').forEach((b) => here.set(b.getAttribute('data-sec'), b.hasAttribute('data-here')));
    let slug = '';
    document.querySelectorAll('.uj-nav-tree [data-sec]').forEach((b) => {
        const on = here.get(b.getAttribute('data-sec')) === true;
        b.toggleAttribute('data-here', on);
        if (on) { slug = b.getAttribute('data-sec'); }
    });

    // Red numbers and Due marks, matched by key, so they follow what the page just read.
    const marks = new Map();
    doc.querySelectorAll('[data-nav-badge]').forEach((m) => { if (!marks.has(m.dataset.navBadge)) { marks.set(m.dataset.navBadge, m.innerHTML); } });
    document.querySelectorAll('[data-nav-badge]').forEach((m) => {
        const html = marks.get(m.dataset.navBadge);
        if (html !== undefined) { m.innerHTML = html; } else if (m.tagName === 'SPAN') { m.innerHTML = ''; }
    });

    window.dispatchEvent(new CustomEvent('uj-nav-here', { detail: { slug } }));
}

/**
 * The wallpaper and cover state live on the shell, outside <main>: the flag classes
 * (uj-has-wallpaper, uj-on-dark, uj-has-cover, uj-cover-dark), the fixed .uj-wallpaper
 * layer, and the header's inline blur. A profile with a cover drops the wallpaper, and
 * a dark wallpaper flips the text tokens, so a partial nav into or out of such a screen
 * must carry these across; otherwise the board arrives under a stale flag and its chips
 * paint white on white until a full reload.
 */
const BACKDROP_FLAGS = ['uj-has-wallpaper', 'uj-on-dark', 'uj-has-cover', 'uj-cover-dark'];
function syncBackdrop(doc) {
    const shell = document.getElementById('uj-shell');
    const freshShell = doc.getElementById('uj-shell');
    if (!shell || !freshShell) { return; }
    for (const flag of BACKDROP_FLAGS) { shell.classList.toggle(flag, freshShell.classList.contains(flag)); }

    const layer = shell.querySelector(':scope > .uj-wallpaper');
    const freshLayer = freshShell.querySelector(':scope > .uj-wallpaper');
    if (freshLayer && layer) {
        layer.dataset.dim = freshLayer.dataset.dim;
        layer.style.backgroundImage = freshLayer.style.backgroundImage;
    } else if (freshLayer) {
        shell.prepend(freshLayer.cloneNode(true));
    } else {
        layer?.remove();
    }

    const header = document.querySelector('.uj-header');
    const freshHeader = doc.querySelector('.uj-header');
    if (header && freshHeader) {
        header.style.backdropFilter = freshHeader.style.backdropFilter;
        header.style.webkitBackdropFilter = freshHeader.style.webkitBackdropFilter;
    }
    window.ujMarkSurfaces?.();
}

/**
 * Runs a screen swap as one sheet of paper growing out of the card that was clicked, or going
 * back into it. A link opts in with data-morph: "self" means the link itself is the small
 * sheet; any other value is the selector of the card to land on in the new screen. The open
 * sheet carries the same view-transition-name in CSS (.uj-mm-sheet), which pairs them up.
 * Browsers without view transitions, and people who asked for less motion, get a plain swap.
 */
function morphSwap(link, swap) {
    const NAME = 'uj-memo-sheet';
    const target = link?.dataset.morph;
    if (!target || !document.startViewTransition || matchMedia('(prefers-reduced-motion: reduce)').matches) {
        swap(false);
        return;
    }
    if (target === 'self') { link.style.viewTransitionName = NAME; }
    let card = null;
    const transition = document.startViewTransition(() => {
        swap(true);
        card = target === 'self' ? null : document.querySelector(`${MAIN} ${target}`);
        if (card) { card.style.viewTransitionName = NAME; }
    });
    transition.finished.finally(() => { if (card) { card.style.viewTransitionName = ''; } });
}

/** Approvals pages (leave, claims, timesheet) get a loading and an error state on partial loads. */
export function isQueueUrl(url) {
    try { return /^\/app\/approvals-[a-z]+\/?$/.test(new URL(url, window.location.origin).pathname); } catch { return false; }
}

/**
 * Put an Approvals loading or error state in the page body. The page head and the lit menu row
 * follow the page the person clicked; the error one carries a Try again button.
 */
function showTemplate(main, id, url, retry = null) {
    const tpl = document.getElementById(id);
    if (!tpl) { return false; }
    const screen = new URL(url, window.location.origin).pathname.split('/').pop();
    let heads = {};
    try { heads = JSON.parse(document.getElementById('uj-ap-heads')?.textContent || '{}'); } catch { heads = {}; }
    const head = heads[screen];
    const lang = window.Alpine?.store('ui')?.lang === 'ms' ? 'ms' : 'en';
    const body = main.querySelector('#uj-screen') || main;
    const frag = tpl.content.cloneNode(true);
    const holder = main.querySelector('.uj-pagehead [x-data]');
    if (holder && head && window.Alpine) {
        const d = window.Alpine.$data(holder);
        d.t = { en: head.en, ms: head.ms };
        d.s = { en: head.sub, ms: head.sub_ms };
        d.s0 = d.s;
        frag.querySelector('[data-ap-head]')?.remove();
    } else if (head) {
        // Built here, not written in the template: the page source keeps one heading.
        const box = document.createElement('div');
        const h = document.createElement('h1');
        const p = document.createElement('p');
        h.textContent = head[lang];
        p.textContent = lang === 'ms' ? head.sub_ms : head.sub;
        box.append(h, p);
        frag.querySelector('[data-ap-head]').append(box);
    } else {
        frag.querySelector('[data-ap-head]')?.remove();
    }
    body.replaceChildren(frag);
    main.removeAttribute('data-nav-busy');
    if (retry) { body.querySelector('[data-retry]')?.addEventListener('click', retry); }
    return true;
}

/** Light the menu row of the page just clicked, before the page arrives. */
function litNav(url) {
    const path = new URL(url, window.location.origin).pathname;
    document.querySelectorAll(NAV_LINKS).forEach((a) => {
        try {
            const on = new URL(a.getAttribute('href'), window.location.origin).pathname === path;
            a.toggleAttribute('data-on', on);
            if (on) { a.setAttribute('aria-current', 'page'); } else { a.removeAttribute('aria-current'); }
        } catch { /* ignore */ }
    });
}

async function go(url, { push = true, morph = null } = {}) {
    const main = document.querySelector(MAIN);
    if (!main) { window.location.assign(url); return; }

    controller?.abort();
    controller = new AbortController();

    main.setAttribute('data-nav-busy', '');
    // Approvals pages read their queues from the server and can take a moment: show the
    // skeleton in the page area while they load (a full page load has none).
    const queueScreen = isQueueUrl(url);
    if (queueScreen) { litNav(url); showTemplate(main, 'uj-ap-loading', url); }

    let doc;
    try {
        const res = await fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
            credentials: 'same-origin',
        });
        if (!res.ok) { throw new Error('nav ' + res.status); }
        doc = new DOMParser().parseFromString(await res.text(), 'text/html');
        // A redirect out of the app shell (sign-in, tenant picker, wizard) has no
        // <main class="uj-main"> to swap in. Let the browser do it properly.
        if (!doc.querySelector(MAIN)) { throw new Error('not an app screen'); }
        // Follow any redirect the server actually performed.
        url = res.url || url;
        // The fetched page names a different build than this tab loaded — a deploy landed
        // while the tab was open. Swapping its markup in would run new HTML against old JS
        // (missing helpers, renamed globals). Reload into the new build instead.
        if (bootSig && buildSig(doc) !== bootSig) {
            window.location.assign(url);
            return;
        }
    } catch (e) {
        if (e.name === 'AbortError') { return; }
        main.removeAttribute('data-nav-busy');
        // A queue page that fails says so, with a way to try again, instead of leaving the
        // page for a blank reload.
        if (queueScreen && showTemplate(main, 'uj-ap-error', url, () => go(url, { push, morph }))) { return; }
        window.location.assign(url);
        return;
    }

    morphSwap(morph, (morphing) => swapIn(main, doc, url, { push, morphing }));
}

/** Put a fetched screen into the live page and bring the shell around it up to date. */
function swapIn(main, doc, url, { push, morphing }) {
    const fresh = doc.querySelector(MAIN);
    // The measure classes (.uj-measured / .uj-main--wide) live on <main>
    // itself, so swapping only innerHTML left the previous screen's width in place: a board
    // reached from a 920px screen stayed capped and centred until a full reload.
    main.className = fresh.className;
    main.innerHTML = fresh.innerHTML;
    // innerHTML never runs <script> tags, so a screen that defines its Alpine component
    // inline (office-requests, event-show) arrived with that component undefined and its
    // x-show toggles broken: Office Requests opened with the new-request form showing.
    // Re-creating each script runs it now, in order and in this same tick, before
    // Alpine's MutationObserver gets to initialise the new markup.
    main.querySelectorAll('script').forEach((old) => {
        const script = document.createElement('script');
        for (const attr of old.attributes) { script.setAttribute(attr.name, attr.value); }
        script.textContent = old.textContent;
        old.replaceWith(script);
    });
    // The new screen arrives from the side, so the swap reads as one region changing
    // rather than the whole page blinking.
    // A morphing sheet is already the movement, so nothing slides on top of it.
    if (morphing) { main.querySelector('.uj-fade')?.style.setProperty('animation', 'none'); }
    else { main.querySelector('.uj-fade')?.classList.add('uj-slide'); }
    main.removeAttribute('data-nav-busy');
    document.title = doc.title;
    syncNavState(doc);
    syncBackdrop(doc);
    currentUrl = url;

    if (push) { history.pushState({ partialNav: true }, '', url); }
    main.scrollTop = 0;

    // Mobile: the dock's More grid covers the screen it just changed. Its own
    // `@click` closes it too, but a partial nav can also start from a link inside a
    // screen, and Alpine's state is the only thing that knows the grid is open.
    if (window.innerWidth <= 900) {
        const grid = document.querySelector('.uj-dockmore')?.parentElement;
        const state = grid && window.Alpine ? window.Alpine.$data(grid) : null;
        if (state) { state.more = false; }
    }
}

export function registerPartialNav() {
    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('a[href]');
        if (!isPartialLink(event, link)) { return; }
        // Same page, different hash — leave it to the browser.
        if (link.pathname === window.location.pathname && link.hash) { return; }

        event.preventDefault();
        // detail is 0 for a link opened from the keyboard: those stay instant.
        go(link.href, { morph: event.detail > 0 ? link : null });
    });

    window.addEventListener('popstate', (event) => {
        if (!shouldRefetchOnPopstate(event.state, window.location.href, currentUrl)) { return; }
        go(window.location.href, { push: false });
    });

    bootSig = buildSig(document);
    // So the first Back after a partial navigation lands on a state we own.
    currentUrl = window.location.href;
    history.replaceState({ partialNav: true }, '', currentUrl);
}
