// Profile edit forms: only the fields that were changed are sent.
//
// A form on the profile used to post every field it showed, so a save wrote (and for a field the
// form could not show correctly, cleared) things nobody touched. Here each named field is compared with
// what it held when the form opened; on submit an unchanged field, and any hidden "0" twin of an unchecked
// checkbox, is disabled so the browser leaves it out. The server keeps what it does not receive.
// Fields marked data-always (dates a save needs, ids) and hidden-only fields are always sent.

/** A field's current value as one comparable string; a checkbox group is the list of ticked values. */
export function signature(controls) {
    const visible = controls.filter((c) => c.type !== 'hidden');
    const list = visible.length > 0 ? visible : controls;
    if (list.some((c) => c.type === 'checkbox' || c.type === 'radio')) {
        return JSON.stringify(list.filter((c) => c.checked).map((c) => c.value));
    }
    if (list.some((c) => c.multiple)) {
        return JSON.stringify([...list[0].selectedOptions].map((o) => o.value));
    }

    return String(list[0].value ?? '');
}

export function changedNames(snapshot, current) {
    return Object.keys(current).filter((name) => snapshot[name] !== current[name]);
}

/**
 * The save button while a save runs: disabled, reading "Saving…" / "Menyimpan…", so a second press cannot
 * happen. Turning it off only re-enables the button; the caller puts the normal label back.
 */
export function showSaving(submit, saving, en) {
    if (!submit) {
        return;
    }
    submit.dataset.defaultLabel ??= submit.innerHTML;
    submit.disabled = saving;
    if (saving) {
        submit.setAttribute('aria-busy', 'true');
        submit.textContent = en ? 'Saving…' : 'Menyimpan…';
    } else {
        submit.removeAttribute('aria-busy');
    }
}

/** A save that never answers (Stop, a dead connection) hands the button back after this long. */
export const SAVE_TIMEOUT_MS = 10000;

/**
 * Called from a form's submit listener. Whether the submit goes ahead is only known once every handler has run (a later
 * handler or a confirm question may cancel it), so the saving state waits a tick and looks at defaultPrevented.
 * Cancelled: onCancelled. Going ahead: onSending, and onStuck if the page is still here after `limit` ms.
 */
export function settleSubmit(event, { onCancelled, onSending, onStuck }, schedule = setTimeout, limit = SAVE_TIMEOUT_MS) {
    schedule(() => {
        if (event.defaultPrevented) {
            onCancelled();

            return null;
        }
        onSending();

        return schedule(onStuck, limit);
    }, 0);
}

/**
 * Keyboard: Edit moves focus to the first field of its card, and Cancel (or Escape on a card with no changes) puts it back
 * on the Edit button, so nobody is left on the page body.
 */
function watchEditFocus() {
    const editButtons = new WeakMap();
    document.addEventListener('click', (e) => {
        const edit = e.target.closest('[data-edit-card]');
        const card = edit?.closest('[data-card]');
        if (card) {
            editButtons.set(card, edit);
            setTimeout(() => card.querySelector('form input:not([type=hidden]):not([disabled]), form select:not([disabled]), form textarea:not([disabled])')?.focus(), 80);

            return;
        }
        const cancel = e.target.closest('[data-card-bar] button[type=reset]');
        const done = cancel?.closest('[data-card]');
        if (done) {
            setTimeout(() => editButtons.get(done)?.focus(), 80);
        }
    });
    document.addEventListener('keydown', (e) => {
        const form = e.key === 'Escape' && e.target.closest ? e.target.closest('form[data-card-form], form[data-changed-only]') : null;
        if (form && form.dataset.dirty !== 'true') {
            form.querySelector('[data-card-bar] button[type=reset]')?.click();
        }
    });
}

export function registerChangedOnly(Alpine) {
    watchEditFocus();
    Alpine.data('changedOnly', () => ({
        snapshot: {},
        was: {},
        count: 0,
        summary: '',
        saving: false,
        pruned: [],
        timer: null,

        init() {
            const form = this.$el;
            this.groups().forEach(([name, controls]) => {
                this.snapshot[name] = signature(controls);
                this.was[name] = this.shown(controls);
            });
            this.restore(form);
            this.showErrors(form);
            form.addEventListener('input', () => this.refresh());
            form.addEventListener('change', () => this.refresh());
            form.addEventListener('submit', (e) => {
                if (this.saving) {
                    e.preventDefault();

                    return;
                }
                if (e.defaultPrevented) {
                    return;
                }
                // Blocks a second press at once; the button itself changes once nothing has cancelled the submit.
                this.prune();
                this.saving = true;
                settleSubmit(e, {
                    onCancelled: () => this.endSaving(),
                    onSending: () => showSaving(form.querySelector('[type=submit]'), true, Alpine.store('ui').lang === 'en'),
                    onStuck: () => this.endSaving(),
                }, (fn, ms) => {
                    const id = setTimeout(fn, ms);
                    if (ms > 0) {
                        this.timer = id;
                    }

                    return id;
                });
            });
            window.addEventListener('pagehide', () => clearTimeout(this.timer));
            // Back (or a restored page) brings the form back exactly as it was sent: make it usable again, typed values kept.
            window.addEventListener('pageshow', (e) => {
                if (e.persisted && this.saving) {
                    this.endSaving();
                }
            });
            form.addEventListener('reset', () => setTimeout(() => this.refresh()));
            window.addEventListener('beforeunload', (e) => {
                if (form.dataset.dirty === 'true') {
                    e.preventDefault();
                }
            });
            this.refresh();
            // The labels are language spans filled in by Alpine; read them again once they are drawn.
            this.$nextTick(() => this.refresh());
        },
        /**
         * After a refused save the page comes back with the typed values filled in as if they were the saved ones, so every
         * field would read "unchanged". The values the form held when it was sent are kept for the page that follows, and
         * used as the baseline again, so the changes still count, keep their marks and can be saved again.
         */
        restore(form) {
            const key = 'changedOnly:' + (form.dataset.cardForm || form.getAttribute('action'));
            try {
                const kept = JSON.parse(sessionStorage.getItem(key) || 'null');
                if (kept && form.dataset.restored === 'true') {
                    Object.assign(this.snapshot, kept.snapshot);
                    Object.assign(this.was, kept.was);
                } else {
                    sessionStorage.removeItem(key);
                }
            } catch (e) {}
        },
        /** A refused save: each wrong field gets a red border, its message under it and aria-invalid; focus goes to the first one. */
        showErrors(form) {
            let errors = {};
            try {
                errors = JSON.parse(form.dataset.errors || '{}');
            } catch (e) {}
            let first = null;
            for (const [name, message] of Object.entries(errors)) {
                const control = [...form.elements].find((c) => c.name === name && c.type !== 'hidden');
                if (!control) {
                    continue;
                }
                const box = control.closest('.pf-f') || control.parentElement;
                box.classList.add('bad');
                control.setAttribute('aria-invalid', 'true');
                const note = document.createElement('div');
                note.className = 'err';
                note.setAttribute('role', 'alert');
                note.id = 'err-' + name;
                note.textContent = message;
                box.appendChild(note);
                control.setAttribute('aria-describedby', note.id);
                // Typing in the field clears its own mark.
                control.addEventListener('input', () => {
                    box.classList.remove('bad');
                    control.removeAttribute('aria-invalid');
                    note.remove();
                }, { once: true });
                first ??= control;
            }
            // The card is opened by Alpine a moment after this runs.
            setTimeout(() => {
                first?.focus();
                first?.scrollIntoView?.({ block: 'center' });
            }, 150);
        },
        keep(form) {
            try {
                sessionStorage.setItem('changedOnly:' + (form.dataset.cardForm || form.getAttribute('action')), JSON.stringify({ snapshot: this.snapshot, was: this.was }));
            } catch (e) {}
        },
        /** Controls drawn after the form opened (a template branch) get their snapshot the first time they are seen. */
        remember(groups) {
            groups.forEach(([name, controls]) => {
                if (!(name in this.snapshot)) {
                    this.snapshot[name] = signature(controls);
                    this.was[name] = this.shown(controls);
                }
            });

            return groups;
        },
        groups() {
            const byName = new Map();
            for (const c of this.$el.elements) {
                if (!c.name || c.type === 'submit' || c.type === 'button' || c.name === '_token' || c.hasAttribute('data-always')) {
                    continue;
                }
                byName.set(c.name, [...(byName.get(c.name) || []), c]);
            }

            return [...byName].filter(([, controls]) => controls.some((c) => c.type !== 'hidden'));
        },
        shown(controls) {
            const c = controls.find((x) => x.type !== 'hidden') || controls[0];
            if (c.tagName === 'SELECT') {
                return [...c.options].filter((o) => o.defaultSelected).map((o) => o.text.trim()).join(', ') || '—';
            }
            if (c.type === 'checkbox') {
                return c.defaultChecked ? '✓' : '—';
            }

            return (c.defaultValue || '').trim() || '—';
        },
        refresh() {
            const current = {};
            const wrappers = {};
            this.remember(this.groups()).forEach(([name, controls]) => {
                current[name] = signature(controls);
                wrappers[name] = controls.find((c) => c.type !== 'hidden');
            });
            const changed = changedNames(this.snapshot, current);
            this.count = changed.length;
            const en = Alpine.store('ui').lang === 'en';
            const names = [];
            for (const name of Object.keys(current)) {
                const card = wrappers[name].closest('.pf-f');
                const box = card || wrappers[name].closest('div');
                let mark = box.querySelector(':scope > [data-changed-mark]');
                if (changed.includes(name)) {
                    // Drawn fields (.pf-f) get the design's "Changed" tag on the label and "Was: x" underneath; plain ones a single line.
                    const label = card?.querySelector(':scope > label');
                    if (label) {
                        label.querySelector('.chgtag')?.remove();
                        names.push(label.textContent.trim());
                        const tag = document.createElement('span');
                        tag.className = 'chgtag';
                        tag.textContent = en ? 'Changed' : 'Diubah';
                        label.appendChild(tag);
                        card.classList.add('chg');
                    }
                    if (!mark) {
                        mark = document.createElement('div');
                        mark.setAttribute('data-changed-mark', '');
                        mark.className = card ? 'was' : '';
                        if (!card) {
                            mark.style.cssText = 'font-size:11px;color:var(--amber-ink);margin-top:3px;';
                        }
                        box.appendChild(mark);
                    }
                    mark.textContent = (card ? (en ? 'Was: ' : 'Asal: ') : (en ? 'Changed · was: ' : 'Diubah · asal: ')) + this.was[name];
                } else {
                    mark?.remove();
                    card?.querySelector(':scope > label .chgtag')?.remove();
                    card?.classList.remove('chg');
                }
            }
            this.summary = names.join(', ');
            this.$el.dataset.dirty = this.count > 0 ? 'true' : 'false';
            // Looked up each time: a teleported form can be re-created, so a stored button would go stale.
            const submit = this.$el.querySelector('[type=submit]');
            if (submit) {
                submit.dataset.defaultLabel ??= submit.innerHTML;
                if (this.saving) {
                    return;
                }
                submit.innerHTML = this.count > 0
                    ? (en ? `Save ${this.count} change${this.count === 1 ? '' : 's'}` : `Simpan ${this.count} perubahan`)
                    : submit.dataset.defaultLabel;
            }
        },
        /** The save did not take us away (Back, or the page came from the cache): let the person press Save again. */
        endSaving() {
            clearTimeout(this.timer);
            this.timer = null;
            this.pruned.forEach((c) => {
                c.disabled = false;
            });
            this.pruned = [];
            this.saving = false;
            showSaving(this.$el.querySelector('[type=submit]'), false, true);
            this.refresh();
        },
        prune() {
            this.keep(this.$el);
            const current = {};
            this.remember(this.groups()).forEach(([name, controls]) => {
                current[name] = { sig: signature(controls), controls };
            });
            for (const [name, { sig, controls }] of Object.entries(current)) {
                if (sig === this.snapshot[name]) {
                    controls.forEach((c) => {
                        c.disabled = true;
                        this.pruned.push(c);
                    });
                }
            }
            this.$el.dataset.dirty = 'false';
        },
    }));
}
