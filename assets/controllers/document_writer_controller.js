import { Controller } from '@hotwired/stimulus';
import { mountDocumentEditor } from '../utils/document_editor.js';

/**
 * The page where a document is written in the application, and the form of an outline (guion).
 *
 * With `saveUrl` it saves the draft on its own a moment after each change, with the version it started from: if somebody saved in between,
 * the server says so (409) and the page stops saving, instead of overwriting. Publishing and the preview wait for what is not saved yet.
 * Without `saveUrl` (an outline) it only keeps the HTML in the `input` textarea, which the form sends.
 *
 * Targets: `editor`, `input` (textarea with the HTML), `code` and `name` (optional fields saved with the text), `status`, `problem`,
 * `draftVersion` (hidden field of the publishing form).
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['editor', 'input', 'code', 'name', 'status', 'problem', 'draftVersion'];
    static values = { saveUrl: String, imageUrl: String, uploadUrl: String, token: String, version: Number, maxImage: Number, placeholder: String, labels: Object };

    connect() {
        this.dirty = false;
        this.stopped = false;
        this.saving = null;
        this.timer = null;
        this.rich = mountDocumentEditor(this.editorTarget, {
            html: this.inputTarget.value,
            placeholder: this.placeholderValue,
            labels: this.labelsValue,
            onChange: (html) => {
                this.inputTarget.value = html;
                this.changed();
            },
            images: this.uploadUrlValue === '' ? null : {
                url: (id) => this.imageUrlValue.replace('__ID__', id),
                upload: (file) => this.upload(file),
                onError: (message) => this.showProblem(message),
            },
        });
        this.leaving = (event) => {
            if (this.dirty && this.saveUrlValue !== '') {
                event.preventDefault();
            }
        };
        window.addEventListener('beforeunload', this.leaving);
    }

    disconnect() {
        clearTimeout(this.timer);
        window.removeEventListener('beforeunload', this.leaving);
        this.rich?.destroy();
    }

    changed() {
        if (this.saveUrlValue === '' || this.stopped) {
            return;
        }
        this.dirty = true;
        this.say('saving');
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.flush(), 1200);
    }

    /** Saves what is pending, one request at a time. Resolves to whether everything is on the server. */
    async flush() {
        clearTimeout(this.timer);
        while (this.saving !== null) {
            await this.saving;
        }
        if (this.dirty && !this.stopped) {
            this.saving = this.send();
            const saved = await this.saving;
            this.saving = null;
            if (saved && this.dirty) {
                return this.flush();
            }
        }

        return !this.dirty;
    }

    async send() {
        this.dirty = false;
        try {
            const response = await fetch(this.saveUrlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.tokenValue },
                body: JSON.stringify({
                    version: this.versionValue,
                    content: this.inputTarget.value,
                    code: this.hasCodeTarget ? this.codeTarget.value : null,
                    name: this.hasNameTarget ? this.nameTarget.value : null,
                }),
            });
            const answer = await response.json().catch(() => ({}));
            if (response.ok && Number.isInteger(answer.version)) {
                this.versionValue = answer.version;
                this.hideProblem();
                this.say('saved');

                return true;
            }
            this.dirty = true;
            // Trying again would give the same answer, except when the server is the one in trouble.
            this.stopped = response.status < 500;
            this.say('unsaved');
            this.showProblem(answer.message || this.labelsValue.not_saved);
        } catch {
            this.dirty = true;
            this.say('unsaved');
            this.showProblem(this.labelsValue.offline);
        }
        if (!this.stopped) {
            this.timer = setTimeout(() => this.flush(), 10000);
        }

        return false;
    }

    async upload(file) {
        if (this.maxImageValue > 0 && file.size > this.maxImageValue) {
            throw new Error(this.labelsValue.image_too_large);
        }
        const body = new FormData();
        body.append('image', file);
        const response = await fetch(this.uploadUrlValue, { method: 'POST', headers: { 'X-CSRF-Token': this.tokenValue }, body }).catch(() => null);
        const answer = await response?.json().catch(() => ({}));
        if (!response?.ok) {
            throw new Error(answer?.message || this.labelsValue.image_failed);
        }
        this.hideProblem();

        return answer.id;
    }

    /** The preview shows what is on the server: saved first. The tab opens at once, or the browser would take it for a pop-up. */
    async preview(event) {
        event.preventDefault();
        const address = event.currentTarget.href;
        const tab = window.open('about:blank', '_blank');
        await this.flush();
        if (tab !== null) {
            tab.location = address;
        } else {
            window.location = address;
        }
    }

    async publish(event) {
        event.preventDefault();
        const form = event.target;
        if (await this.flush()) {
            this.draftVersionTarget.value = String(this.versionValue);
            form.submit();
        }
    }

    /** Leaving without the browser's question: what is given up on purpose. */
    discard() {
        this.stopped = true;
        this.dirty = false;
    }

    say(state) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = this.labelsValue[state] ?? '';
        }
    }

    showProblem(message) {
        if (this.hasProblemTarget) {
            this.problemTarget.textContent = message;
            this.problemTarget.hidden = false;
        }
    }

    hideProblem() {
        if (this.hasProblemTarget) {
            this.problemTarget.hidden = true;
        }
    }
}
