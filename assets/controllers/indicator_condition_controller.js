import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';

// The condition of an indicator computed from documents ("count / percent of those that are …"): when the field it reads is a
// choice, the value is picked from a searchable list of its options (typing the option's internal key would be impossible); for any
// other field it stays a free text. The options come from the page ("activity-id|field-key" → [{ key, label }]).
export default class extends Controller {
    static targets = ['field', 'input', 'more', 'moreItem'];
    static values = { options: Object, placeholder: String };

    connect() {
        this.select = null;
        this.tomSelect = null;
        this.sync();
    }

    // «Also count these activities»: only those that use the same model as the chosen one (the field is that model's), and never the
    // chosen one itself. What is no longer offered is unticked.
    syncMore() {
        if (!this.hasMoreTarget) {
            return;
        }
        const chosen = this.fieldTarget.value.split('|')[0];
        const own = this.moreItemTargets.find((item) => item.dataset.activity === chosen);
        let offered = 0;
        this.moreItemTargets.forEach((item) => {
            const show = Boolean(own) && item !== own && item.dataset.model === own.dataset.model;
            item.hidden = !show;
            const box = item.querySelector('input');
            if (box) {
                box.disabled = !show;
                if (!show) {
                    box.checked = false;
                }
            }
            offered += show ? 1 : 0;
        });
        this.moreTarget.hidden = offered === 0;
    }

    disconnect() {
        this.clear();
    }

    sync() {
        this.syncMore();
        const options = this.optionsValue[this.fieldTarget.value] || [];
        if (options.length === 0) {
            this.clear();
            return;
        }
        this.clear();
        const current = this.inputTarget.value;
        this.select = document.createElement('select');
        this.select.name = this.inputTarget.name;
        // The look comes from Tom Select's own control; copying the text box's classes would draw a second border around it.
        this.select.className = 'w-full';
        this.select.setAttribute('aria-label', this.inputTarget.getAttribute('aria-label') || '');
        this.select.dataset.testid = 'condition-choice';
        const blank = document.createElement('option');
        blank.value = '';
        blank.textContent = '—';
        this.select.append(blank);
        options.forEach((o) => {
            const el = document.createElement('option');
            el.value = o.key;
            el.textContent = o.label;
            el.selected = o.key === current;
            this.select.append(el);
        });
        this.inputTarget.after(this.select);
        // The text box stays in the page (hidden, not sent) so it can come back when another field is chosen.
        this.inputTarget.disabled = true;
        this.inputTarget.classList.add('hidden');
        this.tomSelect = new TomSelect(this.select, { create: false, maxOptions: null, dropdownParent: 'body' });
    }

    clear() {
        this.tomSelect?.destroy();
        this.tomSelect = null;
        this.select?.remove();
        this.select = null;
        if (this.hasInputTarget) {
            this.inputTarget.disabled = false;
            this.inputTarget.classList.remove('hidden');
        }
    }
}
