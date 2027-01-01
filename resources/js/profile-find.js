// Staff profile: the group bar and "Find a field".
//
// Find a field reads the profile page the viewer already received (label + value pairs inside the
// section panels) and nothing else, so it can only ever find what the server already chose to render
// for this viewer: a field the viewer may not see is not in the page, so it is not in the index.
// Forms, modals and hidden inputs are skipped. No endpoint, no data embedded in the page.

const SYNONYMS = [
    ['telefon', 'phone', 'mobile', 'hp', 'tel'],
    ['kwsp', 'epf'],
    ['perkeso', 'socso'],
    ['kp', 'nric', 'ic', 'mykad'],
    ['alamat', 'address'],
    ['gaji', 'salary', 'pay', 'wage'],
    ['cuti', 'leave'],
    ['bank', 'akaun', 'account'],
    ['cukai', 'tax', 'lhdn'],
    ['pengurus', 'manager', 'reports', 'melapor'],
    ['jabatan', 'department'],
];

const SHORT = ['ic', 'hp', 'tel', 'kp'];

/** Both language versions of a label, read from its x-text="lang==='en' ? 'A' : 'B'" expression. */
export function labelParts(el) {
    const parts = [];
    const nodes = [el, ...el.querySelectorAll('[x-text]')];
    for (const n of nodes) {
        const expr = n.getAttribute && n.getAttribute('x-text');
        const m = expr && expr.match(/\?\s*(["'])((?:(?!\1).)*)\1\s*:\s*(["'])((?:(?!\3).)*)\3/);
        if (m) {
            parts.push(m[2], m[4]);
        }
    }
    parts.push(el.textContent.replace(/\s+/g, ' ').trim());

    return [...new Set(parts.filter(Boolean))];
}

/** Label/value pairs inside one section element: a node with exactly two children, a short label then a value. */
export function collectFields(section) {
    const out = [];
    for (const el of section.querySelectorAll('div')) {
        if (el.closest('form, template, [hidden], select, textarea')) {
            continue;
        }
        if (el.children.length !== 2) {
            continue;
        }
        const [a, b] = el.children;
        if (a.querySelector('div, table, ul, form') || b.querySelector('div, table, ul, form, input, select, textarea, button')) {
            continue;
        }
        const label = a.textContent.replace(/\s+/g, ' ').trim();
        const value = b.textContent.replace(/\s+/g, ' ').trim();
        if (label.length < 2 || label.length > 60 || value.length > 300) {
            continue;
        }
        out.push({ labels: labelParts(a), value, el });
    }

    return out;
}

function expand(token) {
    for (const group of SYNONYMS) {
        if (group.some((w) => w.startsWith(token) || token.startsWith(w))) {
            return group;
        }
    }

    return [token];
}

/** Every query word must match the label (either language), the value or a keyword of its group. */
export function matches(field, query) {
    const hay = (field.labels.join(' ') + ' ' + field.value).toLowerCase();
    const tokens = query.toLowerCase().split(/\s+/).filter(Boolean);

    // A short word (ic, hp, tel, kp) matches a whole word only, or "ic" would find every label with "ic" inside it.
    const has = (w) => (SHORT.includes(w) ? new RegExp('(^|[^a-z0-9])' + w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '([^a-z0-9]|$)').test(hay) : hay.includes(w));

    return tokens.length > 0 && tokens.every((t) => expand(t).some(has));
}

export function registerProfileFind(Alpine) {
    Alpine.data('profileGroups', (cfg) => ({
        group: cfg.group,
        section: cfg.section,
        map: cfg.map,
        names: cfg.names || {},
        sections: cfg.sections || {},
        q: '',
        results: [],
        index: null,

        init() {
            if (this.section) {
                this.$nextTick(() => document.getElementById('sec-' + this.section)?.scrollIntoView({ block: 'start' }));
            }
        },
        has(k) {
            return (this.map[this.group] || []).includes(k);
        },
        go(g) {
            // A form with changed fields is open: ask before leaving it.
            if (g !== this.group && document.querySelector('form[data-dirty="true"]')) {
                const en = Alpine.store('ui').lang === 'en';
                if (!window.confirm(en ? 'You have changed fields that are not saved. Leave and lose the changes?' : 'Anda ada medan yang diubah tetapi belum disimpan. Tinggalkan dan hilangkan perubahan?')) {
                    return;
                }
            }
            this.group = g;
            this.section = null;
            const u = new URL(location.href);
            u.searchParams.set('tab', g);
            u.searchParams.delete('edit');
            history.replaceState(null, '', u);
        },
        move(step) {
            const b = [...this.$refs.bar.querySelectorAll('[data-group]')];
            const i = b.indexOf(document.activeElement);
            if (i < 0) {
                return;
            }
            const n = b[(i + step + b.length) % b.length];
            n.focus();
            this.go(n.dataset.group);
        },
        groupOf(sectionKey) {
            return Object.keys(this.map).find((g) => this.map[g].includes(sectionKey));
        },
        buildIndex() {
            const fields = [];
            for (const sec of this.$root.querySelectorAll('[data-section]')) {
                const key = sec.dataset.section;
                const group = this.groupOf(key);
                if (!group) {
                    continue;
                }
                for (const f of collectFields(sec)) {
                    fields.push({ ...f, group, section: key });
                }
            }
            this.index = fields;
        },
        search() {
            if (this.q.trim() === '') {
                this.results = [];

                return;
            }
            if (this.index === null) {
                this.buildIndex();
            }
            this.results = this.index.filter((f) => matches(f, this.q)).slice(0, 12);
        },
        clear() {
            this.q = '';
            this.results = [];
        },
        open(r) {
            this.go(r.group);
            this.clear();
            this.$nextTick(() => {
                r.el.scrollIntoView({ block: 'center' });
                r.el.style.outline = '2px solid var(--ink)';
                r.el.style.outlineOffset = '2px';
                setTimeout(() => {
                    r.el.style.outline = '';
                    r.el.style.outlineOffset = '';
                }, 2500);
            });
        },
        where(r, lang) {
            const i = lang === 'en' ? 0 : 1;

            return (this.names[r.group]?.[i] ?? r.group) + ' › ' + (this.sections[r.section]?.[i] ?? r.section);
        },
        displayLabel(r, lang) {
            return lang === 'en' ? r.labels[0] : r.labels[1] || r.labels[0];
        },
    }));
}
