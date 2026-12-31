/**
 * The side menu's opening rule (DESIGN §4): click, tap, Enter or Space. Nothing opens or
 * closes on hover; hover only tints a row (CSS).
 *
 *   sbTree  the expanded menu. One section open at a time. The section of the current page
 *           is open on every load (the server renders it open and passes its slug in); when
 *           the page has no section (Dashboard) the last one the person opened is used.
 *           Closed boxes are `inert` in the markup, so Tab skips their rows.
 *   sbSec   one section on the collapsed rail: a click opens its pages in a flyout beside
 *           the icon, until a click outside, Esc or another icon.
 *
 * `position: fixed` on the flyout because the nav scrolls (`overflow-y: auto`), and an
 * absolutely positioned panel would be clipped by it. A group inside a section
 * (Performance, Offboarding: modules that are off today) is a plain list in the flyout. Below 901px the sidebar does not
 * render at all: the bottom dock does.
 */
const REMEMBER_KEY = 'amanahku-sb-open';

function remembered() {
    try {
        return window.localStorage.getItem(REMEMBER_KEY) || '';
    } catch {
        return '';
    }
}

function remember(slug) {
    try {
        window.localStorage.setItem(REMEMBER_KEY, slug);
    } catch {
        /* private mode: the menu still works, it just forgets */
    }
}

/** HH:MM now in the given timezone (the app's), so the box never shows the browser's zone by accident. */
export function clockNow(zone, date = new Date()) {
    try {
        return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: zone }).format(date);
    } catch {
        return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false }).format(date);
    }
}

/**
 * The flyout is mounted fresh each time it opens, from markup rendered when the page first
 * loaded. After partial navigation that markup is stale: light the links of the page the
 * menu is on now (set kept by partial-nav's syncNavState), and move aria-current with them.
 */
export function markCurrent(root, on = window.ujNavOn) {
    if (!root || !on) {
        return;
    }
    root.querySelectorAll('a[href]').forEach((a) => {
        const here = on.has(a.getAttribute('href'));
        a.toggleAttribute('data-on', here);
        if (here) {
            a.setAttribute('aria-current', 'page');
        } else {
            a.removeAttribute('aria-current');
        }
    });
}

export function registerSidebarRail(Alpine) {
    // The sidebar clock when nobody has clocked in yet: the time now, refreshed each minute.
    Alpine.data('ujNowClock', (zone) => ({
        t: clockNow(zone),
        timer: null,
        init() {
            this.timer = setInterval(() => { this.t = clockNow(zone); }, 10000);
        },
        destroy() {
            clearInterval(this.timer);
        },
    }));

    Alpine.data('sbSec', () => ({
        fly: false,

        init() {
            // A page opened from the flyout (or any partial navigation) closes it.
            window.addEventListener('uj-nav-here', () => this.close());
        },

        /** A click on a page link inside the flyout closes it; the page change itself is the link's. */
        pick(event) {
            if (event.target.closest?.('a[href]')) {
                this.close();
            }
        },

        deskOn() {
            return window.matchMedia('(min-width: 901px)').matches;
        },

        toggle(event) {
            if (! this.deskOn()) {
                return;
            }
            if (this.fly) {
                this.close();
                return;
            }
            this.fly = true;
            this.place(event.currentTarget.getBoundingClientRect());
            this.$nextTick(() => markCurrent(this.$refs.fly));
        },

        // Anchored off the sidebar's outer edge (rows are inset by the nav padding) so the same
        // math works at 64px and 248px. The vertical clamp waits a frame: measured in the same
        // tick it reads a stale height and a tall panel hangs off the window.
        place(row) {
            const bar = this.$root.closest('.uj-sidebar').getBoundingClientRect();

            this.$nextTick(() => {
                const el = this.$refs.fly;
                if (! el) {
                    return;
                }
                el.style.left = `${bar.right + 8}px`;
                el.style.top = `${row.top - 6}px`;
                requestAnimationFrame(() => {
                    el.style.top = `${Math.max(12, Math.min(row.top - 6, window.innerHeight - el.offsetHeight - 12))}px`;
                });
            });
        },

        /** Esc hands focus back to the icon that opened it. */
        close(refocus = false) {
            const wasOpen = this.fly;
            this.fly = false;
            if (refocus && wasOpen) {
                this.$refs.btn?.focus();
            }
        },
    }));

    Alpine.data('sbTree', (current = '') => ({
        open: current,
        openKid: null,

        init() {
            if (! this.open) {
                const slug = remembered();
                if (slug && this.$root.querySelector(`[data-sec="${CSS.escape(slug)}"]`)) {
                    this.open = slug;
                }
            }
            // Partial navigation keeps this menu on screen while the page changes: when the
            // new page lives in a section, that section opens (resources/js/partial-nav.js).
            window.addEventListener('uj-nav-here', (e) => {
                const slug = e.detail?.slug;
                if (slug) {
                    this.open = slug;
                    remember(slug);
                }
            });
        },

        toggle(slug) {
            this.open = this.open === slug ? '' : slug;
            this.openKid = null;
            if (this.open) {
                remember(this.open);
                // After the 130ms open, bring the rows into view: the list scrolls on its own.
                setTimeout(() => {
                    this.$root.querySelector(`#uj-k-${CSS.escape(slug)}`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                }, 150);
            }
        },

        toggleKid(id) {
            this.openKid = this.openKid === id ? null : id;
        },
    }));
}
