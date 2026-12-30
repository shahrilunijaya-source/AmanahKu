// The HR memo writing page. Files can be picked or dropped; each one is checked here so HR sees
// straight away which will not be sent and why. The server checks everything again.
import { safeUploadName } from './upload-filename';

const ACCEPT = /\.(pdf|docx?|jpe?g|png)$/i;
const MAX_BYTES = 8 * 1024 * 1024;

export const sizeLabel = (bytes) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

/** Mark each picked file with why it cannot be sent, or null. `room` is how many more fit. */
export function markFiles(files, room) {
    files.forEach((f) => {
        f.bad = !ACCEPT.test(f.name) ? 'type' : f.size > MAX_BYTES ? 'size' : room <= 0 ? 'max' : null;
        if (!f.bad) { room -= 1; }
    });
}

export function registerMemoForm(Alpine) {
    let seq = 0;

    Alpine.data('memoForm', ({ saved, max, title, body, stamp }) => ({
        saved: saved.map((f) => ({ ...f, key: `s${f.id}` })), // already on the memo being edited
        files: [], // newly added: { key, file, name, ext, size, bad }
        title: title ?? '',
        body: body ?? '',
        stamp,
        over: false,
        tried: false,
        sending: false,

        get kept() { return this.saved.filter((f) => !f.gone); },
        get list() { return [...this.kept, ...this.files]; },
        get clipped() { return this.list.some((f) => !f.bad); },
        get noTitle() { return this.tried && !this.title.trim(); },
        get noBody() { return this.tried && !this.body.trim() && !this.clipped; },

        add(picked) {
            for (const f of Array.from(picked || [])) {
                // A dropped file never fires the input's change event, so it skips the
                // app-wide filename clean-up unless it is done here.
                const name = safeUploadName(f.name);
                const file = name === f.name ? f : new File([f], name, { type: f.type, lastModified: f.lastModified });
                this.files.push({ key: `n${seq += 1}`, file, name, size: f.size, ext: name.split('.').pop().slice(0, 4).toUpperCase(), bad: null });
            }
            this.sync();
        },

        remove(f) {
            if (f.id) { this.saved.find((s) => s.id === f.id).gone = true; }
            else { this.files = this.files.filter((x) => x.key !== f.key); }
            this.sync();
        },

        sync() {
            markFiles(this.files, max - this.kept.length);
            const dt = new DataTransfer();
            this.files.filter((f) => !f.bad).forEach((f) => dt.items.add(f.file));
            this.$refs.files.files = dt.files;
        },

        note(f, lang) {
            const size = sizeLabel(f.size);
            if (!f.bad) { return size; }
            const why = {
                type: ['This file type is not accepted. It will not be sent.', 'Jenis fail ini tidak diterima. Ia tidak akan dihantar.'],
                size: [`${size} is over the 8 MB limit. It will not be sent.`, `${size} melebihi had 8 MB. Ia tidak akan dihantar.`],
                max: [`Only ${max} files fit on one memo. It will not be sent.`, `Hanya ${max} fail untuk satu memo. Ia tidak akan dihantar.`],
            }[f.bad];
            return why[lang === 'en' ? 0 : 1];
        },

        send(event) {
            this.tried = true;
            if (this.noTitle || this.noBody) {
                event.preventDefault();
                this.$refs[this.noTitle ? 'title' : 'body'].focus();
                return;
            }
            // A second click would send the memo to everyone twice.
            if (this.sending) { event.preventDefault(); return; }
            this.sending = true;
        },
    }));
}
