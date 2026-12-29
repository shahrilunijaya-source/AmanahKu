/**
 * Tab rows on a phone.
 *
 * Leave, Leave settings and Claims draw their tabs as `.uj-lv-tabs`, a row that scrolls
 * sideways when it is wider than the screen (its scrollbar is hidden). Two things keep
 * that readable: the active tab is scrolled fully into view, clear of the faded edge, and
 * each edge that hides more tabs gets `data-more-start` / `data-more-end`, which app.css
 * turns into a fade. One script for every row, so the pattern is the same everywhere.
 */
const ROW = '.uj-lv-tabs';
// Width of the fade at a hidden edge; keep in step with the mask in app.css.
const EDGE = 28;

function mark(row) {
    const max = row.scrollWidth - row.clientWidth;
    row.toggleAttribute('data-more-start', row.scrollLeft > 1);
    row.toggleAttribute('data-more-end', row.scrollLeft < max - 1);
}

// The active tab each row was last scrolled to: only a new active tab (or a new row) moves
// the row, so a row the person scrolled by hand stays where they left it.
const shown = new WeakMap();

function showActive(row) {
    const tab = row.querySelector('[data-on], [aria-selected="true"]');
    if (tab && shown.get(row) !== tab && row.scrollWidth > row.clientWidth) {
        shown.set(row, tab);
        const r = row.getBoundingClientRect();
        const t = tab.getBoundingClientRect();
        if (t.left < r.left + EDGE) {
            row.scrollLeft -= r.left + EDGE - t.left;
        } else if (t.right > r.right - EDGE) {
            row.scrollLeft += t.right - (r.right - EDGE);
        }
    }
    mark(row);
}

export function registerTabRow() {
    let queued = false;
    const refresh = () => {
        if (queued) {
            return;
        }
        queued = true;
        requestAnimationFrame(() => {
            queued = false;
            document.querySelectorAll(ROW).forEach((row) => {
                if (row.offsetParent) {
                    showActive(row);
                }
            });
        });
    };

    // A tab switch (Alpine flips data-on / aria-selected) or a screen swapped in by
    // partial navigation both show up as DOM changes.
    new MutationObserver(refresh).observe(document.documentElement, {
        subtree: true, childList: true, attributes: true, attributeFilter: ['data-on', 'aria-selected'],
    });
    // Scrolling the row by hand only moves the fades.
    document.addEventListener('scroll', (event) => {
        if (event.target instanceof Element && event.target.matches(ROW)) {
            mark(event.target);
        }
    }, { capture: true, passive: true });
    window.addEventListener('resize', refresh, { passive: true });
    document.addEventListener('alpine:initialized', refresh);
}
